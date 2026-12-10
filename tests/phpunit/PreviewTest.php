<?php
/**
 * @package Voceador
 */

use Voceador\ChannelRepository;
use Voceador\Channels\ChannelRegistry;
use Voceador\Channels\FacebookPageAdapter;
use Voceador\Channels\Media;
use Voceador\Crypto;
use Voceador\GraphClient;
use Voceador\JobRepository;
use Voceador\Logger;
use Voceador\PostContext;
use Voceador\Preview;
use Voceador\Publisher;
use Voceador\Queue;
use Voceador\Rules;
use Voceador\Schema;
use Voceador\Settings;
use Voceador\Templates;
use Voceador\Tests\Fixtures\GraphResponses;

class PreviewTest extends WP_UnitTestCase {

	private Settings $settings;
	private ChannelRepository $channels;
	private JobRepository $jobs;
	private Publisher $publisher;
	private Preview $preview;
	private array $requests  = array();
	private array $responses = array();
	private int $channel_id;
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		delete_option( VOCEADOR_PREFIX . Settings::OPTION );
		_set_cron_array( array() );

		$schema         = new Schema( $wpdb );
		$logger         = new Logger( $wpdb, $schema, 'debug' );
		$this->settings = new Settings();
		$this->jobs     = new JobRepository( $wpdb, $schema );
		$this->channels = new ChannelRepository( $wpdb, $schema, new Crypto( str_repeat( 'k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) );
		$graph          = new GraphClient( $this->settings, $logger );
		$registry       = new ChannelRegistry( array( 'facebook_page' => fn() => new FacebookPageAdapter( $graph, $this->settings ) ) );

		$this->publisher = new Publisher( $this->jobs, $this->channels, $registry, new Templates( $this->settings ), $this->settings, $logger, new Queue( $this->jobs, $logger ), new Rules( $this->channels, $this->settings ) );
		$this->preview   = new Preview( $this->settings, $this->channels, $registry );

		$this->channel_id = $this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'Página & Co',
				'remote_id'   => '1001',
				'credentials' => array( 'access_token' => 'EAAt' ),
			)
		);
		$this->post_id    = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Café &amp; "pan" <b>caliente</b>',
				'post_excerpt' => 'Un extracto [gallery] con <em>HTML</em>.',
			)
		);
		$this->thumbnail( $this->post_id );

		$this->requests  = array();
		$this->responses = array();
		add_filter( 'pre_http_request', array( $this, 'capture' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'capture' ), 10 );
		parent::tear_down();
	}

	public function capture( $pre, array $args, string $url ) {
		$this->requests[] = array(
			'url'  => $url,
			'args' => $args,
		);
		return array_shift( $this->responses ) ?? GraphResponses::ok( array( 'id' => '0' ) );
	}

	private function thumbnail( int $post_id ): void {
		$attach = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg', $post_id );
		set_post_thumbnail( $post_id, $attach );
	}

	/**
	 * Vista previa de un canal por id.
	 */
	private function row( array $preview, int $channel_id ): array {
		foreach ( $preview as $row ) {
			if ( $row['channel_id'] === $channel_id ) {
				return $row;
			}
		}
		$this->fail( "Sin vista previa para el canal {$channel_id}." );
	}

	private function codes( array $row ): array {
		return array_column( $row['warnings'], 'code' );
	}

	/**
	 * Publica el post por el Publisher real y devuelve [caption, comentario] enviados a Graph.
	 */
	private function publish( int $post_id ): array {
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$this->responses[] = GraphResponses::ok( array( 'id' => '1001_7_1' ) );

		$id = $this->jobs->create_if_absent( $post_id, $this->channel_id ) ?? $this->jobs->find_for_post_and_channel( $post_id, $this->channel_id )->id;
		$this->assertSame( 'published', $this->publisher->run( $id ) );
		$this->assertSame( 'done', $this->publisher->run_comment( $id ) );

		$caption = null;
		$comment = null;
		foreach ( $this->requests as $request ) {
			if ( str_ends_with( $request['url'], '/1001/photos' ) ) {
				$caption = $request['args']['body']['caption'];
			}
			if ( str_ends_with( $request['url'], '/1001_7/comments' ) ) {
				$comment = $request['args']['body']['message'];
			}
		}

		return array( $caption, $comment );
	}

	private function use_rich_templates(): void {
		$this->settings->update(
			array(
				'templates' => array(
					'caption' => "{title} — {channel_alias}\n\n{social_message}\n{date}\n{permalink}",
					'comment' => 'Lee más: {permalink}',
					'utm'     => 'utm_source=facebook&utm_campaign={channel_alias}',
				),
				// Foto por URL: el cuerpo de la petición es un array y se compara exacto.
				'image'     => array( 'fb_mode' => 'url' ),
			)
		);
	}

	public function test_preview_equals_published_caption_and_comment(): void {
		$this->use_rich_templates();
		update_post_meta( $this->post_id, '_voceador_message_fb', 'Texto social con &amp; entidades' );

		$row = $this->row( $this->preview->for_post( get_post( $this->post_id ), PostContext::none() ), $this->channel_id );

		list( $caption, $comment ) = $this->publish( $this->post_id );

		$this->assertNotNull( $caption );
		$this->assertSame( $caption, $row['caption'] );
		$this->assertSame( $comment, $row['comment'] );
		$this->assertSame( array(), $row['warnings'] );
		$this->assertSame( 'Página & Co', $row['alias'] );
		$this->assertSame( 0, $row['max_length'] );
	}

	public function test_channel_social_fallback_applies_to_publish_and_preview(): void {
		$this->settings->update(
			array(
				'templates' => array(
					'caption' => '{social_message}',
					'comment' => '{permalink}',
				),
				'image'     => array( 'fb_mode' => 'url' ),
			)
		);
		update_post_meta( $this->post_id, '_voceador_message_fb', 'Texto social' );
		$this->channels->update( $this->channel_id, array( 'settings' => array( 'templates' => array( 'social_fallback' => array( 'title' ) ) ) ) );

		$row   = $this->row( $this->preview->for_post( get_post( $this->post_id ), PostContext::none() ), $this->channel_id );
		$title = $row['caption'];
		$this->assertStringContainsString( 'caliente', $title, 'La cadena del canal (solo título) gana a la general.' );
		$this->assertStringNotContainsString( 'Texto social', $title );

		$form = $this->row(
			$this->preview->for_post( get_post( $this->post_id ), PostContext::none(), array( 'channels' => array( $this->channel_id => array( 'templates' => array( 'social_fallback' => array( 'message' ) ) ) ) ) ),
			$this->channel_id
		);
		$this->assertSame( 'Texto social', $form['caption'], 'La cadena del formulario sin guardar también se respeta.' );

		list( $caption ) = $this->publish( $this->post_id );
		$this->assertSame( $title, $caption );
	}

	public function test_draft_preview_equals_what_is_published_after_publishing(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->use_rich_templates();
		$draft = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_title'  => 'Borrador listo para salir',
			)
		);
		$this->thumbnail( $draft );

		$row = $this->row( $this->preview->for_post( get_post( $draft ), PostContext::none() ), $this->channel_id );
		$this->assertContains( 'provisional_link', $this->codes( $row ) );

		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'publish',
			)
		);
		list( $caption, $comment ) = $this->publish( $draft );

		$this->assertSame( $caption, $row['caption'] );
		$this->assertSame( $comment, $row['comment'] );
	}

	/**
	 * Vista previa del editor (valores sin guardar por PostContext::from_array, como llegan por
	 * REST) contra lo que se publica tras guardar esos mismos valores: carácter por carácter.
	 */
	public function test_editor_preview_from_array_equals_published_after_saving(): void {
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->settings->update(
			array(
				'templates' => array(
					'caption' => "{title}\n\n{social_message}\n{categories}\n{tags_hashtags}",
					'comment' => '{title} | {category} | {permalink}',
				),
				'image'     => array( 'fb_mode' => 'url' ),
			)
		);

		// Creados en este orden: el term_id de Zeta < Alfa y el de Primera < Segunda.
		$zeta    = self::factory()->category->create( array( 'name' => 'Zeta' ) );
		$alfa    = self::factory()->category->create( array( 'name' => 'Alfa' ) );
		$primera = self::factory()->tag->create( array( 'name' => 'Primera' ) );
		$segunda = self::factory()->tag->create( array( 'name' => 'Segunda' ) );

		$draft = self::factory()->post->create(
			array(
				'post_status'  => 'draft',
				'post_title'   => 'Borrador viejo',
				'post_content' => '',
				'post_excerpt' => '',
			)
		);
		$this->thumbnail( $draft );

		$title   = 'Dice "hola" -- y luego... ya';
		$content = "<!-- wp:paragraph -->\n<p>Hola mundo.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Otro párrafo con <strong>negritas</strong>.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Tercero y último.</p>\n<!-- /wp:paragraph -->";

		// El editor manda los términos en el orden en que se marcaron, no en el de publicación.
		$ctx = PostContext::from_array(
			array(
				'title'     => $title,
				'excerpt'   => '',
				'content'   => $content,
				'post_type' => 'post',
				'terms'     => array(
					'category' => array( $zeta, $alfa ),
					'post_tag' => array( $segunda, $primera ),
				),
			)
		);
		$row = $this->row( $this->preview->for_post( get_post( $draft ), $ctx ), $this->channel_id );

		wp_set_object_terms( $draft, array( $zeta, $alfa ), 'category' );
		wp_set_object_terms( $draft, array( $segunda, $primera ), 'post_tag' );
		wp_update_post(
			array(
				'ID'           => $draft,
				'post_title'   => $title,
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);
		list( $caption, $comment ) = $this->publish( $draft );

		$this->assertNotNull( $caption );
		$this->assertStringContainsString( 'Hola mundo. Otro párrafo', $caption, 'Los párrafos no se juntan.' );
		$this->assertStringContainsString( "Alfa, Zeta\n#Primera #Segunda", $caption );
		$this->assertSame( $caption, $row['caption'] );
		$this->assertSame( $comment, $row['comment'] );
	}

	public function test_draft_preview_simulates_final_permalink_and_date(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->settings->update(
			array(
				'templates' => array(
					'caption' => '{date}',
					'comment' => '{permalink}',
				),
			)
		);
		$draft = get_post(
			self::factory()->post->create(
				array(
					'post_status' => 'draft',
					'post_title'  => 'Guardado',
				)
			)
		);
		$this->assertSame( '', $draft->post_name );
		$this->assertSame( '0000-00-00 00:00:00', $draft->post_date_gmt );

		$row = $this->row( $this->preview->for_post( $draft, new PostContext( title: 'Título Nuevo Sin Guardar' ) ), $this->channel_id );

		$this->assertSame( home_url( '/titulo-nuevo-sin-guardar/' ), $row['comment'] );
		$this->assertSame( mysql2date( (string) get_option( 'date_format' ), current_time( 'mysql' ) ), $row['caption'] );
		$this->assertContains( 'provisional_link', $this->codes( $row ) );

		// Una fecha programada se respeta.
		$future = get_post(
			self::factory()->post->create(
				array(
					'post_status' => 'future',
					'post_title'  => 'Programada',
					'post_date'   => '2030-05-04 10:00:00',
				)
			)
		);
		$row    = $this->row( $this->preview->for_post( $future, PostContext::none() ), $this->channel_id );
		$this->assertSame( mysql2date( (string) get_option( 'date_format' ), '2030-05-04 10:00:00' ), $row['caption'] );
		$this->assertContains( 'provisional_link', $this->codes( $row ) );

		// Publicado: el enlace no es provisional.
		$row = $this->row( $this->preview->for_post( get_post( $this->post_id ), PostContext::none() ), $this->channel_id );
		$this->assertNotContains( 'provisional_link', $this->codes( $row ) );
	}

	public function test_form_overrides_apply_without_saving(): void {
		$this->settings->update( array( 'templates' => array( 'caption' => 'Guardado {title}' ) ) );
		$before = get_option( VOCEADOR_PREFIX . Settings::OPTION );
		$other  = $this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'Otra',
				'remote_id' => '2002',
			)
		);
		$post   = get_post( self::factory()->post->create( array( 'post_title' => 'Hola' ) ) );

		$preview = $this->preview->for_post(
			$post,
			PostContext::none(),
			array(
				'general'  => array( 'templates' => array( 'caption' => 'X {title}' ) ),
				'channels' => array(
					$other => array(
						'templates' => array( 'caption' => 'Canal {title}' ),
						'rules'     => array( 'post_types' => array( 'page' ) ),
					),
				),
			)
		);

		$this->assertSame( 'X Hola', $this->row( $preview, $this->channel_id )['caption'] );
		$this->assertSame( 'Canal Hola', $this->row( $preview, $other )['caption'] );
		$this->assertFalse( $this->row( $preview, $other )['automatic'], 'Las reglas del formulario del canal cuentan.' );
		$this->assertFalse( $this->row( $preview, $other )['selected'] );
		$this->assertTrue( $this->row( $preview, $this->channel_id )['selected'] );

		$this->assertSame( $before, get_option( VOCEADOR_PREFIX . Settings::OPTION ), 'La opción guardada no cambia.' );
		$this->assertSame( array(), $this->channels->find( $other )->settings, 'Los ajustes del canal no cambian.' );
		$this->assertSame( 'Guardado Hola', $this->row( $this->preview->for_post( $post, PostContext::none() ), $this->channel_id )['caption'] );
	}

	public function test_warnings(): void {
		$no_engagement = $this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'Sin permiso',
				'remote_id' => '3003',
				'scopes'    => array( 'pages_manage_posts' ),
			)
		);
		$disabled      = $this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'Sin comentario',
				'remote_id' => '4004',
				'settings'  => array( 'execution' => array( 'comment_enabled' => false ) ),
			)
		);
		$short         = $this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'Corto',
				'remote_id' => '5005',
				'settings'  => array( 'templates' => array( 'max_length' => 10 ) ),
			)
		);
		$post          = get_post( self::factory()->post->create( array( 'post_title' => 'Un título bastante largo para recortar' ) ) );

		$preview = $this->preview->for_post( $post, PostContext::none() );

		$row = $this->row( $preview, $no_engagement );
		$this->assertContains( 'comment_missing_permission', $this->codes( $row ) );
		$this->assertNull( $row['comment'] );

		$row = $this->row( $preview, $disabled );
		$this->assertContains( 'comment_disabled', $this->codes( $row ) );
		$this->assertNull( $row['comment'] );
		$this->assertNotContains( 'comment_missing_permission', $this->codes( $row ) );

		$row = $this->row( $preview, $short );
		$this->assertContains( 'truncated', $this->codes( $row ) );
		$this->assertSame( 10, $row['max_length'] );
		$this->assertLessThanOrEqual( 10, mb_strlen( $row['caption'] ) );

		// Post sin imagen destacada y no_image = skip (default).
		foreach ( $preview as $row ) {
			$this->assertContains( 'no_image_skip', $this->codes( $row ) );
			foreach ( $row['warnings'] as $warning ) {
				$this->assertNotSame( '', $warning['message'] );
			}
		}

		// Con imagen no hay aviso, y con no_image = feed tampoco.
		$this->assertNotContains( 'no_image_skip', $this->codes( $this->row( $this->preview->for_post( get_post( $this->post_id ), PostContext::none() ), $this->channel_id ) ) );
		$this->settings->update( array( 'image' => array( 'no_image' => 'feed' ) ) );
		$this->assertNotContains( 'no_image_skip', $this->codes( $this->row( $this->preview->for_post( $post, PostContext::none() ), $this->channel_id ) ) );

		// Canal sin lista de permisos (token manual): el comentario no se salta.
		$row = $this->row( $this->preview->for_post( $post, PostContext::none() ), $this->channel_id );
		$this->assertNotContains( 'comment_missing_permission', $this->codes( $row ) );
		$this->assertNotNull( $row['comment'] );
	}

	public function test_selected_reflects_manual_choice_and_automatic_reflects_rules(): void {
		$pages = $this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'Solo páginas',
				'remote_id' => '6006',
				'settings'  => array( 'rules' => array( 'post_types' => array( 'page' ) ) ),
			)
		);
		$this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'Pausado',
				'remote_id' => '7007',
				'status'    => 'paused',
			)
		);
		$post = get_post( self::factory()->post->create() );

		$preview = $this->preview->for_post( $post, PostContext::none() );
		$this->assertSame( array( $this->channel_id, $pages ), array_column( $preview, 'channel_id' ), 'Solo canales activos.' );
		$this->assertTrue( $this->row( $preview, $this->channel_id )['selected'] );
		$this->assertTrue( $this->row( $preview, $this->channel_id )['automatic'] );
		$this->assertFalse( $this->row( $preview, $pages )['selected'] );
		$this->assertFalse( $this->row( $preview, $pages )['automatic'] );

		// Selección manual en el contexto: manda sobre las reglas.
		$preview = $this->preview->for_post( $post, new PostContext( channels: array( $pages ) ) );
		$this->assertFalse( $this->row( $preview, $this->channel_id )['selected'] );
		$this->assertTrue( $this->row( $preview, $this->channel_id )['automatic'] );
		$this->assertTrue( $this->row( $preview, $pages )['selected'] );
		$this->assertFalse( $this->row( $preview, $pages )['automatic'] );

		// Selección manual guardada.
		update_post_meta( $post->ID, Rules::META_CHANNELS, array( $pages ) );
		$this->assertTrue( $this->row( $this->preview->for_post( $post, PostContext::none() ), $pages )['selected'] );

		// "No publicar": nada seleccionado.
		$preview = $this->preview->for_post( $post, new PostContext( skip: true ) );
		$this->assertSame( array( false, false ), array_column( $preview, 'selected' ) );
	}

	public function test_image_warnings_follow_prepared_media_like_publisher(): void {
		$imageless = get_post( self::factory()->post->create() );
		$codes     = fn( \WP_Post $post ): array => $this->codes( $this->row( $this->preview->for_post( $post, PostContext::none() ), $this->channel_id ) );

		// Imagen de respaldo por filtro en un post sin destacada: se publica, sin aviso.
		$fallback = static fn() => new Media( '', 'https://example.com/respaldo.jpg', 'image/jpeg', 100 );
		add_filter( 'voceador_image', $fallback );
		$this->assertNotContains( 'no_image_skip', $codes( $imageless ) );
		remove_filter( 'voceador_image', $fallback );
		$this->assertContains( 'no_image_skip', $codes( $imageless ) );

		// Un filtro que vacía la imagen de un post con destacada (no_image = skip): se salta.
		$this->assertNotContains( 'no_image_skip', $codes( get_post( $this->post_id ) ) );
		$empty = static fn() => new Media();
		add_filter( 'voceador_image', $empty );
		$this->assertContains( 'no_image_skip', $codes( get_post( $this->post_id ) ) );
		remove_filter( 'voceador_image', $empty );

		// Error al preparar la imagen: la publicación fallaría, aviso con su mensaje.
		$error = static fn() => new \WP_Error( 'media', 'Imagen rota' );
		add_filter( 'voceador_image', $error );
		$row   = $this->row( $this->preview->for_post( get_post( $this->post_id ), PostContext::none() ), $this->channel_id );
		remove_filter( 'voceador_image', $error );
		$this->assertContains( 'media_error', $this->codes( $row ) );
		$this->assertContains( 'Imagen rota', array_column( $row['warnings'], 'message' ) );
		$this->assertNotContains( 'no_image_skip', $this->codes( $row ) );
	}
}
