<?php
/**
 * @package Voceador
 */

use Voceador\ChannelRepository;
use Voceador\Channels\ChannelRegistry;
use Voceador\Channels\FacebookPageAdapter;
use Voceador\Crypto;
use Voceador\EditorIntegration;
use Voceador\GraphClient;
use Voceador\JobRepository;
use Voceador\Logger;
use Voceador\Preview;
use Voceador\Publisher;
use Voceador\Queue;
use Voceador\Rest\PostsController;
use Voceador\Rules;
use Voceador\Schema;
use Voceador\Settings;
use Voceador\Templates;
use Voceador\Tests\Fixtures\FakeAdapter;
use Voceador\Trigger;

class RestPostsControllerTest extends WP_UnitTestCase {

	private JobRepository $jobs;
	private ChannelRepository $channels;
	private int $channel_id;
	private int $post_id;
	private int $http_calls = 0;

	public function set_up(): void {
		parent::set_up();
		global $wpdb, $wp_rest_server;
		delete_option( VOCEADOR_PREFIX . Settings::OPTION );
		_set_cron_array( array() );

		$schema         = new Schema( $wpdb );
		$logger         = new Logger( $wpdb, $schema, 'debug' );
		$settings       = new Settings();
		$this->jobs     = new JobRepository( $wpdb, $schema );
		$this->channels = new ChannelRepository( $wpdb, $schema, new Crypto( str_repeat( 'k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) );
		$graph          = new GraphClient( $settings, $logger );
		$registry       = new ChannelRegistry(
			array(
				'facebook_page' => fn() => new FacebookPageAdapter( $graph, $settings ),
				'fake'          => fn() => new FakeAdapter(),
			)
		);
		$queue          = new Queue( $this->jobs, $logger );
		$publisher      = new Publisher( $this->jobs, $this->channels, $registry, new Templates( $settings ), $settings, $logger, $queue, new Rules( $this->channels, $settings ) );

		$controller = new PostsController( new Preview( $settings, $this->channels, $registry ), $this->jobs, $queue, $publisher, $this->channels, new EditorIntegration( $settings, $this->channels, new Rules( $this->channels, $settings ), $this->jobs ) );

		$wp_rest_server = new WP_REST_Server();
		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );
		do_action( 'rest_api_init', $wp_rest_server );

		$this->channel_id = $this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'Mi Página',
				'remote_id'   => '1001',
				'credentials' => array( 'access_token' => 'EAAt' ),
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->post_id = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Título guardado',
			)
		);

		$this->http_calls = 0;
		add_filter( 'pre_http_request', array( $this, 'count_http' ), 10, 3 );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		remove_filter( 'pre_http_request', array( $this, 'count_http' ), 10 );
		$wp_rest_server = null;
		parent::tear_down();
	}

	public function count_http( $pre ) {
		++$this->http_calls;
		return new WP_Error( 'blocked', 'Sin red en este test.' );
	}

	private function request( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/voceador/v1' . $route );
		if ( 'POST' === $method ) {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $params ) );
		}

		return rest_do_request( $request );
	}

	private function published_job( ?int $channel_id = null, bool $comment_failed = false ): int {
		$job_id = (int) $this->jobs->create_if_absent( $this->post_id, $channel_id ?? $this->channel_id, 'auto' );
		$this->jobs->mark_published( $job_id, '1001_55', 'https://facebook.com/p/55', false );
		if ( $comment_failed ) {
			$this->jobs->mark_comment_failed( $job_id, 'Falló.' );
		}

		return $job_id;
	}

	public function test_permissions(): void {
		$route = '/posts/' . $this->post_id . '/status';

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->request( 'GET', $route )->get_status() );

		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $author );
		$this->assertSame( 403, $this->request( 'GET', $route )->get_status(), 'Autor de un post ajeno.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 200, $this->request( 'GET', $route )->get_status() );

		$this->assertSame( 404, $this->request( 'GET', '/posts/999999/status' )->get_status() );
	}

	public function test_preview_returns_channels_and_uses_unsaved_values(): void {
		$this->channels->insert(
			array(
				'type'      => 'facebook_page',
				'alias'     => 'Otra',
				'remote_id' => '1002',
			)
		);
		$response = $this->request(
			'POST',
			'/posts/' . $this->post_id . '/preview',
			array(
				'title' => 'Título sin guardar',
				'skip'  => 'false',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$channels = $response->get_data()['channels'];
		$this->assertCount( 2, $channels );
		$this->assertStringContainsString( 'Título sin guardar', $channels[0]['caption'] );
		$this->assertTrue( $channels[0]['selected'], 'skip "false" no debe contar como "No publicar".' );

		$skipped = $this->request( 'POST', '/posts/' . $this->post_id . '/preview', array( 'skip' => true ) );
		$this->assertFalse( $skipped->get_data()['channels'][0]['selected'] );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_preview_form_requires_manage_capability(): void {
		$form  = array( 'general' => array( 'templates' => array( 'caption' => 'X {title}' ) ) );
		$route = '/posts/' . $this->post_id . '/preview';

		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $this->request( 'POST', $route, array( 'form' => $form ) )->get_status() );
		$this->assertSame( 200, $this->request( 'POST', $route, array( 'title' => 'T' ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		get_role( 'administrator' )->add_cap( 'voceador_manage' );
		$ok = $this->request( 'POST', $route, array( 'form' => $form ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertStringStartsWith( 'X ', $ok->get_data()['channels'][0]['caption'] );
		get_role( 'administrator' )->remove_cap( 'voceador_manage' );
	}

	public function test_status_shape_and_locked_flag(): void {
		$route = '/posts/' . $this->post_id . '/status';

		$empty = $this->request( 'GET', $route )->get_data();
		$this->assertSame(
			array(
				'locked'      => false,
				'locked_note' => '',
				'jobs'        => array(),
				'pending'     => false,
				'published'   => true,
				'skip'        => false,
			),
			$empty
		);

		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->assertFalse( $this->request( 'GET', '/posts/' . $draft . '/status' )->get_data()['published'] );

		$this->published_job( null, true );
		update_post_meta( $this->post_id, Trigger::META_FIRST_PUBLISHED, '2026-12-10 10:00:00' );

		$data = $this->request( 'GET', $route )->get_data();
		$this->assertTrue( $data['locked'] );
		$this->assertFalse( $data['pending'] );
		$job = $data['jobs'][0];
		$this->assertSame( $this->channel_id, $job['channel_id'] );
		$this->assertSame( 'Mi Página', $job['alias'] );
		$this->assertSame( 'published', $job['status'] );
		$this->assertSame( 'failed', $job['comment_status'] );
		$this->assertSame( 'https://facebook.com/p/55', $job['remote_url'] );
		$this->assertFalse( $job['can_retry'] );
		$this->assertTrue( $job['can_retry_comment'] );
		$this->assertTrue( $job['can_update'] );
		foreach ( array( 'error_message', 'published_at', 'remote_edited_at' ) as $key ) {
			$this->assertArrayHasKey( $key, $job );
		}
	}

	public function test_locked_note_follows_the_jobs(): void {
		$route = '/posts/' . $this->post_id . '/status';
		update_post_meta( $this->post_id, Trigger::META_FIRST_PUBLISHED, '2026-12-10 10:00:00' );

		$job_id = (int) $this->jobs->create_if_absent( $this->post_id, $this->channel_id, 'auto' );
		$this->assertStringStartsWith( 'En cola para publicarse en redes', $this->request( 'GET', $route )->get_data()['locked_note'] );

		$this->jobs->mark_failed( $job_id, 'network', 'Se cayó.' );
		$this->assertStringStartsWith( 'No se publicó en redes', $this->request( 'GET', $route )->get_data()['locked_note'] );

		// Con un canal publicado ya salió en redes, aunque otro siga en cola.
		$this->jobs->mark_published( $job_id, '1_2', 'https://facebook.com/p/2', false );
		$this->jobs->create_if_absent( $this->post_id, $this->channel_id + 1, 'auto' );
		$this->assertStringStartsWith( 'Ya se publicó en redes', $this->request( 'GET', $route )->get_data()['locked_note'] );
	}

	public function test_retry_requeues_as_manual_without_publishing_in_request(): void {
		$job_id = (int) $this->jobs->create_if_absent( $this->post_id, $this->channel_id, 'auto' );
		$this->jobs->mark_failed( $job_id, 'network', 'Se cayó.' );

		$status = $this->request( 'GET', '/posts/' . $this->post_id . '/status' )->get_data();
		$this->assertTrue( $status['jobs'][0]['can_retry'] );

		$response = $this->request( 'POST', '/posts/' . $this->post_id . '/channels/' . $this->channel_id . '/retry' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $this->http_calls, 'No se publica dentro de la petición.' );
		$job = $this->jobs->find( $job_id );
		$this->assertSame( 'pending', $job->status );
		$this->assertSame( 'manual', $job->source );
		$this->assertNotFalse( wp_next_scheduled( Queue::HOOK_RUN, array( $job_id ) ) );
		$this->assertTrue( $response->get_data()['pending'] );
	}

	public function test_retry_is_hidden_and_rejected_while_skip_is_set(): void {
		$job_id = (int) $this->jobs->create_if_absent( $this->post_id, $this->channel_id, 'auto' );
		$this->jobs->mark_skipped( $job_id, 'skip' );
		update_post_meta( $this->post_id, Rules::META_SKIP, true );

		$status = $this->request( 'GET', '/posts/' . $this->post_id . '/status' )->get_data();
		$this->assertTrue( $status['skip'] );
		$this->assertFalse( $status['jobs'][0]['can_retry'], '"No publicar" sigue marcado: no se ofrece reintentar.' );

		$response = $this->request( 'POST', '/posts/' . $this->post_id . '/channels/' . $this->channel_id . '/retry' );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'skipped', $this->jobs->find( $job_id )->status );
		$this->assertFalse( wp_next_scheduled( Queue::HOOK_RUN, array( $job_id ) ) );

		delete_post_meta( $this->post_id, Rules::META_SKIP );
		$this->assertTrue( $this->request( 'GET', '/posts/' . $this->post_id . '/status' )->get_data()['jobs'][0]['can_retry'] );
	}

	public function test_retry_rejects_non_retryable_and_missing_job(): void {
		$job_id = $this->published_job();
		$base   = '/posts/' . $this->post_id . '/channels/';

		$this->assertSame( 409, $this->request( 'POST', $base . $this->channel_id . '/retry' )->get_status() );
		$this->assertSame( 'published', $this->jobs->find( $job_id )->status );
		$this->assertSame( 404, $this->request( 'POST', $base . '999/retry' )->get_status() );

		$unverified = (int) $this->jobs->create_if_absent(
			$this->post_id,
			$this->channels->insert(
				array(
					'type'      => 'facebook_page',
					'alias'     => 'U',
					'remote_id' => '3',
				)
			),
			'auto'
		);
		$this->jobs->mark_unverified( $unverified, 'Verifica.' );
		$this->assertSame( 409, $this->request( 'POST', $base . $this->jobs->find( $unverified )->channel_id . '/retry' )->get_status() );
		$this->assertSame( 0, $this->http_calls );
	}

	public function test_retry_comment_requeues(): void {
		$job_id = $this->published_job( null, true );

		$response = $this->request( 'POST', '/posts/' . $this->post_id . '/channels/' . $this->channel_id . '/retry-comment' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $this->http_calls );
		$job = $this->jobs->find( $job_id );
		$this->assertSame( 'pending', $job->comment_status );
		$this->assertSame( 'manual', $job->source );
		$this->assertNotFalse( wp_next_scheduled( Queue::HOOK_COMMENT, array( $job_id ) ) );
		$this->assertTrue( $response->get_data()['pending'] );
	}

	public function test_retry_comment_conflict_when_comment_not_failed(): void {
		$this->published_job();

		$this->assertSame( 409, $this->request( 'POST', '/posts/' . $this->post_id . '/channels/' . $this->channel_id . '/retry-comment' )->get_status() );
	}

	public function test_update_requeues_only_when_supported(): void {
		$job_id = $this->published_job();
		$route  = '/posts/' . $this->post_id . '/channels/' . $this->channel_id . '/update';

		$response = $this->request( 'POST', $route );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotFalse( wp_next_scheduled( Queue::HOOK_UPDATE, array( $job_id ) ) );
		$this->assertSame( 0, $this->http_calls );

		// Canal sin soporte de correcciones.
		$fake_id     = $this->channels->insert(
			array(
				'type'      => 'fake',
				'alias'     => 'Fake',
				'remote_id' => '9',
			)
		);
		$fake_job    = $this->published_job( $fake_id );
		$unsupported = $this->request( 'POST', '/posts/' . $this->post_id . '/channels/' . $fake_id . '/update' );
		$this->assertSame( 409, $unsupported->get_status() );
		$this->assertSame( 'voceador_update_unsupported', $unsupported->get_data()['code'] );
		$this->assertFalse( wp_next_scheduled( Queue::HOOK_UPDATE, array( $fake_job ) ) );

		// Sin publicar.
		$other   = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$pending = (int) $this->jobs->create_if_absent( $other, $this->channel_id, 'auto' );
		$result  = $this->request( 'POST', '/posts/' . $other . '/channels/' . $this->channel_id . '/update' );
		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'voceador_not_published', $result->get_data()['code'] );
		$this->assertFalse( wp_next_scheduled( Queue::HOOK_UPDATE, array( $pending ) ) );
	}
}
