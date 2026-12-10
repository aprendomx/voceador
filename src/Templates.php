<?php
/**
 * Plantillas de caption y comentario.
 *
 * @package Voceador
 */

namespace Voceador;

use Voceador\Channels\Channel;

/**
 * Sustituye marcadores y limpia el texto para redes sociales.
 */
final class Templates {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Ajustes.
	 */
	public function __construct( private Settings $settings ) {}

	/**
	 * Marcadores disponibles y su descripción traducida.
	 *
	 * @return array<string,string>
	 */
	public static function placeholders(): array {
		return array(
			'title'          => __( 'Título del post', 'voceador' ),
			'excerpt'        => __( 'Extracto (o las primeras 40 palabras)', 'voceador' ),
			'permalink'      => __( 'Enlace permanente (con los UTM del canal)', 'voceador' ),
			'shortlink'      => __( 'Enlace corto, sin UTM', 'voceador' ),
			'site_name'      => __( 'Nombre del sitio', 'voceador' ),
			'author'         => __( 'Autor', 'voceador' ),
			'category'       => __( 'Primera categoría', 'voceador' ),
			'categories'     => __( 'Categorías separadas por comas', 'voceador' ),
			'tags_hashtags'  => __( 'Etiquetas como hashtags', 'voceador' ),
			'date'           => __( 'Fecha con el formato del sitio', 'voceador' ),
			'social_message' => __( 'Texto social, con respaldo en extracto y título', 'voceador' ),
			'channel_alias'  => __( 'Alias del canal', 'voceador' ),
			'channel_type'   => __( 'Tipo de canal', 'voceador' ),
		);
	}

	/**
	 * Renderiza una plantilla para un post.
	 *
	 * Solo calcula los marcadores presentes en la plantilla: cada closure de
	 * {@see vars()} se invoca como mucho una vez por marcador usado en esta
	 * llamada, y su resultado se cachea en $resolved mientras dura la llamada.
	 *
	 * @param string           $template Plantilla con marcadores {clave}.
	 * @param \WP_Post         $post     Post.
	 * @param array            $extra    Marcadores adicionales clave => valor; tienen prioridad sobre los calculados.
	 * @param PostContext|null $ctx      Valores sin guardar que sustituyen a los guardados.
	 * @param Channel|null     $channel  Canal (habilita {channel_alias}, {channel_type} y los UTM).
	 * @return string
	 */
	public function render( string $template, \WP_Post $post, array $extra = array(), ?PostContext $ctx = null, ?Channel $channel = null ): string {
		return $this->render_with( $template, $post, $extra, $ctx ?? PostContext::none(), $channel, true );
	}

	/**
	 * Implementación de {@see render()} con control sobre los UTM.
	 *
	 * @param string       $template Plantilla.
	 * @param \WP_Post     $post     Post.
	 * @param array        $extra    Marcadores adicionales.
	 * @param PostContext  $ctx      Contexto.
	 * @param Channel|null $channel  Canal.
	 * @param bool         $utm      Si {permalink} lleva los UTM del canal.
	 * @return string
	 */
	private function render_with( string $template, \WP_Post $post, array $extra, PostContext $ctx, ?Channel $channel, bool $utm ): string {
		preg_match_all( '/\{([a-z_]+)\}/', $template, $matches );
		$keys = array_unique( $matches[1] );

		$resolvers = $this->vars( $post, $ctx, $channel, $utm );
		$resolved  = array();

		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $extra ) || ! array_key_exists( $key, $resolvers ) ) {
				continue;
			}
			$resolved[ $key ] = ( $resolvers[ $key ] )();
		}

		$vars = array_merge( $resolved, $extra );

		$out = preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( array $m ) use ( $vars ): string {
				return array_key_exists( $m[1], $vars ) ? (string) $vars[ $m[1] ] : $m[0];
			},
			$template
		);

		return trim( (string) $out );
	}

	/**
	 * Caption tras los filtros y antes del límite de longitud.
	 *
	 * @param Channel          $channel Canal.
	 * @param \WP_Post         $post    Post.
	 * @param PostContext|null $ctx     Contexto sin guardar.
	 * @return string
	 */
	public function raw_caption( Channel $channel, \WP_Post $post, ?PostContext $ctx = null ): string {
		$text = $this->render( (string) $this->settings->get( 'templates.caption', $channel->settings ), $post, array(), $ctx, $channel );

		/**
		 * Permite modificar el caption antes de publicarlo.
		 *
		 * @param string   $text    Caption.
		 * @param \WP_Post $post    Post.
		 * @param Channel  $channel Canal.
		 */
		return (string) apply_filters( 'voceador_caption', $text, $post, $channel );
	}

	/**
	 * Caption final de un post para un canal.
	 *
	 * @param Channel          $channel Canal.
	 * @param \WP_Post         $post    Post.
	 * @param PostContext|null $ctx     Contexto sin guardar.
	 * @return string
	 */
	public function caption( Channel $channel, \WP_Post $post, ?PostContext $ctx = null ): string {
		return $this->limit( $this->raw_caption( $channel, $post, $ctx ), $channel );
	}

	/**
	 * Comentario tras los filtros y antes del límite de longitud.
	 *
	 * @param Channel          $channel Canal.
	 * @param \WP_Post         $post    Post.
	 * @param PostContext|null $ctx     Contexto sin guardar.
	 * @return string
	 */
	public function raw_comment( Channel $channel, \WP_Post $post, ?PostContext $ctx = null ): string {
		$text = $this->render( (string) $this->settings->get( 'templates.comment', $channel->settings ), $post, array(), $ctx, $channel );

		/**
		 * Permite modificar el comentario antes de publicarlo.
		 *
		 * @param string   $text    Comentario.
		 * @param \WP_Post $post    Post.
		 * @param Channel  $channel Canal.
		 */
		return (string) apply_filters( 'voceador_comment', $text, $post, $channel );
	}

	/**
	 * Comentario final de un post para un canal.
	 *
	 * @param Channel          $channel Canal.
	 * @param \WP_Post         $post    Post.
	 * @param PostContext|null $ctx     Contexto sin guardar.
	 * @return string
	 */
	public function comment( Channel $channel, \WP_Post $post, ?PostContext $ctx = null ): string {
		return $this->limit( $this->raw_comment( $channel, $post, $ctx ), $channel );
	}

	/**
	 * Indica si el límite del canal recortaría el texto.
	 *
	 * @param Channel $channel     Canal.
	 * @param string  $untruncated Texto antes del límite.
	 * @return bool
	 */
	public function was_truncated( Channel $channel, string $untruncated ): bool {
		$max = (int) $this->settings->get( 'templates.max_length', $channel->settings );

		return $max > 0 && mb_strlen( $untruncated ) > $max;
	}

	/**
	 * Recorta un texto en un límite de caracteres, en el último espacio si puede.
	 *
	 * @param string $text Texto.
	 * @param int    $max  Longitud máxima incluyendo la elipsis.
	 * @return string
	 */
	public static function truncate( string $text, int $max ): string {
		if ( $max <= 0 || mb_strlen( $text ) <= $max ) {
			return $text;
		}

		$cut   = mb_substr( $text, 0, $max - 1 );
		$space = mb_strrpos( $cut, ' ' );

		if ( false !== $space && $space > 0 ) {
			$cut = mb_substr( $cut, 0, $space );
		}

		return rtrim( $cut ) . '…';
	}

	/**
	 * Aplica el límite de longitud del canal.
	 *
	 * @param string  $text    Texto.
	 * @param Channel $channel Canal.
	 * @return string
	 */
	private function limit( string $text, Channel $channel ): string {
		return self::truncate( $text, (int) $this->settings->get( 'templates.max_length', $channel->settings ) );
	}

	/**
	 * Resolutores perezosos de los marcadores de un post.
	 *
	 * Cada valor es un closure sin argumentos que calcula el marcador solo
	 * cuando se invoca; {@see render()} solo invoca los que aparecen en la
	 * plantilla.
	 *
	 * @param \WP_Post     $post    Post.
	 * @param PostContext  $ctx     Contexto.
	 * @param Channel|null $channel Canal.
	 * @param bool         $utm     Si el permalink lleva UTM.
	 * @return array<string, callable(): string>
	 */
	private function vars( \WP_Post $post, PostContext $ctx, ?Channel $channel, bool $utm ): array {
		$vars = array(
			'title'          => fn(): string => self::clean( $this->title( $post, $ctx ) ),
			'excerpt'        => fn(): string => self::clean( $this->excerpt( $post, $ctx ) ),
			'permalink'      => fn(): string => $utm && $channel ? $this->with_utm( $this->base_permalink( $post, $ctx ), $post, $ctx, $channel ) : $this->base_permalink( $post, $ctx ),
			'shortlink'      => fn(): string => (string) wp_get_shortlink( $post->ID ),
			'site_name'      => fn(): string => self::clean( get_bloginfo( 'name' ) ),
			'author'         => fn(): string => self::clean( (string) get_the_author_meta( 'display_name', (int) $post->post_author ) ),
			'category'       => fn(): string => self::clean( (string) ( $this->term_names( $post, $ctx, 'category' )[0] ?? '' ) ),
			'categories'     => fn(): string => self::clean( implode( ', ', $this->term_names( $post, $ctx, 'category' ) ) ),
			'tags_hashtags'  => fn(): string => $this->hashtags( $this->term_names( $post, $ctx, 'post_tag' ) ),
			'date'           => fn(): string => (string) mysql2date( (string) get_option( 'date_format' ), null !== $ctx->date ? $ctx->date : $post->post_date, true ),
			'social_message' => fn(): string => $this->social_message( $post, $ctx, $channel ),
		);

		if ( $channel ) {
			$vars['channel_alias'] = fn(): string => self::clean( $channel->alias );
			$vars['channel_type']  = fn(): string => $channel->type;
		}

		return $vars;
	}

	/**
	 * Título tras los filtros de `the_title` (wptexturize, etc.), también el del contexto.
	 *
	 * Un título sin guardar pasa por {@see get_the_title()} sobre una copia del post: así
	 * las comillas, "--" y "..." se transforman igual que al publicar.
	 *
	 * @param \WP_Post    $post Post.
	 * @param PostContext $ctx  Contexto.
	 * @return string
	 */
	private function title( \WP_Post $post, PostContext $ctx ): string {
		if ( null === $ctx->title ) {
			return get_the_title( $post );
		}

		$copy             = clone $post;
		$copy->post_title = $ctx->title;

		return get_the_title( $copy );
	}

	/**
	 * Permalink real o simulado, sin UTM.
	 *
	 * @param \WP_Post    $post Post.
	 * @param PostContext $ctx  Contexto.
	 * @return string
	 */
	private function base_permalink( \WP_Post $post, PostContext $ctx ): string {
		return null !== $ctx->permalink ? $ctx->permalink : (string) get_permalink( $post );
	}

	/**
	 * Añade los UTM del canal a un enlace.
	 *
	 * @param string      $url     Enlace.
	 * @param \WP_Post    $post    Post.
	 * @param PostContext $ctx     Contexto.
	 * @param Channel     $channel Canal.
	 * @return string
	 */
	private function with_utm( string $url, \WP_Post $post, PostContext $ctx, Channel $channel ): string {
		$template = trim( (string) $this->settings->get( 'templates.utm', $channel->settings ) );
		if ( '' === $template ) {
			return $url;
		}

		// Se separa la plantilla sin renderizar: así un "&", "=" o "#" dentro de un valor no rompe la consulta.
		$args = array();
		foreach ( explode( '&', $template ) as $pair ) {
			$parts = explode( '=', $pair, 2 );
			$key   = trim( $parts[0] );
			$value = $this->render_with( $parts[1] ?? '', $post, array(), $ctx, $channel, false );
			if ( '' !== $key && '' !== $value ) {
				$args[ rawurlencode( $key ) ] = rawurlencode( $value );
			}
		}

		if ( ! $args ) {
			return $url;
		}

		return add_query_arg( $args, $url );
	}

	/**
	 * Nombres de los términos de un post en una taxonomía (o los del contexto).
	 *
	 * @param \WP_Post    $post     Post.
	 * @param PostContext $ctx      Contexto.
	 * @param string      $taxonomy Taxonomía.
	 * @return string[]
	 */
	private function term_names( \WP_Post $post, PostContext $ctx, string $taxonomy ): array {
		// Etiquetas por term_id (el orden en que se crearon los términos); el resto, por nombre.
		$orderby = 'post_tag' === $taxonomy ? 'term_id' : 'name';

		if ( is_array( $ctx->terms ) && isset( $ctx->terms[ $taxonomy ] ) ) {
			// El editor manda los términos en el orden en que se marcaron: la base de datos los
			// ordena como al publicar (misma columna y misma intercalación).
			$ids   = array_values( array_filter( array_map( 'intval', (array) $ctx->terms[ $taxonomy ] ) ) );
			$found = array() === $ids ? array() : get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'include'    => $ids,
					'hide_empty' => false,
					'orderby'    => $orderby,
				)
			);
			$terms = is_array( $found ) ? $found : array();
		} else {
			$found = wp_get_object_terms( $post->ID, $taxonomy, array( 'orderby' => $orderby ) );
			$terms = is_array( $found ) ? $found : array();
		}

		return array_values( array_map( static fn( \WP_Term $t ) => $t->name, array_filter( $terms, static fn( $t ) => $t instanceof \WP_Term ) ) );
	}

	/**
	 * Convierte nombres de etiqueta en hashtags.
	 *
	 * @param string[] $names Nombres.
	 * @return string
	 */
	private function hashtags( array $names ): string {
		$tags = array();
		foreach ( $names as $name ) {
			$tag = '#' . preg_replace( '/[^\p{L}\p{N}]+/u', '', self::clean( $name ) );
			if ( '#' !== $tag ) {
				$tags[] = $tag;
			}
		}

		return implode( ' ', $tags );
	}

	/**
	 * Extracto del post sin pasar por los filtros de tema.
	 *
	 * @param \WP_Post    $post Post.
	 * @param PostContext $ctx  Contexto.
	 * @return string
	 */
	private function excerpt( \WP_Post $post, PostContext $ctx ): string {
		$excerpt = null !== $ctx->excerpt ? $ctx->excerpt : $post->post_excerpt;
		if ( '' !== trim( $excerpt ) ) {
			return $excerpt;
		}

		return wp_trim_words( null !== $ctx->content ? $ctx->content : $post->post_content, 40, '…' );
	}

	/**
	 * Primer valor no vacío (ya limpio) de la cadena de fallback del texto social.
	 *
	 * @param \WP_Post     $post    Post.
	 * @param PostContext  $ctx     Contexto.
	 * @param Channel|null $channel Canal: su cadena propia sustituye a la general.
	 * @return string
	 */
	private function social_message( \WP_Post $post, PostContext $ctx, ?Channel $channel = null ): string {
		$chain = (array) $this->settings->get( 'templates.social_fallback', $channel ? $channel->settings : array() );

		foreach ( $chain as $source ) {
			$value = match ( (string) $source ) {
				'message' => null !== $ctx->message ? $ctx->message : (string) get_post_meta( $post->ID, EditorIntegration::META_MESSAGE, true ),
				'excerpt' => $this->excerpt( $post, $ctx ),
				'title'   => $this->title( $post, $ctx ),
				default   => '',
			};

			$clean = self::clean( $value );
			if ( '' !== trim( $clean ) ) {
				return $clean;
			}
		}

		return '';
	}

	/**
	 * Limpia HTML, shortcodes y entidades.
	 *
	 * Decodifica las entidades ANTES de quitar shortcodes y etiquetas: un
	 * valor puede traer markup codificado como entidades (p. ej.
	 * `&lt;b&gt;x&lt;/b&gt;`), y si se decodificara después de
	 * `wp_strip_all_tags()` ese markup sobreviviría como texto literal en vez
	 * de limpiarse. La segunda decodificación al final cubre valores que
	 * venían doblemente codificados (p. ej. `&amp;amp;` → `&amp;` → `&`).
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	private static function clean( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// strip_shortcodes() solo quita los registrados; el regex cubre los que no lo estén.
		$text = (string) preg_replace( '/\[\/?[a-zA-Z0-9_-]+[^\]]*\]/', '', strip_shortcodes( $text ) );
		$text = wp_strip_all_tags( $text, true );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '/[ \t]+/', ' ', $text );

		return trim( $text );
	}
}
