<?php
/**
 * @package Voceador
 */

use Voceador\Admin\SettingsPage;
use Voceador\ChannelRepository;
use Voceador\Crypto;
use Voceador\Installer;
use Voceador\Schema;
use Voceador\Settings;

class SettingsPageTest extends WP_UnitTestCase {

	private SettingsPage $page;
	private Settings $settings;
	private ChannelRepository $channels;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		delete_option( VOCEADOR_PREFIX . Settings::OPTION );
		$this->settings = new Settings();
		$this->channels = new ChannelRepository( $wpdb, new Schema( $wpdb ), new Crypto( str_repeat( 'k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) );
		$this->page     = new SettingsPage( $this->settings, $this->channels );
		foreach ( $this->channels->all() as $channel ) {
			$this->channels->delete( $channel->id );
		}
	}

	public function tear_down(): void {
		unset( $_POST['_wpnonce'], $_REQUEST['_wpnonce'], $_POST['general'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function as_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function channel( array $settings = array() ): int {
		return (int) $this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'Local prueba',
				'remote_id' => '555',
				'settings'  => $settings,
			)
		);
	}

	/**
	 * Entrada de canal con todas las rutas marcadas como "Heredar" salvo las indicadas.
	 *
	 * @param string[] $custom Rutas personalizadas.
	 * @param array    $values Valores del formulario.
	 * @return array
	 */
	private function channel_input( array $custom, array $values = array() ): array {
		$inherit = array();
		foreach ( $this->page->channel_paths() as $path ) {
			if ( ! in_array( $path, $custom, true ) ) {
				$inherit[ $path ] = '1';
			}
		}

		return array( 'inherit' => $inherit ) + $values;
	}

	public function test_sanitize_general_rejects_unknown_post_types_taxonomies_and_terms(): void {
		$cat   = self::factory()->category->create();
		$tag   = self::factory()->tag->create();
		$other = self::factory()->tag->create();

		$tree = $this->page->sanitize_general(
			array(
				'rules' => array(
					'post_types' => array( 'post', 'no_existe', 'page', 'attachment' ),
					'include'    => array(
						'category'  => array( (string) $cat, '999999', $tag ),
						'inventada' => array( $cat ),
					),
					'exclude'    => array(
						'post_tag' => array( $other ),
						'category' => array(),
					),
				),
			)
		);

		$this->assertSame( array( 'post', 'page' ), $tree['rules']['post_types'], 'Tipos desconocidos y adjuntos fuera.' );
		$this->assertSame( array( 'category' => array( $cat ) ), $tree['rules']['include'], 'Taxonomía inventada, término inexistente y término de otra taxonomía fuera.' );
		$this->assertSame( array( 'post_tag' => array( $other ) ), $tree['rules']['exclude'], 'Listas vacías se omiten.' );
	}

	public function test_sanitize_general_keeps_multiline_templates_as_plain_text(): void {
		$tree = $this->page->sanitize_general(
			array(
				'templates' => array(
					'caption'    => "{title}\n\n<b>Hola</b> {social_message}\n<script>x</script>",
					'comment'    => "Lee más:\n{permalink}",
					'utm'        => 'utm_source=facebook&utm_campaign={channel_alias}',
					'max_length' => '-40',
				),
				'execution' => array( 'comment_enabled' => '1' ),
			)
		);

		$this->assertSame( "{title}\n\nHola {social_message}", $tree['templates']['caption'] );
		$this->assertSame( "Lee más:\n{permalink}", $tree['templates']['comment'] );
		$this->assertSame( 'utm_source=facebook&utm_campaign={channel_alias}', $tree['templates']['utm'] );
		$this->assertSame( 40, $tree['templates']['max_length'] );
		$this->assertTrue( $tree['execution']['comment_enabled'] );

		$off = $this->page->sanitize_general( array() );
		$this->assertFalse( $off['execution']['comment_enabled'], 'Casilla sin marcar = desactivado.' );
		$this->assertSame( array(), $off['rules']['post_types'] );
	}

	public function test_social_fallback_accepts_only_known_sources_in_order(): void {
		$tree = $this->page->sanitize_general(
			array( 'templates' => array( 'social_fallback' => array( 'title', 'html', 'excerpt', 'title', '' ) ) )
		);

		$this->assertSame( array( 'title', 'excerpt' ), $tree['templates']['social_fallback'] );
	}

	public function test_empty_social_fallback_falls_back_to_default_chain(): void {
		$tree = $this->page->sanitize_general( array( 'templates' => array( 'social_fallback' => array( '', '', 'html' ) ) ) );

		$this->assertSame( array( 'message', 'excerpt', 'title' ), $tree['templates']['social_fallback'] );
	}

	public function test_templates_line_endings_are_normalized(): void {
		$general = $this->page->sanitize_general(
			array(
				'templates' => array(
					'caption' => "{title} | {site_name}\r\n\r\n{social_message}",
					'comment' => "Uno\rDos",
				),
			)
		);
		$this->assertSame( "{title} | {site_name}\n\n{social_message}", $general['templates']['caption'] );
		$this->assertSame( "Uno\nDos", $general['templates']['comment'] );

		$channel = $this->page->sanitize_channel( $this->channel_input( array( 'templates.caption' ), array( 'templates' => array( 'caption' => "A\r\nB" ) ) ) );
		$this->assertSame( "A\nB", $channel['templates']['caption'] );
	}

	public function test_save_with_nonce_and_capability_saves_and_redirects(): void {
		$this->as_admin();
		// Otros tests pueden tocar el rol: se concede al usuario para no depender del orden.
		wp_get_current_user()->add_cap( Installer::CAPABILITY );
		$nonce                = wp_create_nonce( SettingsPage::ACTION_SAVE );
		$_POST['_wpnonce']    = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;
		$_POST['general']     = array( 'templates' => array( 'caption' => 'Guardado {title}' ) );

		$location = null;
		$capture  = static function ( $to ) use ( &$location ) {
			$location = $to;
			throw new RuntimeException( 'redirect' );
		};
		add_filter( 'wp_redirect', $capture );

		try {
			$this->page->handle_save();
			$this->fail( 'Debe redirigir.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $capture );
		}

		$this->assertSame( 'Guardado {title}', $this->settings->get( 'templates.caption' ) );
		$this->assertStringContainsString( 'page=' . SettingsPage::SLUG, (string) $location );
		$this->assertStringContainsString( 'voceador_msg=settings_saved', (string) $location );
	}

	public function test_channel_inherit_removes_key_and_custom_sets_it(): void {
		$id = $this->channel( array( 'image' => array( 'fb_size' => 'full' ) ) );
		$this->as_admin();

		$this->page->save_from(
			array(
				'channels' => array(
					$id => $this->channel_input(
						array( 'templates.caption', 'rules.enabled' ),
						array( 'templates' => array( 'caption' => "Hola\n{title}" ) )
					),
				),
			)
		);

		$saved = $this->channels->find( $id )->settings;
		$this->assertSame(
			array(
				'image'     => array( 'fb_size' => 'full' ),
				'rules'     => array( 'enabled' => false ),
				'templates' => array( 'caption' => "Hola\n{title}" ),
			),
			$saved,
			'Solo se guardan las rutas sin "Heredar"; lo ajeno al formulario se conserva.'
		);

		$this->page->save_from(
			array( 'channels' => array( $id => $this->channel_input( array( 'rules.enabled' ), array( 'rules' => array( 'enabled' => '1' ) ) ) ) )
		);

		$this->assertSame(
			array(
				'image' => array( 'fb_size' => 'full' ),
				'rules' => array( 'enabled' => true ),
			),
			$this->channels->find( $id )->settings,
			'Volver a heredar borra la clave y poda la rama vacía.'
		);
	}

	public function test_channel_include_overrides_only_the_touched_taxonomy(): void {
		$cat = self::factory()->category->create();
		$id  = $this->channel();
		$this->as_admin();

		$this->page->save_from(
			array(
				'channels' => array(
					$id => $this->channel_input(
						array( 'rules.include.category', 'templates.max_length' ),
						array(
							'rules'     => array( 'include' => array( 'category' => array( $cat, 'x' ) ) ),
							'templates' => array( 'max_length' => '280' ),
						)
					),
				),
			)
		);

		$saved = $this->channels->find( $id )->settings;
		$this->assertSame( array( 'category' => array( $cat ) ), $saved['rules']['include'] );
		$this->assertSame( 280, $saved['templates']['max_length'] );
	}

	public function test_general_save_replaces_term_lists(): void {
		$cat = self::factory()->category->create();
		$tag = self::factory()->tag->create();
		$this->as_admin();

		$this->page->save_from( array( 'general' => array( 'rules' => array( 'include' => array( 'category' => array( $cat ) ) ) ) ) );
		$this->assertSame( array( 'category' => array( $cat ) ), $this->settings->get( 'rules.include' ) );

		$this->page->save_from( array( 'general' => array( 'rules' => array( 'include' => array( 'post_tag' => array( $tag ) ) ) ) ) );
		$this->assertSame( array( 'post_tag' => array( $tag ) ), $this->settings->get( 'rules.include' ), 'Quitar una taxonomía la borra, no se fusiona.' );
	}

	public function test_without_path_prunes_empty_branches(): void {
		$tree = array(
			'templates' => array( 'caption' => 'x' ),
			'rules'     => array(
				'include' => array( 'category' => array( 1 ) ),
				'enabled' => false,
			),
		);

		$this->assertSame(
			array( 'rules' => $tree['rules'] ),
			Settings::without_path( $tree, 'templates.caption' )
		);
		$this->assertSame(
			array(
				'templates' => array( 'caption' => 'x' ),
				'rules'     => array( 'enabled' => false ),
			),
			Settings::without_path( $tree, 'rules.include.category' )
		);
		$this->assertSame( $tree, Settings::without_path( $tree, 'no.existe' ) );
	}

	public function test_save_requires_manage_capability_and_nonce(): void {
		$_POST['general'] = array( 'templates' => array( 'caption' => 'Pirata' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		try {
			$this->page->handle_save();
			$this->fail( 'Sin capacidad debe morir.' );
		} catch ( WPDieException $e ) {
			$this->assertNull( get_option( VOCEADOR_PREFIX . Settings::OPTION, null ) );
		}

		$this->as_admin();
		unset( $_POST['_wpnonce'], $_REQUEST['_wpnonce'] );
		try {
			$this->page->handle_save();
			$this->fail( 'Sin nonce debe morir.' );
		} catch ( WPDieException $e ) {
			$this->assertNull( get_option( VOCEADOR_PREFIX . Settings::OPTION, null ) );
		}
	}

	public function test_render_lists_placeholders_and_channels(): void {
		$this->channel();
		$this->as_admin();
		self::factory()->post->create( array( 'post_title' => 'Nota publicada de prueba' ) );

		ob_start();
		$this->page->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '{social_message}', $html );
		$this->assertStringContainsString( '{channel_alias}', $html );
		$this->assertStringContainsString( 'Local prueba', $html );
		$this->assertStringContainsString( 'Personalizar', $html );
		$this->assertStringContainsString( 'Heredar', $html );
		$this->assertStringContainsString( 'name="channels[', $html, 'Hay campos por canal.' );
		$this->assertStringContainsString( 'Nota publicada de prueba', $html, 'El selector de vista previa lista notas publicadas.' );
		$this->assertStringContainsString( SettingsPage::ACTION_SAVE, $html );
		$this->assertStringContainsString( '_wpnonce', $html );
	}

	public function test_render_keeps_selected_terms_beyond_the_option_limit(): void {
		$this->as_admin();
		// 500 categorías que ordenan antes (por nombre) que las elegidas.
		for ( $i = 0; $i < 500; $i++ ) {
			wp_insert_term( sprintf( 'A %03d', $i ), 'category' );
		}
		$general = self::factory()->category->create( array( 'name' => 'Zz general' ) );
		$own     = self::factory()->category->create( array( 'name' => 'Zz canal' ) );
		$this->settings->update( array( 'rules' => array( 'include' => array( 'category' => array( $general ) ) ) ) );
		$channel = $this->channel( array( 'rules' => array( 'exclude' => array( 'category' => array( $own ) ) ) ) );

		ob_start();
		$this->page->render();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<option value="' . $general . '"[^>]*selected/', $html, 'La categoría elegida en general sigue en el selector.' );
		$this->assertMatchesRegularExpression( '/<option value="' . $own . '"[^>]*selected/', $html, 'La del canal también.' );
		$this->assertStringContainsString( 'name="channels[' . $channel . '][rules][exclude][category][]"', $html );
	}
}
