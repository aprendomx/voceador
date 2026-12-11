<?php
/**
 * REST del editor: vista previa, estado y acciones sobre un post.
 *
 * @package Voceador
 */

namespace Voceador\Rest;

use Voceador\ChannelRepository;
use Voceador\EditorIntegration;
use Voceador\Installer;
use Voceador\Job;
use Voceador\JobRepository;
use Voceador\PostContext;
use Voceador\Preview;
use Voceador\Publisher;
use Voceador\Queue;
use Voceador\Registrable;
use Voceador\Rules;

/**
 * Rutas `voceador/v1/posts/<id>/…`. Nada publica dentro de la petición: los
 * reintentos y las correcciones solo encolan.
 */
final class PostsController implements Registrable {

	/**
	 * Espacio de nombres REST.
	 */
	public const NAMESPACE = 'voceador/v1';

	/**
	 * Constructor.
	 *
	 * @param Preview           $preview   Vista previa.
	 * @param JobRepository     $jobs      Trabajos.
	 * @param Queue             $queue     Cola.
	 * @param Publisher         $publisher Publicador (solo para saber si el canal admite correcciones).
	 * @param ChannelRepository $channels  Canales.
	 * @param EditorIntegration $editor    Integración con el editor.
	 */
	public function __construct(
		private Preview $preview,
		private JobRepository $jobs,
		private Queue $queue,
		private Publisher $publisher,
		private ChannelRepository $channels,
		private EditorIntegration $editor
	) {}

	/**
	 * Registra los hooks.
	 */
	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registra las rutas.
	 */
	public function register_routes(): void {
		$post_args = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);
		$channel   = $post_args + array(
			'cid' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/preview',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => $post_args + array(
					'title'     => array( 'type' => 'string' ),
					'excerpt'   => array( 'type' => 'string' ),
					'content'   => array( 'type' => 'string' ),
					'message'   => array( 'type' => 'string' ),
					'post_type' => array( 'type' => 'string' ),
					'permalink' => array( 'type' => 'string' ),
					'date'      => array( 'type' => 'string' ),
					'skip'      => array( 'type' => 'boolean' ),
					'channels'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
					'terms'     => array( 'type' => 'object' ),
					'form'      => array( 'type' => 'object' ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/posts/(?P<id>\d+)/status',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => $post_args,
			)
		);

		foreach ( array( 'retry', 'retry-comment', 'update' ) as $action ) {
			register_rest_route(
				self::NAMESPACE,
				'/posts/(?P<id>\d+)/channels/(?P<cid>\d+)/' . $action,
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'action_' . str_replace( '-', '_', $action ) ),
					'permission_callback' => array( $this, 'can_edit_post' ),
					'args'                => $channel,
				)
			);
		}
	}

	/**
	 * Permiso: el post existe y el usuario puede editarlo.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return bool|\WP_Error
	 */
	public function can_edit_post( \WP_REST_Request $request ): bool|\WP_Error {
		$id = (int) $request['id'];

		if ( $id <= 0 || null === get_post( $id ) ) {
			return new \WP_Error( 'voceador_post_missing', __( 'No existe ese contenido.', 'voceador' ), array( 'status' => 404 ) );
		}

		return current_user_can( 'edit_post', $id );
	}

	/**
	 * `POST …/preview`.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = get_post( (int) $request['id'] );
		$form = $request->get_param( 'form' );
		$form = is_array( $form ) ? $form : array();

		if ( array() !== $form && ! current_user_can( Installer::CAPABILITY ) ) {
			return new \WP_Error( 'voceador_forbidden', __( 'No tienes permiso para previsualizar ajustes sin guardar.', 'voceador' ), array( 'status' => 403 ) );
		}

		$data = array();
		foreach ( array( 'title', 'excerpt', 'content', 'message', 'post_type', 'permalink', 'date', 'skip', 'channels', 'terms' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$data[ $key ] = $request->get_param( $key );
			}
		}
		if ( isset( $data['skip'] ) ) {
			// PostContext convierte con (bool): "false" sería true.
			$data['skip'] = rest_sanitize_boolean( $data['skip'] );
		}

		return rest_ensure_response(
			array(
				'channels' => $this->preview->for_post( $post, PostContext::from_array( $data ), $form ),
			)
		);
	}

	/**
	 * `GET …/status`.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response
	 */
	public function status( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( $this->status_for( (int) $request['id'] ) );
	}

	/**
	 * `POST …/channels/<cid>/retry`: reintenta la publicación (encolada, como `manual`).
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action_retry( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$job = $this->job_for( $request );
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		if ( self::is_skipped( $job->post_id ) ) {
			return new \WP_Error( 'voceador_skip_set', __( 'La nota tiene marcado "No publicar en redes": desmárcalo y guarda antes de reintentar.', 'voceador' ), array( 'status' => 409 ) );
		}
		if ( ! self::can_retry( $job ) ) {
			return new \WP_Error( 'voceador_not_retryable', __( 'Esta publicación no se puede reintentar.', 'voceador' ), array( 'status' => 409 ) );
		}

		// Los trabajos "manual" no pasan por la salvaguarda de la cola (solo revalida "auto").
		$this->jobs->set_source( $job->id, 'manual' );
		$this->jobs->release( $job->id, current_time( 'mysql', true ) );
		$this->queue->schedule_job( $job->id, 0 );

		return rest_ensure_response( $this->status_for( $job->post_id ) );
	}

	/**
	 * `POST …/channels/<cid>/retry-comment`.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action_retry_comment( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$job = $this->job_for( $request );
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		if ( ! self::can_retry_comment( $job ) ) {
			return new \WP_Error( 'voceador_comment_not_retryable', __( 'El comentario de esta publicación no se puede reintentar.', 'voceador' ), array( 'status' => 409 ) );
		}

		$this->jobs->set_source( $job->id, 'manual' );
		if ( $this->jobs->retry_comment( $job->id ) ) {
			$this->queue->schedule_comment( $job->id, 0 );
		}

		return rest_ensure_response( $this->status_for( $job->post_id ) );
	}

	/**
	 * `POST …/channels/<cid>/update`: corrige en la red lo ya publicado.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function action_update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$job = $this->job_for( $request );
		if ( is_wp_error( $job ) ) {
			return $job;
		}

		if ( 'published' !== $job->status ) {
			return new \WP_Error( 'voceador_not_published', __( 'Aún no se ha publicado en este canal.', 'voceador' ), array( 'status' => 409 ) );
		}
		if ( ! $this->can_update( $job ) ) {
			return new \WP_Error( 'voceador_update_unsupported', __( 'Este canal no permite corregir lo ya publicado.', 'voceador' ), array( 'status' => 409 ) );
		}

		$this->queue->schedule_update( $job->id, 0 );

		return rest_ensure_response( $this->status_for( $job->post_id ) );
	}

	/**
	 * Trabajo del post y canal de la ruta, o 404.
	 *
	 * @param \WP_REST_Request $request Petición.
	 * @return Job|\WP_Error
	 */
	private function job_for( \WP_REST_Request $request ): Job|\WP_Error {
		$job = $this->jobs->find_for_post_and_channel( (int) $request['id'], (int) $request['cid'] );

		return $job ?? new \WP_Error( 'voceador_job_missing', __( 'No hay publicación para ese canal.', 'voceador' ), array( 'status' => 404 ) );
	}

	/**
	 * Estado de los trabajos de un post.
	 *
	 * @param int $post_id Post.
	 * @return array{locked:bool, locked_note:string, jobs:list<array<string,mixed>>, pending:bool, published:bool, skip:bool}
	 */
	private function status_for( int $post_id ): array {
		$rows    = array();
		$pending = false;
		$skip    = self::is_skipped( $post_id );

		foreach ( $this->jobs->find_for_post( $post_id ) as $job ) {
			$channel = $this->channels->find( $job->channel_id );

			$pending = $pending
				|| in_array( $job->status, array( 'pending', 'running', 'rate_limited' ), true )
				|| in_array( $job->comment_status, array( 'pending', 'running' ), true );

			$rows[] = array(
				'channel_id'        => $job->channel_id,
				'alias'             => null !== $channel ? $channel->alias : '',
				'status'            => $job->status,
				'comment_status'    => $job->comment_status,
				'remote_url'        => $job->remote_url,
				'error_message'     => $job->error_message,
				'published_at'      => $job->published_at,
				'remote_edited_at'  => $job->remote_edited_at,
				// Con "No publicar" guardado, un reintento publicaría como manual: no se ofrece.
				'can_retry'         => ! $skip && self::can_retry( $job ),
				'can_retry_comment' => self::can_retry_comment( $job ),
				'can_update'        => $this->can_update( $job ),
			);
		}//end foreach

		return array(
			'locked'      => $this->editor->is_locked( $post_id ),
			'locked_note' => $this->editor->locked_note( $post_id ),
			'jobs'        => $rows,
			'pending'     => $pending,
			'published'   => 'publish' === get_post_status( $post_id ),
			'skip'        => $skip,
		);
	}

	/**
	 * Indica si el post tiene guardado "No publicar en redes".
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	private static function is_skipped( int $post_id ): bool {
		return (bool) get_post_meta( $post_id, Rules::META_SKIP, true );
	}

	/**
	 * Un trabajo en failed/skipped/rate_limited se reintenta, salvo si quedó "unverified":
	 * ese caso exige verificar antes en la red (CLI con --force).
	 *
	 * @param Job $job Trabajo.
	 * @return bool
	 */
	private static function can_retry( Job $job ): bool {
		return $job->is_retryable() && 'unverified' !== $job->error_code;
	}

	/**
	 * Comentario fallido de un trabajo publicado.
	 *
	 * @param Job $job Trabajo.
	 * @return bool
	 */
	private static function can_retry_comment( Job $job ): bool {
		return 'published' === $job->status && 'failed' === $job->comment_status;
	}

	/**
	 * Trabajo publicado en un canal que admite correcciones.
	 *
	 * @param Job $job Trabajo.
	 * @return bool
	 */
	private function can_update( Job $job ): bool {
		if ( 'published' !== $job->status ) {
			return false;
		}

		$channel = $this->channels->find( $job->channel_id );

		return null !== $channel && $this->publisher->supports_update( $channel );
	}
}
