<?php
/**
 * @package Voceador
 */

use Voceador\ChannelRepository;
use Voceador\Crypto;
use Voceador\EditorIntegration;
use Voceador\Rules;
use Voceador\Schema;
use Voceador\Settings;
use Voceador\Trigger;

class EditorIntegrationTest extends WP_UnitTestCase {

	private EditorIntegration $editor;
	private Settings $settings;
	private ChannelRepository $channels;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		delete_option( VOCEADOR_PREFIX . Settings::OPTION );
		$this->settings = new Settings();
		$this->channels = new ChannelRepository( $wpdb, new Schema( $wpdb ), new Crypto( str_repeat( 'k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) );
		$this->editor   = new EditorIntegration( $this->settings, $this->channels );
	}

	public function tear_down(): void {
		foreach ( array( 'post', 'page', 'reel', 'attachment' ) as $type ) {
			foreach ( array( EditorIntegration::META_MESSAGE, Rules::META_SKIP, Rules::META_CHANNELS ) as $key ) {
				unregister_post_meta( $type, $key );
			}
		}
		unregister_post_type( 'reel' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_meta_registered_for_configured_post_types_only(): void {
		register_post_type( 'reel', array( 'show_in_rest' => true ) );
		$this->settings->update( array( 'rules' => array( 'post_types' => array( 'post', 'page' ) ) ) );
		$this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'A',
				'remote_id' => '1',
				'settings'  => array( 'rules' => array( 'post_types' => array( 'reel' ) ) ),
			)
		);

		$this->assertEqualsCanonicalizing( array( 'post', 'page', 'reel' ), $this->editor->post_types() );

		$this->editor->register_meta();

		foreach ( array( 'post', 'page', 'reel' ) as $type ) {
			foreach ( array( EditorIntegration::META_MESSAGE, Rules::META_SKIP, Rules::META_CHANNELS ) as $key ) {
				$this->assertTrue( registered_meta_key_exists( 'post', $key, $type ), "$key en $type" );
			}
		}
		$this->assertFalse( registered_meta_key_exists( 'post', Rules::META_SKIP, 'attachment' ) );
	}

	public function test_meta_auth_requires_edit_post(): void {
		$this->editor->register_meta();
		$post_id = self::factory()->post->create( array( 'post_author' => self::factory()->user->create( array( 'role' => 'editor' ) ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_body_params( array( 'meta' => array( Rules::META_SKIP => true ) ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		$this->assertFalse( (bool) get_post_meta( $post_id, Rules::META_SKIP, true ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $post_id );
		$request->set_body_params( array( 'meta' => array( Rules::META_SKIP => true ) ) );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertTrue( (bool) get_post_meta( $post_id, Rules::META_SKIP, true ) );
	}

	public function test_custom_fields_support_added(): void {
		register_post_type( 'reel', array( 'supports' => array( 'title' ) ) );
		$this->settings->update( array( 'rules' => array( 'post_types' => array( 'reel' ) ) ) );

		$this->assertFalse( post_type_supports( 'reel', 'custom-fields' ) );
		$this->editor->register_meta();
		$this->assertTrue( post_type_supports( 'reel', 'custom-fields' ) );
	}

	public function test_is_locked_after_first_publication(): void {
		$post_id = self::factory()->post->create();
		$this->assertFalse( $this->editor->is_locked( $post_id ) );

		update_post_meta( $post_id, Trigger::META_FIRST_PUBLISHED, '2026-12-10 10:00:00' );
		$this->assertTrue( $this->editor->is_locked( $post_id ) );
	}

	public function test_block_assets_enqueued_only_for_configured_post_types(): void {
		global $wp_scripts, $wp_styles;
		$this->settings->update( array( 'rules' => array( 'post_types' => array( 'post' ) ) ) );
		$this->editor->register_hooks();
		$handle = EditorIntegration::SCRIPT_HANDLE;

		$wp_scripts = null;
		$wp_styles  = null;
		set_current_screen( 'page' );
		$GLOBALS['post'] = self::factory()->post->create_and_get( array( 'post_type' => 'page' ) );
		do_action( 'enqueue_block_editor_assets' );
		$this->assertFalse( wp_script_is( $handle, 'enqueued' ) );
		$this->assertFalse( wp_style_is( $handle, 'enqueued' ) );

		$wp_scripts = null;
		$wp_styles  = null;
		set_current_screen( 'post' );
		$post_id         = self::factory()->post->create();
		$GLOBALS['post'] = get_post( $post_id );
		do_action( 'enqueue_block_editor_assets' );
		$this->assertTrue( wp_script_is( $handle, 'enqueued' ) );
		$this->assertTrue( wp_style_is( $handle, 'enqueued' ) );

		$inline = implode( "\n", (array) wp_scripts()->get_data( $handle, 'before' ) );
		$this->assertStringContainsString( 'window.voceadorEditor = ', $inline );
		$this->assertStringContainsString( '"postId":' . $post_id, $inline );
		$this->assertStringContainsString( '"restBase":"categories"', $inline );
		$this->assertStringContainsString( '"restBase":"tags"', $inline );
		$this->assertStringContainsString( '"pollInterval":10000', $inline );
		$this->assertStringContainsString( '"pollMax":300000', $inline );
		$this->assertStringContainsString( '"debounce":800', $inline );
		$this->assertSame( 'voceador', wp_scripts()->registered[ $handle ]->textdomain );

		unset( $GLOBALS['post'] );
		set_current_screen( 'front' );
		$wp_scripts = null;
		$wp_styles  = null;
	}
}
