<?php
/**
 * Reglas de enrutamiento.
 *
 * @package Voceador
 */

namespace Voceador;

use Voceador\Channels\Channel;

/**
 * Decide a qué canales va cada post.
 */
final class Rules {

	/**
	 * Meta: no publicar en redes.
	 */
	public const META_SKIP = '_voceador_skip';

	/**
	 * Meta: canales elegidos a mano en el editor (array de ids).
	 */
	public const META_CHANNELS = '_voceador_channels';

	/**
	 * Constructor.
	 *
	 * @param ChannelRepository $channels         Canales.
	 * @param Settings          $settings         Ajustes.
	 * @param array             $channel_settings Ajustes sin guardar por id de canal, que
	 *                                            sustituyen a los guardados (vista previa).
	 */
	public function __construct(
		private ChannelRepository $channels,
		private Settings $settings,
		private array $channel_settings = array()
	) {}

	/**
	 * Canales que deben recibir el post.
	 *
	 * Precedencia: skip, filtro `voceador_should_publish`, selección manual,
	 * reglas y filtro `voceador_target_channels`. Los valores del contexto, si no
	 * son null, sustituyen a lo guardado.
	 *
	 * @param \WP_Post         $post Post.
	 * @param PostContext|null $ctx  Valores sin guardar.
	 * @return Channel[]
	 */
	public function channels_for( \WP_Post $post, ?PostContext $ctx = null ): array {
		$skip = $ctx?->skip ?? (bool) get_post_meta( $post->ID, self::META_SKIP, true );
		if ( $skip ) {
			return array();
		}

		/**
		 * Permite vetar la publicación de un post en redes.
		 *
		 * @param bool     $should Si debe publicarse.
		 * @param \WP_Post $post   Post.
		 */
		if ( ! apply_filters( 'voceador_should_publish', true, $post ) ) {
			return array();
		}

		$manual = $ctx?->channels;
		if ( null === $manual ) {
			$saved  = get_post_meta( $post->ID, self::META_CHANNELS, true );
			$manual = is_array( $saved ) ? array_map( 'intval', $saved ) : array();
		}

		if ( $manual ) {
			$targets = array_values( array_filter( $this->active(), static fn( Channel $c ) => in_array( $c->id, $manual, true ) ) );
		} else {
			$targets = $this->automatic_for( $post, $ctx );
		}

		/**
		 * Permite ajustar la lista de canales destino de un post.
		 *
		 * @param Channel[] $targets Canales.
		 * @param \WP_Post  $post    Post.
		 */
		$targets = apply_filters( 'voceador_target_channels', $targets, $post );

		return array_values( array_filter( (array) $targets, static fn( $c ) => $c instanceof Channel ) );
	}

	/**
	 * Canales activos cuyas reglas aceptan el post (sin mirar skip ni selección manual).
	 *
	 * @param \WP_Post         $post Post.
	 * @param PostContext|null $ctx  Valores sin guardar.
	 * @return Channel[]
	 */
	public function automatic_for( \WP_Post $post, ?PostContext $ctx = null ): array {
		return array_values(
			array_filter(
				$this->active(),
				fn( Channel $c ) => $this->matches( $c, $post, $ctx )
			)
		);
	}

	/**
	 * Si las reglas del canal aceptan el post.
	 *
	 * @param Channel          $channel Canal.
	 * @param \WP_Post         $post    Post.
	 * @param PostContext|null $ctx     Valores sin guardar.
	 * @return bool
	 */
	public function matches( Channel $channel, \WP_Post $post, ?PostContext $ctx = null ): bool {
		if ( ! (bool) $this->settings->get( 'rules.enabled', $channel->settings ) ) {
			return false;
		}

		$post_type = $ctx?->post_type ?? $post->post_type;
		if ( ! in_array( $post_type, (array) $this->settings->get( 'rules.post_types', $channel->settings ), true ) ) {
			return false;
		}

		foreach ( $this->term_rules( 'exclude', $channel ) as $taxonomy => $ids ) {
			if ( $ids && array_intersect( $ids, $this->post_terms( $post, $taxonomy, $ctx ) ) ) {
				return false;
			}
		}

		foreach ( $this->term_rules( 'include', $channel ) as $taxonomy => $ids ) {
			if ( $ids && ! array_intersect( $ids, $this->post_terms( $post, $taxonomy, $ctx ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Canales activos, con los ajustes sin guardar aplicados.
	 *
	 * @return Channel[]
	 */
	public function active(): array {
		return array_map(
			fn( Channel $c ) => isset( $this->channel_settings[ $c->id ] ) ? $c->with_settings( (array) $this->channel_settings[ $c->id ] ) : $c,
			$this->channels->active()
		);
	}

	/**
	 * Términos del post por cada taxonomía que mencionan las reglas.
	 *
	 * @param \WP_Post         $post Post.
	 * @param PostContext|null $ctx  Valores sin guardar.
	 * @return array<string,int[]>
	 */
	public function terms_of( \WP_Post $post, ?PostContext $ctx = null ): array {
		$taxonomies = array();
		foreach ( array_merge( array( null ), $this->channels->all() ) as $channel ) {
			foreach ( array( 'include', 'exclude' ) as $kind ) {
				$taxonomies = array_merge( $taxonomies, array_keys( $this->term_rules( $kind, $channel ) ) );
			}
		}

		$terms = array();
		foreach ( array_unique( $taxonomies ) as $taxonomy ) {
			$terms[ $taxonomy ] = $this->post_terms( $post, $taxonomy, $ctx );
		}

		return $terms;
	}

	/**
	 * Mapa taxonomía => ids de `rules.include` o `rules.exclude`: el general, con las
	 * taxonomías que personaliza el canal sustituidas.
	 *
	 * @param string       $kind    "include" o "exclude".
	 * @param Channel|null $channel Canal, o null para solo el general.
	 * @return array<string,int[]>
	 */
	private function term_rules( string $kind, ?Channel $channel ): array {
		$general = $this->settings->get( 'rules.' . $kind );
		$map     = is_array( $general ) ? $general : array();
		$own     = $channel ? ( $channel->settings['rules'][ $kind ] ?? array() ) : array();

		foreach ( is_array( $own ) ? $own : array() as $taxonomy => $ids ) {
			$map[ $taxonomy ] = $ids;
		}

		return array_map( static fn( $ids ) => array_map( 'intval', (array) $ids ), $map );
	}

	/**
	 * Ids de términos del post en una taxonomía (del contexto o guardados).
	 *
	 * @param \WP_Post         $post     Post.
	 * @param string           $taxonomy Taxonomía.
	 * @param PostContext|null $ctx      Valores sin guardar.
	 * @return int[]
	 */
	private function post_terms( \WP_Post $post, string $taxonomy, ?PostContext $ctx ): array {
		if ( isset( $ctx->terms[ $taxonomy ] ) ) {
			return $ctx->terms[ $taxonomy ];
		}

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}

		$ids = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );

		return is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
	}
}
