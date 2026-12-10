<?php
/**
 * @package Voceador
 */

use Voceador\Admin\ConnectionsPage;
use Voceador\Admin\Messages;
use Voceador\AppCredentials;
use Voceador\ChannelRepository;
use Voceador\Channels\ChannelRegistry;
use Voceador\Channels\FacebookPageAdapter;
use Voceador\Crypto;
use Voceador\GraphClient;
use Voceador\Installer;
use Voceador\Logger;
use Voceador\Notices;
use Voceador\OAuth\Facebook;
use Voceador\Schema;
use Voceador\Settings;
use Voceador\TokenManager;

class ConnectionsPageTest extends WP_UnitTestCase {

	private ConnectionsPage $page;
	private AppCredentials $app;
	private ChannelRepository $channels;
	private Facebook $oauth;
	private ChannelRegistry $registry;
	private GraphClient $graph;
	private Logger $logger;
	private Settings $settings;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		delete_option( VOCEADOR_PREFIX . AppCredentials::OPTION );
		delete_option( VOCEADOR_PREFIX . Notices::OPTION );

		$crypto         = new Crypto( str_repeat( 'k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) );
		$schema         = new Schema( $wpdb );
		$this->logger   = new Logger( $wpdb, $schema, 'debug' );
		$this->settings = new Settings();
		$this->graph    = new GraphClient( $this->settings, $this->logger );
		$this->app      = new AppCredentials( $crypto );
		$this->channels = new ChannelRepository( $wpdb, $schema, $crypto );
		$this->oauth    = new Facebook( $this->app, $this->graph, $this->channels, $crypto, $this->settings, $this->logger );
		$this->registry = new ChannelRegistry( array( 'facebook_page' => fn() => new FacebookPageAdapter( $this->graph, $this->settings ) ) );
		$this->page     = new ConnectionsPage( $this->app, $this->oauth, $this->channels, new TokenManager( $this->app, $this->graph, $this->channels, $this->logger ), $this->registry );

		// El instalador ya concede Installer::CAPABILITY al rol administrator; no se repite
		// aquí porque mutar $wp_roles se filtra entre tests.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function render(): string {
		ob_start();
		$this->page->render();

		return (string) ob_get_clean();
	}

	public function tear_down(): void {
		unset( $_GET['voceador_msg'], $_GET['voceador_error'] );
		parent::tear_down();
	}

	public function test_unknown_message_id_is_not_rendered(): void {
		$_GET['voceador_msg']   = '<script>alert(1)</script>';
		$_GET['voceador_error'] = 'Texto libre inventado';

		$html = $this->render();

		$this->assertStringNotContainsString( 'alert(1)', $html );
		$this->assertStringNotContainsString( 'Texto libre inventado', $html );
		$this->assertStringNotContainsString( 'class="notice notice-error', $html );
	}

	public function test_known_message_id_is_rendered_with_its_text(): void {
		$_GET['voceador_msg'] = 'credentials_saved';

		$this->assertStringContainsString( 'Credenciales guardadas.', $this->render() );
	}

	public function test_error_detail_is_shown_once_from_the_transient_not_the_url(): void {
		Messages::remember_detail( 'oauth_failed', 'Detalle <b>Graph</b>' );
		$_GET['voceador_error'] = 'oauth_failed';

		$html = $this->render();
		$this->assertStringContainsString( 'La conexión con Facebook falló. Detalle &lt;b&gt;Graph&lt;/b&gt;', $html );
		$this->assertStringNotContainsString( 'Detalle', $this->render(), 'El detalle se muestra una sola vez.' );
	}

	public function test_detail_is_not_shown_with_another_message_and_is_consumed(): void {
		Messages::remember_detail( 'oauth_failed', 'Error viejo de Graph' );
		$_GET['voceador_msg'] = 'credentials_saved';

		$html = $this->render();
		$this->assertStringContainsString( 'Credenciales guardadas.', $html );
		$this->assertStringNotContainsString( 'Error viejo', $html );

		unset( $_GET['voceador_msg'] );
		$_GET['voceador_error'] = 'oauth_failed';
		$this->assertStringNotContainsString( 'Error viejo', $this->render(), 'El transient se borró al pintar otro aviso.' );
	}

	public function test_detail_is_per_user(): void {
		Messages::remember_detail( 'oauth_failed', 'Detalle del primero' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['voceador_error'] = 'oauth_failed';

		$this->assertStringNotContainsString( 'Detalle del primero', $this->render() );
	}

	public function test_save_app_redirects_with_a_message_id(): void {
		$nonce                = wp_create_nonce( ConnectionsPage::ACTION_SAVE_APP );
		$_POST['_wpnonce']    = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;
		$_POST['app_id']      = '123';

		$location = null;
		$capture  = static function ( $to ) use ( &$location ) {
			$location = $to;
			throw new RuntimeException( 'redirect' );
		};
		add_filter( 'wp_redirect', $capture );

		try {
			$this->page->handle_save_app();
			$this->fail( 'Debe redirigir.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $capture );
			unset( $_POST['_wpnonce'], $_REQUEST['_wpnonce'], $_POST['app_id'] );
		}

		$this->assertStringContainsString( 'voceador_msg=credentials_saved', (string) $location );
	}

	public function test_messages_url_and_text(): void {
		$this->assertSame( 'http://x.test/?a=1&voceador_msg=disconnected', Messages::url( 'http://x.test/?a=1', 'disconnected' ) );
		$this->assertStringContainsString( 'voceador_error=no_code', Messages::url( 'http://x.test/', 'no_code', 'error' ) );
		$this->assertNull( Messages::text( 'nope' ) );
		$this->assertNotNull( Messages::text( 'settings_saved' ) );
	}

	public function test_menu_is_registered_with_the_plugin_capability(): void {
		global $menu, $submenu;
		$menu    = array();
		$submenu = array();

		$this->page->register_hooks();
		do_action( 'admin_menu' );

		// $menu queda indexado por posición (76 aquí, no 0..n), así que no se puede
		// combinar array_column() con array_search() sobre el resultado reindexado.
		$entry = null;
		foreach ( $menu as $item ) {
			if ( ConnectionsPage::SLUG === $item[2] ) {
				$entry = $item;
				break;
			}
		}

		$this->assertNotNull( $entry, 'El menú de Voceador está registrado.' );
		$this->assertSame( Installer::CAPABILITY, $entry[1] );
	}

	public function test_render_app_form_warns_when_the_redirect_uri_is_not_https(): void {
		$this->assertStringStartsNotWith( 'https://', $this->oauth->redirect_uri(), 'El sitio de pruebas sirve por HTTP.' );

		$html = $this->render();

		$this->assertStringContainsString( 'Meta exige que la URI de redirección use HTTPS', $html );
	}

	public function test_render_asks_for_the_app_before_offering_to_connect(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'App ID', $html );
		$this->assertStringContainsString( $this->oauth->redirect_uri(), $html, 'Muestra la URI que hay que registrar en Meta.' );
		$this->assertStringNotContainsString( Facebook::ACTION_START, $html, 'Sin app configurada no se ofrece conectar.' );

		$this->app->save( '111222333', 'secreto' );
		$html = $this->render();
		$this->assertStringContainsString( Facebook::ACTION_START, $html );
	}

	public function test_channel_row_offers_reconnect_and_shows_expiry(): void {
		$this->app->save( '111222333', 'secreto' );
		$id = $this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'Prueba',
				'remote_id'   => '1001',
				'credentials' => array( 'access_token' => 'T' ),
				'health'      => array(
					'message'        => 'Token válido.',
					'expires_at'     => '2026-12-31 00:00:00',
					'scopes'         => array( 'pages_show_list', 'pages_manage_posts' ),
					'missing_scopes' => array( 'pages_read_engagement' ),
				),
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'Reconectar', $html );
		$this->assertStringContainsString( '2026-12-31 00:00:00', $html );
		$this->assertStringContainsString( (string) $id, $html );
		$this->assertStringContainsString( 'Página de Facebook', $html, 'Muestra la etiqueta del tipo de canal.' );
		$this->assertStringContainsString( 'Permisos: pages_show_list, pages_manage_posts', $html );
		$this->assertStringContainsString( 'Faltan: pages_read_engagement', $html );
	}

	public function test_channel_row_shows_scopes_and_token_type_before_the_first_health_check(): void {
		$this->app->save( '111222333', 'secreto' );
		$this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'Recién conectada',
				'remote_id'   => '3003',
				'credentials' => array( 'access_token' => 'T' ),
				'scopes'      => array( 'pages_show_list', 'pages_manage_posts' ),
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'Permisos: pages_show_list, pages_manage_posts', $html, 'Un canal recién conectado ya enseña qué concedió Facebook.' );
		$this->assertStringContainsString( 'Faltan: pages_read_engagement, pages_manage_engagement', $html );
	}

	public function test_channel_row_shows_the_token_type_from_health(): void {
		$this->app->save( '111222333', 'secreto' );
		$this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'Prueba',
				'remote_id'   => '4004',
				'credentials' => array( 'access_token' => 'T' ),
				'health'      => array(
					'message' => 'Token válido.',
					'type'    => 'PAGE',
				),
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'Token: PAGE', $html );
	}

	public function test_channel_row_with_no_health_shows_neither_permissions_line(): void {
		$this->app->save( '111222333', 'secreto' );
		$this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'Recién conectada',
				'remote_id'   => '2002',
				'credentials' => array( 'access_token' => 'T' ),
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( '—', $html, 'Sin revisión aún, se imprime el guion.' );
		$this->assertStringNotContainsString( 'Permisos:', $html );
		$this->assertStringNotContainsString( 'Faltan:', $html );
	}

	public function test_channel_action_nonces_are_unambiguous(): void {
		$this->assertNotSame(
			wp_create_nonce( ConnectionsPage::ACTION_CHANNEL . '_check_1|23' ),
			wp_create_nonce( ConnectionsPage::ACTION_CHANNEL . '_check_12|3' )
		);
	}

	public function test_redirect_uri_field_has_a_copy_button(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'navigator.clipboard.writeText', $html );
	}

	public function test_render_never_prints_the_secret_or_a_token(): void {
		$this->app->save( '111222333', 'secreto-de-la-app' );
		$this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'Prueba',
				'remote_id'   => '1001',
				'remote_name' => 'Página',
				'credentials' => array( 'access_token' => 'EAAtoken-secretisimo' ),
			)
		);

		$html = $this->render();

		$this->assertStringNotContainsString( 'secreto-de-la-app', $html );
		$this->assertStringNotContainsString( 'EAAtoken-secretisimo', $html );
		$this->assertStringContainsString( 'Prueba', $html );
		$this->assertStringContainsString( '1001', $html );
	}

	public function test_render_lists_candidate_pages_after_the_callback(): void {
		$this->app->save( '111222333', 'secreto' );
		$this->oauth->store_candidates(
			array(
				array(
					'id'           => '1001',
					'name'         => 'Una <b>rara</b>',
					'access_token' => 'T1',
				),
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'name="pages[1001]"', $html );
		$this->assertStringContainsString( 'Una &lt;b&gt;rara&lt;/b&gt;', $html, 'El nombre se escapa.' );
		$this->assertStringNotContainsString( 'T1', $html );
	}

	public function test_render_candidates_prefills_the_alias_of_an_already_connected_page(): void {
		$this->app->save( '111222333', 'secreto' );
		$this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'Portada',
				'remote_id'   => '1001',
				'remote_name' => 'Diario Voceador',
				'credentials' => array( 'access_token' => 'T' ),
			)
		);
		$this->oauth->store_candidates(
			array(
				array(
					'id'           => '1001',
					'name'         => 'Diario Voceador',
					'access_token' => 'T1',
				),
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'value="Portada"', $html, 'Reconectar no debe renombrar el canal.' );
		$this->assertStringNotContainsString( 'value="Diario Voceador"', $html );
		$this->assertStringContainsString( 'Ya conectada: se actualizará el token.', $html );
	}

	public function test_render_candidates_only_prechecks_already_connected_pages(): void {
		$this->app->save( '111222333', 'secreto' );
		$this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'Portada',
				'remote_id'   => '1001',
				'remote_name' => 'Diario Voceador',
				'credentials' => array( 'access_token' => 'T' ),
			)
		);
		$this->oauth->store_candidates(
			array(
				array(
					'id'           => '1001',
					'name'         => 'Diario Voceador',
					'access_token' => 'T1',
				),
				array(
					'id'           => '2002',
					'name'         => 'Otra Página',
					'access_token' => 'T2',
				),
			)
		);

		$html = $this->render();

		$this->assertMatchesRegularExpression( '/name="connect\[\]" value="1001" checked/', $html, 'La ya conectada sigue marcada para renovar su token.' );
		$this->assertMatchesRegularExpression( '/name="connect\[\]" value="2002"\s*\/>/', $html, 'Una Página nueva no se marca sola: conectarla publicaría en ella.' );
	}

	public function test_render_app_form_warns_when_the_secret_cannot_be_decrypted(): void {
		// La app se cifra con otra clave: has_secret() sigue siendo true (hay algo guardado),
		// pero app_secret() no puede descifrarlo, como pasaría si cambiaran las salts del sitio.
		$this->app->save( '111222333', 'secreto' );
		$app_roto = new AppCredentials( new Crypto( str_repeat( 'z', SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) );
		$page     = new ConnectionsPage( $app_roto, $this->oauth, $this->channels, new TokenManager( $app_roto, $this->graph, $this->channels, $this->logger ), $this->registry );

		ob_start();
		$page->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'El secreto guardado ya no se puede descifrar', $html );
		$this->assertStringNotContainsString( 'Déjalo en blanco para conservarlo.', $html );
	}

	public function test_notices_are_rendered_escaped_and_can_be_dismissed(): void {
		Notices::add( 'roto', 'Canal "X" <script>alert(1)</script>' );

		ob_start();
		$this->page->render_notices();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringContainsString( ConnectionsPage::ACTION_CHANNEL, $html );
	}

	public function test_notices_are_hidden_from_users_without_the_capability(): void {
		Notices::add( 'roto', 'Canal pausado' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		ob_start();
		$this->page->render_notices();

		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_save_app_keeps_the_secret_when_the_field_is_empty(): void {
		$this->app->save( '111222333', 'secreto' );

		$this->page->save_app_from(
			array(
				'app_id'              => '999',
				'app_secret'          => '',
				'business_management' => '1',
			)
		);

		$this->assertSame( '999', $this->app->app_id() );
		$this->assertSame( 'secreto', $this->app->app_secret() );
		$this->assertTrue( $this->app->business_management() );

		$this->page->save_app_from(
			array(
				'app_id'     => '999',
				'app_secret' => 'nuevo',
			)
		);
		$this->assertSame( 'nuevo', $this->app->app_secret() );
		$this->assertFalse( $this->app->business_management(), 'La casilla desmarcada se guarda como falsa.' );
	}

	public function test_channel_action_disconnect_removes_channel_and_notice(): void {
		$id = $this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'Prueba',
				'remote_id'   => '1001',
				'credentials' => array( 'access_token' => 'T' ),
			)
		);
		Notices::add( Notices::key_for_channel( $id ), 'Pausado' );

		$this->assertSame( 'disconnected', $this->page->run_channel_action( 'disconnect', $id ) );
		$this->assertNull( $this->channels->find( $id ) );
		$this->assertArrayNotHasKey( Notices::key_for_channel( $id ), Notices::all() );

		$this->assertSame( 'missing', $this->page->run_channel_action( 'disconnect', 999999 ) );
	}
}
