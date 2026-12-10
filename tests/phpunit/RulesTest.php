<?php
/**
 * @package Voceador
 */

use Voceador\ChannelRepository;
use Voceador\Channels\Channel;
use Voceador\Crypto;
use Voceador\PostContext;
use Voceador\Rules;
use Voceador\Schema;
use Voceador\Settings;

class RulesTest extends WP_UnitTestCase {

	private Rules $rules;
	private ChannelRepository $channels;
	private int $fb;
	private int $pages_only;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		delete_option( VOCEADOR_PREFIX . Settings::OPTION );
		$this->channels   = new ChannelRepository( $wpdb, new Schema( $wpdb ), new Crypto( str_repeat( 'k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) );
		$this->rules      = new Rules( $this->channels, new Settings() );
		$this->fb         = $this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'A',
				'remote_id' => '1',
			)
		);
		$this->pages_only = $this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'B',
				'remote_id' => '2',
				'settings'  => array( 'rules' => array( 'post_types' => array( 'page' ) ) ),
			)
		);
		$this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'C',
				'remote_id' => '3',
				'status'    => 'paused',
			)
		);
	}

	private function ids( array $channels ): array {
		return array_map( static fn( Channel $c ) => $c->id, $channels );
	}

	public function test_post_type_rules_per_channel(): void {
		$post = get_post( self::factory()->post->create() );
		$page = get_post( self::factory()->post->create( array( 'post_type' => 'page' ) ) );

		$this->assertSame( array( $this->fb ), $this->ids( $this->rules->channels_for( $post ) ) );
		$this->assertSame( array( $this->pages_only ), $this->ids( $this->rules->channels_for( $page ) ) );
	}

	public function test_skip_meta_and_should_publish_filter(): void {
		$post = get_post( self::factory()->post->create() );
		update_post_meta( $post->ID, Rules::META_SKIP, '1' );
		$this->assertSame( array(), $this->rules->channels_for( $post ) );

		delete_post_meta( $post->ID, Rules::META_SKIP );
		add_filter( 'voceador_should_publish', '__return_false' );
		$this->assertSame( array(), $this->rules->channels_for( $post ) );
	}

	public function test_manual_channel_selection_overrides_rules(): void {
		$post = get_post( self::factory()->post->create() );
		update_post_meta( $post->ID, Rules::META_CHANNELS, array( $this->pages_only, 999 ) );

		$this->assertSame( array( $this->pages_only ), $this->ids( $this->rules->channels_for( $post ) ) );
	}

	public function test_target_channels_filter(): void {
		$post = get_post( self::factory()->post->create() );
		add_filter( 'voceador_target_channels', static fn() => array(), 10, 1 );
		$this->assertSame( array(), $this->rules->channels_for( $post ) );
	}

	private function term( string $taxonomy ): int {
		return (int) self::factory()->term->create( array( 'taxonomy' => $taxonomy ) );
	}

	private function channel_with( array $settings, string $remote ): int {
		return (int) $this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'X' . $remote,
				'remote_id' => $remote,
				'settings'  => $settings,
			)
		);
	}

	private function reset_channels(): void {
		foreach ( $this->channels->all() as $c ) {
			$this->channels->delete( $c->id );
		}
	}

	public function test_channel_disabled_in_rules_is_not_automatic_but_can_be_chosen_manually(): void {
		$off  = $this->channel_with( array( 'rules' => array( 'enabled' => false ) ), '10' );
		$post = get_post( self::factory()->post->create() );

		$this->assertNotContains( $off, $this->ids( $this->rules->automatic_for( $post ) ) );
		$this->assertNotContains( $off, $this->ids( $this->rules->channels_for( $post ) ) );

		update_post_meta( $post->ID, Rules::META_CHANNELS, array( $off ) );
		$this->assertSame( array( $off ), $this->ids( $this->rules->channels_for( $post ) ) );
	}

	public function test_exclude_wins_over_include(): void {
		$this->reset_channels();
		$cat  = $this->term( 'category' );
		$tag  = $this->term( 'post_tag' );
		$id   = $this->channel_with(
			array(
				'rules' => array(
					'include' => array( 'category' => array( $cat ) ),
					'exclude' => array( 'post_tag' => array( $tag ) ),
				),
			),
			'11'
		);
		$post = get_post( self::factory()->post->create() );
		wp_set_object_terms( $post->ID, array( $cat ), 'category' );
		$this->assertSame( array( $id ), $this->ids( $this->rules->automatic_for( $post ) ) );

		wp_set_object_terms( $post->ID, array( $tag ), 'post_tag' );
		$this->assertSame( array(), $this->rules->automatic_for( $post ) );
	}

	public function test_include_is_or_within_taxonomy_and_and_across(): void {
		$this->reset_channels();
		$c5  = $this->term( 'category' );
		$c6  = $this->term( 'category' );
		$tag = $this->term( 'post_tag' );
		$id  = $this->channel_with(
			array(
				'rules' => array(
					'include' => array(
						'category' => array( $c5, $c6 ),
						'post_tag' => array( $tag ),
					),
				),
			),
			'12'
		);

		$both = get_post( self::factory()->post->create() );
		wp_set_object_terms( $both->ID, array( $c6 ), 'category' );
		wp_set_object_terms( $both->ID, array( $tag ), 'post_tag' );
		$this->assertSame( array( $id ), $this->ids( $this->rules->automatic_for( $both ) ) );

		$only = get_post( self::factory()->post->create() );
		wp_set_object_terms( $only->ID, array( $c6 ), 'category' );
		$this->assertSame( array(), $this->rules->automatic_for( $only ) );
	}

	public function test_channel_override_replaces_only_its_taxonomy(): void {
		$this->reset_channels();
		$cterm = $this->term( 'category' );
		$tag   = $this->term( 'post_tag' );
		( new Settings() )->update( array( 'rules' => array( 'include' => array( 'category' => array( $cterm ) ) ) ) );
		$id = $this->channel_with( array( 'rules' => array( 'include' => array( 'post_tag' => array( $tag ) ) ) ), '13' );

		$post = get_post( self::factory()->post->create() );
		wp_set_object_terms( $post->ID, array( $cterm ), 'category' );
		$this->assertSame( array(), $this->rules->automatic_for( $post ) );

		wp_set_object_terms( $post->ID, array( $tag ), 'post_tag' );
		$this->assertSame( array( $id ), $this->ids( $this->rules->automatic_for( $post ) ) );
	}

	public function test_context_terms_and_skip_override_saved_values(): void {
		$this->reset_channels();
		$cat  = $this->term( 'category' );
		$id   = $this->channel_with( array( 'rules' => array( 'include' => array( 'category' => array( $cat ) ) ) ), '14' );
		$post = get_post( self::factory()->post->create() );
		wp_set_object_terms( $post->ID, array( 1 ), 'category' );

		$this->assertSame( array(), $this->rules->channels_for( $post ) );

		$ctx = PostContext::from_array( array( 'terms' => array( 'category' => array( $cat ) ) ) );
		$this->assertSame( array( $id ), $this->ids( $this->rules->channels_for( $post, $ctx ) ) );
		$this->assertSame( array( 'category' => array( $cat ) ), $this->rules->terms_of( $post, $ctx ) );

		$skip = PostContext::from_array(
			array(
				'terms' => array( 'category' => array( $cat ) ),
				'skip'  => true,
			)
		);
		$this->assertSame( array(), $this->rules->channels_for( $post, $skip ) );

		update_post_meta( $post->ID, Rules::META_SKIP, '1' );
		$this->assertSame(
			array( $id ),
			$this->ids(
				$this->rules->channels_for(
					$post,
					PostContext::from_array(
						array(
							'skip'  => false,
							'terms' => array( 'category' => array( $cat ) ),
						)
					)
				)
			)
		);
	}

	public function test_paused_channel_is_never_selected_even_manually(): void {
		$paused = $this->channels->all( array( 'status' => 'paused' ) )[0]->id;
		$post   = get_post( self::factory()->post->create() );
		update_post_meta( $post->ID, Rules::META_CHANNELS, array( $paused ) );

		$this->assertSame( array(), $this->rules->channels_for( $post ) );
		$ctx = PostContext::from_array( array( 'channels' => array( $paused ) ) );
		$this->assertSame( array(), $this->rules->channels_for( $post, $ctx ) );
	}
}
