<?php
/**
 * @package Voceador
 */

use Voceador\ChannelRepository;
use Voceador\Channels\ChannelRegistry;
use Voceador\Channels\FacebookPageAdapter;
use Voceador\Channels\UsageLimits;
use Voceador\Crypto;
use Voceador\GraphClient;
use Voceador\JobRepository;
use Voceador\Logger;
use Voceador\Publisher;
use Voceador\Queue;
use Voceador\Rules;
use Voceador\Schema;
use Voceador\Settings;
use Voceador\Templates;
use Voceador\Tests\Fixtures\FakeAdapter;
use Voceador\Tests\Fixtures\GraphResponses;

class PublisherTest extends WP_UnitTestCase {

	private Publisher $publisher;
	private JobRepository $jobs;
	private ChannelRepository $channels;
	private Settings $settings;
	private array $requests  = array();
	private array $responses = array();
	private int $channel_id;
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		delete_option( VOCEADOR_PREFIX . Settings::OPTION );
		delete_option( VOCEADOR_PREFIX . 'notices' );
		_set_cron_array( array() );

		$schema         = new Schema( $wpdb );
		$logger         = new Logger( $wpdb, $schema, 'debug' );
		$this->settings = new Settings();
		$this->jobs     = new JobRepository( $wpdb, $schema );
		$this->channels = new ChannelRepository( $wpdb, $schema, new Crypto( str_repeat( 'k', SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) );
		$graph          = new GraphClient( $this->settings, $logger );
		$registry       = new ChannelRegistry( array( 'facebook_page' => fn() => new FacebookPageAdapter( $graph, $this->settings ) ) );
		$queue          = new Queue( $this->jobs, $logger );

		$this->publisher = new Publisher( $this->jobs, $this->channels, $registry, new Templates( $this->settings ), $this->settings, $logger, $queue, new Rules( $this->channels, $this->settings ) );

		$this->channel_id = $this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'P',
				'remote_id'   => '1001',
				'credentials' => array( 'access_token' => 'EAAt' ),
			)
		);
		$this->post_id    = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Nota',
				'post_excerpt' => 'Extracto',
			)
		);
		$attach           = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg', $this->post_id );
		set_post_thumbnail( $this->post_id, $attach );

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

	private function job(): int {
		return $this->jobs->create_if_absent( $this->post_id, $this->channel_id );
	}

	public function test_run_publishes_photo_and_schedules_comment(): void {
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$published         = array();
		$published_jobs    = array();
		add_action(
			'voceador_published',
			static function ( $job, $channel, $result ) use ( &$published, &$published_jobs ) {
				$published[]      = $result->id;
				$published_jobs[] = $job;
			},
			10,
			3
		);

		$id = $this->job();
		$this->assertSame( 'published', $this->publisher->run( $id ) );

		$job = $this->jobs->find( $id );
		$this->assertSame( '1001_7', $job->remote_id );
		$this->assertSame( 'pending', $job->comment_status );
		$this->assertSame( 1, $job->attempts );
		$this->assertSame( array( '1001_7' ), $published );
		$this->assertSame( '1001_7', $published_jobs[0]->remote_id, 'El listener ve el trabajo ya con remote_id guardado.' );
		$this->assertStringEndsWith( '/1001/photos', $this->requests[0]['url'] );
		$this->assertStringContainsString( "Nota\n\nExtracto", $this->requests[0]['args']['body'], 'Caption por defecto.' );
		$this->assertEqualsWithDelta( time() + 60, wp_next_scheduled( Queue::HOOK_COMMENT, array( $id ) ), 5 );
		$this->assertFalse( get_transient( VOCEADOR_PREFIX . 'lock_job_' . $id ), 'El lock se libera.' );
	}

	public function test_run_is_idempotent_and_respects_lock(): void {
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$id                = $this->job();
		$this->publisher->run( $id );
		$this->requests = array();

		$this->assertSame( 'published', $this->publisher->run( $id ) );
		$this->assertCount( 0, $this->requests, 'No republica.' );

		$other = $this->jobs->create_if_absent( $this->post_id + 1000, $this->channel_id );
		set_transient( VOCEADOR_PREFIX . 'lock_job_' . $other, 1, 60 );
		$this->assertSame( 'locked', $this->publisher->run( $other ) );
	}

	public function test_run_comment_lifecycle(): void {
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$id                = $this->job();
		$this->publisher->run( $id );

		$this->responses[] = GraphResponses::ok( array( 'id' => '1001_7_1' ) );
		$this->assertSame( 'done', $this->publisher->run_comment( $id ) );
		$job = $this->jobs->find( $id );
		$this->assertSame( 'done', $job->comment_status );
		$this->assertSame( '1001_7_1', $job->remote_comment_id );
		$this->assertSame( array( 'message' => get_permalink( $this->post_id ) ), end( $this->requests )['args']['body'] );

		$this->assertSame( 'skipped', $this->publisher->run_comment( $id ), 'Ya comentado.' );
	}

	private function publish_with_comment(): int {
		$this->responses[] = GraphResponses::ok( array( 'post_id' => '1001_7' ) );
		$id                = $this->job();
		$this->publisher->run( $id );
		$this->responses[] = GraphResponses::ok( array( 'id' => '1001_7_1' ) );
		$this->publisher->run_comment( $id );
		$this->requests = array();

		return $id;
	}

	public function test_run_update_edits_post_and_comment_and_marks_job(): void {
		$id = $this->publish_with_comment();
		wp_update_post(
			array(
				'ID'         => $this->post_id,
				'post_title' => 'Título corregido',
			)
		);

		$this->responses[] = GraphResponses::ok( array( 'success' => true ) );
		$this->responses[] = GraphResponses::ok( array( 'success' => true ) );
		$this->assertSame( 'updated', $this->publisher->run_update( $id ) );

		$this->assertCount( 2, $this->requests );
		$this->assertStringEndsWith( '/1001_7', $this->requests[0]['url'] );
		$this->assertStringContainsString( 'corregido', $this->requests[0]['args']['body']['message'] );
		$this->assertStringEndsWith( '/1001_7_1', $this->requests[1]['url'] );
		$this->assertSame( get_permalink( $this->post_id ), $this->requests[1]['args']['body']['message'] );

		$job = $this->jobs->find( $id );
		$this->assertNotNull( $job->remote_edited_at );
		$this->assertSame( 'published', $job->status );
	}

	public function test_run_update_unsupported_for_non_editable_adapter(): void {
		global $wpdb;
		$schema   = new Schema( $wpdb );
		$logger   = new Logger( $wpdb, $schema, 'debug' );
		$registry = new ChannelRegistry( array( 'fake' => static fn() => new FakeAdapter() ) );
		$fake_pub = new Publisher( $this->jobs, $this->channels, $registry, new Templates( $this->settings ), $this->settings, $logger, new Queue( $this->jobs, $logger ), new Rules( $this->channels, $this->settings ) );
		$fake_id  = $this->channels->insert(
			array(
				'type'        => 'fake',
				'alias'       => 'F',
				'remote_id'   => '55',
				'credentials' => array(),
			)
		);
		$job_id   = $this->jobs->create_if_absent( $this->post_id, $fake_id );
		$this->jobs->mark_published( $job_id, 'r1', 'https://x', false );

		$this->assertFalse( $fake_pub->supports_update( $this->channels->find( $fake_id ) ) );
		$this->assertSame( 'unsupported', $fake_pub->run_update( $job_id ) );
		$this->assertTrue( $this->publisher->supports_update( $this->channels->find( $this->channel_id ) ) );
		$this->assertSame( 'not_published', $this->publisher->run_update( $this->job() ), 'Un trabajo sin publicar no se edita.' );
	}

	public function test_run_update_failure_keeps_published_status(): void {
		$id = $this->publish_with_comment();

		$this->responses[] = GraphResponses::error( 400, 100, 'Invalid' );
		$this->assertSame( 'failed', $this->publisher->run_update( $id ) );

		$job = $this->jobs->find( $id );
		$this->assertSame( 'published', $job->status );
		$this->assertNull( $job->remote_edited_at );
		$this->assertNull( $job->error_code );

		$this->responses[] = GraphResponses::error( 403, 200, 'Permissions error' );
		$this->assertSame( 'failed', $this->publisher->run_update( $id ) );
		$this->assertSame( 'published', $this->jobs->find( $id )->status );
		$this->assertSame( 'paused', $this->channels->find( $this->channel_id )->status );
	}

	public function test_run_comment_transient_error_reschedules_and_spam_does_not(): void {
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$id                = $this->job();
		$this->publisher->run( $id );
		_set_cron_array( array() );

		$this->responses[] = GraphResponses::error( 500, 2, 'Service temporarily unavailable' );
		$this->assertSame( 'pending', $this->publisher->run_comment( $id ) );
		$this->assertSame( 'failed', $this->jobs->find( $id )->comment_status, 'Queda failed hasta el reintento.' );
		$this->assertSame( 1, $this->jobs->find( $id )->comment_attempts );
		$this->assertEqualsWithDelta( time() + 120, wp_next_scheduled( Queue::HOOK_COMMENT, array( $id ) ), 5, 'Backoff base 120 × 2^0.' );

		_set_cron_array( array() );
		$this->responses[] = GraphResponses::error( 400, 368, 'Blocked as spam' );
		$this->assertSame( 'failed', $this->publisher->run_comment( $id ) );
		$this->assertFalse( wp_next_scheduled( Queue::HOOK_COMMENT, array( $id ) ) );
		$this->assertSame( 'published', $this->jobs->find( $id )->status, 'El fallo del comentario no toca el estado principal.' );
	}

	public function test_run_comment_is_locked_and_claimed(): void {
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$id                = $this->job();
		$this->publisher->run( $id );
		$this->requests = array();

		set_transient( VOCEADOR_PREFIX . 'lock_comment_' . $id, time(), 60 );
		$this->assertSame( 'locked', $this->publisher->run_comment( $id ) );
		$this->assertCount( 0, $this->requests, 'No llama a Graph con el lock tomado.' );

		delete_transient( VOCEADOR_PREFIX . 'lock_comment_' . $id );
		$this->assertTrue( $this->jobs->claim_comment( $id ) );
		$this->assertSame( 'locked', $this->publisher->run_comment( $id ), 'El comentario ya está en running.' );
		$this->assertCount( 0, $this->requests, 'No llama a Graph con el comentario ya reclamado.' );
	}

	public function test_transient_error_releases_with_backoff_until_retries_exhausted(): void {
		$this->settings->update(
			array(
				'execution' => array(
					'retries'      => 2,
					'backoff_base' => 10,
				),
			)
		);
		$id = $this->job();

		$this->responses[] = GraphResponses::transport();
		$this->assertSame( 'pending', $this->publisher->run( $id ) );
		$job = $this->jobs->find( $id );
		$this->assertSame( 'pending', $job->status );
		$this->assertSame( 1, $job->attempts );
		$this->assertSame( 'transient', $job->error_code );
		$this->assertEqualsWithDelta( time() + 10, wp_next_scheduled( Queue::HOOK_RUN, array( $id ) ), 5 );

		$this->responses[] = GraphResponses::error( 500, 1, 'Unknown' );
		$this->assertSame( 'failed', $this->publisher->run( $id ), 'Segundo intento agota retries=2.' );
		$this->assertSame( 2, $this->jobs->find( $id )->attempts );
	}

	public function test_auth_error_pauses_channel_and_records_notice(): void {
		$failed = array();
		add_action(
			'voceador_failed',
			static function ( $job, $channel, $error ) use ( &$failed ) {
				$failed[] = $error->get_error_code();
			},
			10,
			3
		);
		$token             = 'EAA' . str_repeat( 'Ab1', 12 );
		$this->responses[] = GraphResponses::error( 400, 190, 'Error validating access token ' . $token );

		$this->assertSame( 'failed', $this->publisher->run( $this->job() ) );

		$channel = $this->channels->find( $this->channel_id );
		$this->assertSame( 'paused', $channel->status );
		$this->assertStringContainsString( 'access token', $channel->health['message'] );
		$this->assertStringNotContainsString( $token, $channel->health['message'] );
		$this->assertSame( array( 'auth' ), $failed );
		$notices = get_option( VOCEADOR_PREFIX . 'notices' );
		$this->assertArrayHasKey( 'channel_paused_' . $this->channel_id, $notices );
		$this->assertStringNotContainsString( $token, $notices[ 'channel_paused_' . $this->channel_id ]['message'] );
	}

	public function test_paused_channel_fails_without_calling_graph(): void {
		$failed = array();
		add_action(
			'voceador_failed',
			static function ( $job, $channel, $error ) use ( &$failed ) {
				$failed[] = $error->get_error_code();
			},
			10,
			3
		);

		$this->channels->set_status( $this->channel_id, 'paused' );
		$id = $this->job();
		$this->assertSame( 'failed', $this->publisher->run( $id ) );
		$this->assertSame( 'channel_unavailable', $this->jobs->find( $id )->error_code );
		$this->assertCount( 0, $this->requests );
		$this->assertSame( array( 'channel_unavailable' ), $failed );

		global $wpdb;
		$logger = new Logger( $wpdb, new Schema( $wpdb ), 'debug' );
		$rows   = $logger->recent( array( 'job_id' => $id ) );
		$this->assertCount( 1, array_filter( $rows, static fn( array $row ) => 'publish_failed' === $row['event'] ) );
	}

	public function test_rate_limited_error_reschedules_with_retry_after(): void {
		$response            = GraphResponses::error( 400, 613, 'Calls to this api have exceeded the rate limit' );
		$response['headers'] = array( 'retry-after' => '90' );
		$this->responses[]   = $response;
		$id                  = $this->job();

		$this->assertSame( 'rate_limited', $this->publisher->run( $id ) );
		$this->assertEqualsWithDelta( time() + 90, wp_next_scheduled( Queue::HOOK_RUN, array( $id ) ), 5 );
	}

	public function test_no_image_skip_and_feed(): void {
		$plain = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Sin foto',
			)
		);
		$id    = $this->jobs->create_if_absent( $plain, $this->channel_id );

		$this->assertSame( 'skipped', $this->publisher->run( $id ) );
		$this->assertCount( 0, $this->requests );

		$this->settings->update( array( 'image' => array( 'no_image' => 'feed' ) ) );
		$this->responses[] = GraphResponses::ok( array( 'id' => '1001_9' ) );
		$this->jobs->release( $id, current_time( 'mysql', true ) );
		$this->assertSame( 'published', $this->publisher->run( $id ) );
		$this->assertStringEndsWith( '/1001/feed', $this->requests[0]['url'] );
		$this->assertSame( '1001_9', $this->jobs->find( $id )->remote_id );
	}

	public function test_unpublished_post_is_skipped_and_missing_job_reported(): void {
		wp_update_post(
			array(
				'ID'          => $this->post_id,
				'post_status' => 'draft',
			)
		);
		$id = $this->job();
		$this->assertSame( 'skipped', $this->publisher->run( $id ) );
		$this->assertSame( 'missing', $this->publisher->run( 999999 ) );
	}

	public function test_publish_now_creates_and_runs_jobs(): void {
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);

		$result = $this->publisher->publish_now( $this->post_id );

		$this->assertSame( array( $this->channel_id => 'published' ), $result );
		$this->assertSame( 'manual', $this->jobs->find_for_post_and_channel( $this->post_id, $this->channel_id )->source );
		$this->assertSame( array( $this->channel_id => 'published' ), $this->publisher->publish_now( $this->post_id ), 'Segunda vez no republica.' );
		$this->assertCount( 1, $this->requests );
	}

	public function test_backoff(): void {
		$this->assertSame( 120, $this->publisher->backoff( 1 ) );
		$this->assertSame( 240, $this->publisher->backoff( 2 ) );
		$this->assertSame( 480, $this->publisher->backoff( 3 ) );
		$this->assertSame( Publisher::MAX_BACKOFF, $this->publisher->backoff( 20 ) );
	}

	public function test_unverified_job_is_not_rerun_without_force(): void {
		$id = $this->job();
		$this->jobs->claim( $id );
		$this->jobs->mark_unverified( $id, 'x' );

		$this->assertSame( 'unverified', $this->publisher->run( $id ) );
		$this->assertCount( 0, $this->requests, 'No debe llamar a Graph sin confirmación.' );
		$job = $this->jobs->find( $id );
		$this->assertSame( 'failed', $job->status );
		$this->assertSame( 'unverified', $job->error_code );

		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$this->assertSame( 'published', $this->publisher->run( $id, true ) );
	}

	public function test_skipped_job_can_be_rerun_after_adding_image(): void {
		$plain = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Sin foto',
			)
		);
		$id    = $this->jobs->create_if_absent( $plain, $this->channel_id );

		$this->assertSame( 'skipped', $this->publisher->run( $id ) );
		$this->assertSame( 'skipped', $this->jobs->find( $id )->status );

		$attach = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.jpg', $plain );
		set_post_thumbnail( $plain, $attach );

		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$this->assertSame( 'published', $this->publisher->run( $id ), 'skipped es reclamable tras añadir la imagen.' );
		$this->assertSame( 'published', $this->jobs->find( $id )->status );
	}

	public function test_run_exception_marks_job_failed_not_running(): void {
		global $wpdb;
		$schema    = new Schema( $wpdb );
		$logger    = new Logger( $wpdb, $schema, 'debug' );
		$registry  = new ChannelRegistry(
			array(
				'boom' => static function () {
					throw new \RuntimeException( 'kaboom' );
				},
			)
		);
		$queue     = new Queue( $this->jobs, $logger );
		$publisher = new Publisher( $this->jobs, $this->channels, $registry, new Templates( $this->settings ), $this->settings, $logger, $queue, new Rules( $this->channels, $this->settings ) );

		$channel_id = $this->channels->insert(
			array(
				'type'        => 'boom',
				'alias'       => 'Boom',
				'remote_id'   => '9009',
				'credentials' => array(),
			)
		);
		$id         = $this->jobs->create_if_absent( $this->post_id, $channel_id );

		$this->assertSame( 'failed', $publisher->run( $id ) );

		$job = $this->jobs->find( $id );
		$this->assertSame( 'failed', $job->status, 'La excepción no debe dejar el trabajo en running.' );
		$this->assertSame( 'fatal', $job->error_code );
		$this->assertFalse( get_transient( VOCEADOR_PREFIX . 'lock_job_' . $id ), 'El lock se libera aunque la ejecución lance.' );
	}

	public function test_execute_comment_exhausted_attempts_sets_failed_without_incrementing(): void {
		$this->settings->update( array( 'execution' => array( 'retries' => 1 ) ) );
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$id                = $this->job();
		$this->publisher->run( $id );

		// Deja comment_attempts en el tope (retries = 1) sin llegar a publicarlo.
		$this->jobs->mark_comment_failed( $id, 'x' );
		$this->assertSame( 1, $this->jobs->find( $id )->comment_attempts );

		$this->assertSame( 'failed', $this->publisher->run_comment( $id ) );
		$job = $this->jobs->find( $id );
		$this->assertSame( 'failed', $job->comment_status );
		$this->assertSame( 1, $job->comment_attempts, 'El guard de intentos agotados no incrementa comment_attempts.' );
	}

	public function test_usage_limits_without_capacity_rate_limits_without_extra_attempt(): void {
		global $wpdb;
		$schema    = new Schema( $wpdb );
		$logger    = new Logger( $wpdb, $schema, 'debug' );
		$adapter   = new class() extends \Voceador\Tests\Fixtures\FakeAdapter {
			public function usage_limits( \Voceador\Channels\Channel $c ): ?UsageLimits { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Firma de la interfaz.
				return new UsageLimits( 25, 25, time() + 600 );
			}
		};
		$registry  = new ChannelRegistry( array( 'capped' => static fn() => $adapter ) );
		$queue     = new Queue( $this->jobs, $logger );
		$publisher = new Publisher( $this->jobs, $this->channels, $registry, new Templates( $this->settings ), $this->settings, $logger, $queue, new Rules( $this->channels, $this->settings ) );

		$channel_id = $this->channels->insert(
			array(
				'type'        => 'capped',
				'alias'       => 'Capped',
				'remote_id'   => '3003',
				'credentials' => array(),
			)
		);
		$id         = $this->jobs->create_if_absent( $this->post_id, $channel_id );

		$this->assertSame( 'rate_limited', $publisher->run( $id ) );
		$job = $this->jobs->find( $id );
		$this->assertSame( 'rate_limited', $job->status );
		$this->assertSame( 1, $job->attempts );
		$this->assertEqualsWithDelta( time() + 600, wp_next_scheduled( Queue::HOOK_RUN, array( $id ) ), 5 );

		$this->assertSame( 'rate_limited', $publisher->run( $id ), 'Sigue sin cupo en la siguiente ejecución.' );
		$this->assertSame( 1, $this->jobs->find( $id )->attempts, 'Reanudar desde rate_limited no consume otro intento.' );
	}

	/**
	 * Casos de handle_error() disparados a través de run(): 'graph' simula la respuesta
	 * de la Graph API; 'media' sustituye la imagen destacada por un formato no soportado
	 * antes de correr, que es el único de los cuatro que no pasa por una respuesta HTTP.
	 *
	 * @return array
	 */
	public function handle_error_via_run_cases(): array {
		return array(
			'permission_403_200' => array( 'graph', 403, 200, 'Permissions error', 'permission', true ),
			'media_webp'         => array( 'media', 0, 0, '', 'media', false ),
			'fatal_400_100'      => array( 'graph', 400, 100, 'Unsupported get request', 'fatal', false ),
			'spam_368_publish'   => array( 'graph', 400, 368, 'Blocked as spam', 'spam', false ),
		);
	}

	/**
	 * @dataProvider handle_error_via_run_cases
	 */
	public function test_handle_error_classes_via_run( string $kind, int $http, int $code, string $message, string $expected_error_code, bool $expect_channel_paused ): void {
		$id = $this->job();

		if ( 'media' === $kind ) {
			$attach = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/test-image.webp', $this->post_id );
			set_post_thumbnail( $this->post_id, $attach );
		} else {
			$this->responses[] = GraphResponses::error( $http, $code, $message );
		}

		$this->assertSame( 'failed', $this->publisher->run( $id ) );

		$job = $this->jobs->find( $id );
		$this->assertSame( 'failed', $job->status );
		$this->assertSame( $expected_error_code, $job->error_code );

		$channel = $this->channels->find( $this->channel_id );
		$this->assertSame( $expect_channel_paused ? 'paused' : 'active', $channel->status );
	}

	public function test_auto_job_is_skipped_if_post_marked_skip_after_enqueue(): void {
		$id = $this->jobs->create_if_absent( $this->post_id, $this->channel_id, 'auto' );
		update_post_meta( $this->post_id, Rules::META_SKIP, '1' );

		$this->assertSame( 'skipped', $this->publisher->run( $id ) );

		$job = $this->jobs->find( $id );
		$this->assertSame( 'skipped', $job->status );
		$this->assertSame( 'Ya no corresponde publicar en este canal (No publicar o cambio de reglas).', $job->error_message );
		$this->assertCount( 0, $this->requests, 'Sin petición a Graph.' );
	}

	public function test_manual_job_is_not_revalidated(): void {
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$id                = $this->jobs->create_if_absent( $this->post_id, $this->channel_id, 'manual' );
		update_post_meta( $this->post_id, Rules::META_SKIP, '1' );

		$this->assertSame( 'published', $this->publisher->run( $id ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_comment_skipped_when_scopes_known_and_engagement_missing(): void {
		$this->channels->delete( $this->channel_id );
		$this->channel_id  = $this->channels->insert(
			array(
				'type'        => 'facebook_page',
				'alias'       => 'S',
				'remote_id'   => '1001',
				'credentials' => array( 'access_token' => 'EAAt' ),
				'scopes'      => array( 'pages_manage_posts' ),
			)
		);
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$id                = $this->job();

		$this->assertSame( 'published', $this->publisher->run( $id ) );

		$job = $this->jobs->find( $id );
		$this->assertSame( 'none', $job->comment_status );
		$this->assertFalse( wp_next_scheduled( Queue::HOOK_COMMENT, array( $id ) ), 'No se programa el comentario.' );

		global $wpdb;
		$logger  = new Logger( $wpdb, new Schema( $wpdb ), 'debug' );
		$skipped = array_values( array_filter( $logger->recent( array( 'job_id' => $id ) ), static fn( array $row ) => 'comment_skipped' === $row['event'] ) );
		$this->assertCount( 1, $skipped );
		$this->assertSame( 'missing_permission', $skipped[0]['context']['reason'] );
		$this->assertSame( $this->channel_id, (int) $skipped[0]['channel_id'] );
	}

	public function test_comment_kept_when_scopes_empty(): void {
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$id                = $this->job();

		$this->assertSame( array(), $this->channels->find( $this->channel_id )->scopes );
		$this->assertSame( 'published', $this->publisher->run( $id ) );
		$this->assertSame( 'pending', $this->jobs->find( $id )->comment_status );
		$this->assertNotFalse( wp_next_scheduled( Queue::HOOK_COMMENT, array( $id ) ) );
	}

	public function test_publish_now_runs_existing_auto_job_without_revalidating(): void {
		$this->responses[] = GraphResponses::ok(
			array(
				'id'      => '7',
				'post_id' => '1001_7',
			)
		);
		$id                = $this->jobs->create_if_absent( $this->post_id, $this->channel_id, 'auto' );
		update_post_meta( $this->post_id, Rules::META_SKIP, '1' );

		$this->assertSame( array( $this->channel_id => 'published' ), $this->publisher->publish_now( $this->post_id, $this->channel_id, 'cli' ) );
		$this->assertSame( 'published', $this->jobs->find( $id )->status );
	}

	public function test_run_without_revalidation_publishes_auto_job(): void {
		$id = $this->jobs->create_if_absent( $this->post_id, $this->channel_id, 'auto' );
		update_post_meta( $this->post_id, Rules::META_SKIP, '1' );

		$this->assertSame( 'published', $this->publisher->run( $id, false, false ), 'Sin revalidar, publica.' );
		$this->assertCount( 1, $this->requests );
	}
}
