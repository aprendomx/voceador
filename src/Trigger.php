<?php
/**
 * Disparador: de la publicación del post a la cola.
 *
 * @package Voceador
 */

namespace Voceador;

/**
 * Anota en transition_post_status los posts que pasan a publicado y los encola en
 * wp_after_insert_post, cuando ya están guardados metas y términos. Nunca publica en
 * la misma petición.
 */
final class Trigger implements Registrable {

	/**
	 * Meta: marca de tiempo de la primera publicación en redes.
	 */
	public const META_FIRST_PUBLISHED = '_voceador_first_published';

	/**
	 * Posts que pasaron a publicado en esta petición y aún no se encolaron.
	 *
	 * @var array<int,true>
	 */
	private array $pending = array();

	/**
	 * Constructor.
	 *
	 * @param Rules         $rules    Reglas.
	 * @param JobRepository $jobs     Trabajos.
	 * @param Queue         $queue    Cola.
	 * @param Settings      $settings Ajustes.
	 * @param Logger        $logger   Log.
	 */
	public function __construct(
		private Rules $rules,
		private JobRepository $jobs,
		private Queue $queue,
		private Settings $settings,
		private Logger $logger
	) {}

	/**
	 * Engancha el disparador.
	 */
	public function register_hooks(): void {
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 20, 3 );
		add_action( 'wp_after_insert_post', array( $this, 'on_after_insert' ), 20, 4 );
		add_action( 'shutdown', array( $this, 'flush_pending' ) );
	}

	/**
	 * Reacciona a un cambio de estado: si corresponde, anota el post como pendiente.
	 *
	 * No evalúa reglas: en una petición REST del editor de bloques este hook se
	 * dispara antes de que se guarden metas y términos.
	 *
	 * @param string   $new_status Estado nuevo.
	 * @param string   $old_status Estado anterior.
	 * @param \WP_Post $post       Post.
	 * @return int Siempre 0: el encolado ocurre en on_after_insert() o flush_pending().
	 */
	public function on_transition( string $new_status, string $old_status, \WP_Post $post ): int {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return 0;
		}
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return 0;
		}
		if ( 'future' === $old_status && ! (bool) $this->settings->get( 'execution.publish_scheduled' ) ) {
			return 0;
		}

		$already = get_post_meta( $post->ID, self::META_FIRST_PUBLISHED, true );
		if ( '' !== (string) $already && ! (bool) $this->settings->get( 'execution.publish_republished' ) ) {
			return 0;
		}

		$this->pending[ $post->ID ] = true;

		return 0;
	}

	/**
	 * Encola un post pendiente una vez guardados sus metas y términos.
	 *
	 * @param int           $post_id     Id del post.
	 * @param \WP_Post      $post        Post.
	 * @param bool          $update      Si es una actualización.
	 * @param \WP_Post|null $post_before Post antes del cambio.
	 * @return int Trabajos nuevos encolados.
	 */
	public function on_after_insert( int $post_id, \WP_Post $post, bool $update, ?\WP_Post $post_before ): int {
		if ( ! isset( $this->pending[ $post_id ] ) ) {
			return 0;
		}
		unset( $this->pending[ $post_id ] );

		return $this->enqueue( $post );
	}

	/**
	 * Al terminar la petición, encola los pendientes que no recibieron wp_after_insert_post
	 * (código que cambia el estado sin pasar por wp_insert_post() completo).
	 *
	 * @return int Trabajos nuevos encolados.
	 */
	public function flush_pending(): int {
		$count = 0;
		foreach ( array_keys( $this->pending ) as $post_id ) {
			unset( $this->pending[ $post_id ] );
			$post = get_post( $post_id );
			if ( $post instanceof \WP_Post ) {
				$count += $this->enqueue( $post );
			}
		}

		return $count;
	}

	/**
	 * Crea y programa los trabajos de un post según las reglas.
	 *
	 * @param \WP_Post $post   Post.
	 * @param string   $source auto, manual, cli o test.
	 * @return int Trabajos nuevos encolados.
	 */
	public function enqueue( \WP_Post $post, string $source = 'auto' ): int {
		$channels = $this->rules->channels_for( $post );
		if ( ! $channels ) {
			return 0;
		}

		if ( '' === (string) get_post_meta( $post->ID, self::META_FIRST_PUBLISHED, true ) ) {
			update_post_meta( $post->ID, self::META_FIRST_PUBLISHED, time() );
		}

		$count = 0;
		foreach ( $channels as $channel ) {
			$delay  = (int) $this->settings->get( 'execution.delay', $channel->settings );
			$job_id = $this->jobs->create_if_absent( $post->ID, $channel->id, $source, gmdate( 'Y-m-d H:i:s', time() + $delay ) );
			if ( null === $job_id ) {
				continue;
			}
			$this->queue->schedule_job( $job_id, $delay );
			++$count;
		}

		if ( $count > 0 ) {
			$this->logger->info( 'enqueued', sprintf( '%d trabajo(s) encolado(s)', $count ), array( 'post_id' => $post->ID ) );
		}

		return $count;
	}
}
