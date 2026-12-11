<?php
/**
 * @package Voceador
 */

use Voceador\ChannelRepository;
use Voceador\Crypto;
use Voceador\EditorIntegration;
use Voceador\JobRepository;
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
		$this->editor   = new EditorIntegration( $this->settings, $this->channels, new Rules( $this->channels, $this->settings ), new JobRepository( $wpdb, new Schema( $wpdb ) ) );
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

	private function make_channel( string $alias ): int {
		return $this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => $alias,
				'remote_id' => $alias,
			)
		);
	}

	private function editor_user(): int {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * Simula el envío del formulario del editor clásico.
	 *
	 * @param array<string,mixed> $fields Campos.
	 */
	private function submit( array $fields, bool $nonce = true ): void {
		$_POST = $fields;
		if ( $nonce ) {
			$_POST['voceador_meta_box_nonce'] = wp_create_nonce( 'voceador_meta_box' );
		}
	}

	public function test_save_meta_box_requires_nonce_and_capability(): void {
		$channel = $this->make_channel( 'A' );
		$post_id = self::factory()->post->create();
		$fields  = array(
			'voceador_message'  => 'Hola',
			'voceador_skip'     => '1',
			'voceador_channels' => array( (string) $channel ),
		);

		$this->editor_user();
		$this->submit( $fields, false );
		$this->editor->save_meta_box( $post_id );
		$this->assertSame( '', get_post_meta( $post_id, EditorIntegration::META_MESSAGE, true ) );

		$_POST['voceador_meta_box_nonce'] = 'mala';
		$this->editor->save_meta_box( $post_id );
		$this->assertSame( '', get_post_meta( $post_id, EditorIntegration::META_MESSAGE, true ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->submit( $fields );
		$this->editor->save_meta_box( $post_id );
		$this->assertSame( '', get_post_meta( $post_id, EditorIntegration::META_MESSAGE, true ) );
		$this->assertSame( '', get_post_meta( $post_id, Rules::META_SKIP, true ) );

		$_POST = array();
	}

	public function test_meta_box_says_queued_until_published(): void {
		global $wpdb;
		$channel = $this->make_channel( 'A' );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, Trigger::META_FIRST_PUBLISHED, '2026-12-10 10:00:00' );
		( new JobRepository( $wpdb, new Schema( $wpdb ) ) )->create_if_absent( $post_id, $channel, 'auto' );

		ob_start();
		$this->editor->render_meta_box( get_post( $post_id ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'En cola para publicarse en redes', $html );
		$this->assertStringNotContainsString( 'Ya se publicó en redes', $html );
	}

	public function test_save_meta_box_ignored_when_locked(): void {
		$channel = $this->make_channel( 'A' );
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, Trigger::META_FIRST_PUBLISHED, '2026-12-10 10:00:00' );
		update_post_meta( $post_id, EditorIntegration::META_MESSAGE, 'Original' );

		$this->editor_user();
		$this->submit(
			array(
				'voceador_message'  => 'Cambio',
				'voceador_skip'     => '1',
				'voceador_channels' => array( (string) $channel ),
			)
		);
		$this->editor->save_meta_box( $post_id );

		$this->assertSame( 'Original', get_post_meta( $post_id, EditorIntegration::META_MESSAGE, true ) );
		$this->assertSame( '', get_post_meta( $post_id, Rules::META_SKIP, true ) );
		$this->assertSame( '', get_post_meta( $post_id, Rules::META_CHANNELS, true ) );

		$_POST = array();
	}

	public function test_save_meta_box_stores_message_skip_and_channels(): void {
		$a       = $this->make_channel( 'A' );
		$b       = $this->make_channel( 'B' );
		$post_id = self::factory()->post->create();
		$this->editor_user();

		$this->submit(
			array(
				'voceador_message'          => "  Hola <b>mundo</b>\nlinea  ",
				'voceador_skip'             => '1',
				'voceador_channels_touched' => '1',
				'voceador_channels'         => array( (string) $b, '999999', 'abc', (string) $a ),
			)
		);
		$this->editor->save_meta_box( $post_id );

		$this->assertSame( "Hola <b>mundo</b>\nlinea", get_post_meta( $post_id, EditorIntegration::META_MESSAGE, true ), 'Crudo como en el editor de bloques: Templates lo limpia al publicar.' );
		$this->assertTrue( (bool) get_post_meta( $post_id, Rules::META_SKIP, true ) );
		$this->assertSame( array( $b, $a ), get_post_meta( $post_id, Rules::META_CHANNELS, true ) );

		// Sin casillas marcadas: se siguen las reglas (lista vacía) y skip se limpia.
		$this->submit(
			array(
				'voceador_message'          => '',
				'voceador_channels_touched' => '1',
			)
		);
		$this->editor->save_meta_box( $post_id );
		$this->assertSame( '', get_post_meta( $post_id, EditorIntegration::META_MESSAGE, true ) );
		$this->assertFalse( (bool) get_post_meta( $post_id, Rules::META_SKIP, true ) );
		$this->assertSame( array(), (array) get_post_meta( $post_id, Rules::META_CHANNELS, true ) );

		$_POST = array();
	}

	public function test_save_meta_box_keeps_message_like_the_block_editor(): void {
		$post_id = self::factory()->post->create();
		$this->editor_user();

		$this->submit( array( 'voceador_message' => wp_slash( "50%de descuento\ta < b \\o/\x07\nsegunda línea" ) ) );
		$this->editor->save_meta_box( $post_id );

		$this->assertSame( "50%de descuento\ta < b \\o/\nsegunda línea", get_post_meta( $post_id, EditorIntegration::META_MESSAGE, true ) );
		$_POST = array();
	}

	public function test_save_meta_box_leaves_channels_untouched_without_flag(): void {
		$a       = $this->make_channel( 'A' );
		$b       = $this->make_channel( 'B' );
		$post_id = self::factory()->post->create();
		$this->editor_user();

		// Sin casillas tocadas: lo guardado no cambia (aunque se envíen las casillas de las reglas).
		update_post_meta( $post_id, Rules::META_CHANNELS, array( $b ) );
		$this->submit( array( 'voceador_channels' => array( (string) $a ) ) );
		$this->editor->save_meta_box( $post_id );
		$this->assertSame( array( $b ), get_post_meta( $post_id, Rules::META_CHANNELS, true ) );

		delete_post_meta( $post_id, Rules::META_CHANNELS );
		$this->submit( array( 'voceador_channels' => array( (string) $a ) ) );
		$this->editor->save_meta_box( $post_id );
		$this->assertSame( '', get_post_meta( $post_id, Rules::META_CHANNELS, true ) );

		// Tocadas y todas desmarcadas: se guarda [] (seguir las reglas).
		update_post_meta( $post_id, Rules::META_CHANNELS, array( $b ) );
		$this->submit( array( 'voceador_channels_touched' => '1' ) );
		$this->editor->save_meta_box( $post_id );
		$this->assertSame( array(), get_post_meta( $post_id, Rules::META_CHANNELS, true ) );

		$_POST = array();
	}

	public function test_save_meta_box_ignores_autosave_and_revisions(): void {
		$post_id = self::factory()->post->create();
		$rev_id  = wp_insert_post(
			array(
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_parent' => $post_id,
				'post_name'   => $post_id . '-revision-v1',
			)
		);
		$this->assertNotEmpty( $rev_id, 'La revisión debe crearse' );
		$this->editor_user();
		$this->submit( array( 'voceador_message' => 'Hola' ) );

		$this->editor->save_meta_box( (int) $rev_id );
		$this->assertSame( '', get_post_meta( $rev_id, EditorIntegration::META_MESSAGE, true ) );

		$_POST = array();
	}

	public function test_meta_box_added_only_when_block_editor_is_off(): void {
		global $wp_meta_boxes;
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$this->settings->update( array( 'rules' => array( 'post_types' => array( 'post' ) ) ) );
		$post = self::factory()->post->create_and_get();

		$wp_meta_boxes = array();
		add_filter( 'use_block_editor_for_post', '__return_true' );
		$this->editor->add_meta_box( 'post', $post );
		$this->assertArrayNotHasKey( 'voceador_redes', $wp_meta_boxes['post']['side']['default'] ?? array() );
		remove_filter( 'use_block_editor_for_post', '__return_true' );

		add_filter( 'use_block_editor_for_post', '__return_false' );
		$this->editor->add_meta_box( 'post', $post );
		$this->assertArrayHasKey( 'voceador_redes', $wp_meta_boxes['post']['side']['default'] );

		$wp_meta_boxes = array();
		$page          = self::factory()->post->create_and_get( array( 'post_type' => 'page' ) );
		$this->editor->add_meta_box( 'page', $page );
		$this->assertEmpty( $wp_meta_boxes );
		remove_filter( 'use_block_editor_for_post', '__return_false' );
	}

	public function test_render_meta_box_uses_saved_or_rule_channels_and_locks(): void {
		$a       = $this->make_channel( 'Canal A' );
		$b       = $this->make_channel( 'Canal B' );
		$post_id = self::factory()->post->create();
		$post    = get_post( $post_id );

		ob_start();
		$this->editor->render_meta_box( $post );
		$html = ob_get_clean();
		// Sin selección guardada, marca los canales que eligen las reglas.
		$this->assertMatchesRegularExpression( '/value="' . $a . '"[^>]*checked/', $html );
		$this->assertStringContainsString( 'voceador_meta_box_nonce', $html );
		$this->assertStringNotContainsString( 'disabled', $html );

		update_post_meta( $post_id, Rules::META_CHANNELS, array( $b ) );
		ob_start();
		$this->editor->render_meta_box( $post );
		$html = ob_get_clean();
		$this->assertDoesNotMatchRegularExpression( '/value="' . $a . '"[^>]*checked/', $html );
		$this->assertMatchesRegularExpression( '/value="' . $b . '"[^>]*checked/', $html );

		update_post_meta( $post_id, Trigger::META_FIRST_PUBLISHED, '2026-12-10 10:00:00' );
		ob_start();
		$this->editor->render_meta_box( $post );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Ya se publicó en redes; los cambios aquí no se vuelven a publicar', $html );
		$this->assertStringContainsString( 'disabled', $html );
	}
}
