<?php
/**
 * Contexto de un post con valores sin guardar.
 *
 * @package Voceador
 */

namespace Voceador;

/**
 * Valores del editor que sustituyen a lo guardado al evaluar reglas y plantillas.
 *
 * Cada propiedad `null` significa "usar lo guardado en el post".
 */
final class PostContext {

	/**
	 * Constructor.
	 *
	 * @param string|null              $title     Título.
	 * @param string|null              $excerpt   Extracto.
	 * @param string|null              $content   Contenido.
	 * @param string|null              $message   Texto social.
	 * @param string|null              $post_type Tipo de contenido.
	 * @param string|null              $permalink Enlace permanente simulado.
	 * @param string|null              $date      Fecha `Y-m-d H:i:s` simulada.
	 * @param bool|null                $skip      "No publicar en redes".
	 * @param int[]|null               $channels  Selección manual de canales.
	 * @param array<string,int[]>|null $terms     Términos por taxonomía.
	 */
	public function __construct(
		public readonly ?string $title = null,
		public readonly ?string $excerpt = null,
		public readonly ?string $content = null,
		public readonly ?string $message = null,
		public readonly ?string $post_type = null,
		public readonly ?string $permalink = null,
		public readonly ?string $date = null,
		public readonly ?bool $skip = null,
		public readonly ?array $channels = null,
		public readonly ?array $terms = null
	) {}

	/**
	 * Contexto vacío, que usa siempre lo guardado.
	 *
	 * @return self
	 */
	public static function none(): self {
		return new self();
	}

	/**
	 * Construye un contexto saneando datos de entrada (por ejemplo, de la petición REST).
	 *
	 * @param array $data Datos sin sanear.
	 * @return self
	 */
	public static function from_array( array $data ): self {
		$text = static fn( string $key ): ?string => isset( $data[ $key ] ) && is_scalar( $data[ $key ] )
			? sanitize_textarea_field( (string) $data[ $key ] )
			: null;

		$content = isset( $data['content'] ) && is_scalar( $data['content'] ) ? wp_kses_post( (string) $data['content'] ) : null;

		$post_type = $text( 'post_type' );
		if ( null !== $post_type && ! post_type_exists( $post_type ) ) {
			$post_type = null;
		}

		$date = isset( $data['date'] ) && is_string( $data['date'] ) ? $data['date'] : null;
		if ( null !== $date ) {
			$parsed = \DateTime::createFromFormat( 'Y-m-d H:i:s', $date );
			if ( ! $parsed || $parsed->format( 'Y-m-d H:i:s' ) !== $date ) {
				$date = null;
			}
		}

		$channels = null;
		if ( isset( $data['channels'] ) && is_array( $data['channels'] ) ) {
			$channels = array_values( array_unique( array_map( 'intval', array_filter( $data['channels'], 'is_numeric' ) ) ) );
		}

		$terms = null;
		if ( isset( $data['terms'] ) && is_array( $data['terms'] ) ) {
			$terms = array();
			foreach ( $data['terms'] as $taxonomy => $ids ) {
				if ( ! is_string( $taxonomy ) || ! taxonomy_exists( $taxonomy ) ) {
					continue;
				}
				$terms[ $taxonomy ] = array_values( array_unique( array_map( 'intval', array_filter( (array) $ids, 'is_numeric' ) ) ) );
			}
		}

		return new self(
			$text( 'title' ),
			$text( 'excerpt' ),
			$content,
			$text( 'message' ),
			$post_type,
			$text( 'permalink' ),
			$date,
			isset( $data['skip'] ) ? (bool) $data['skip'] : null,
			$channels,
			$terms
		);
	}

	/**
	 * Copia con los campos indicados sustituidos (sin sanear: uso interno).
	 *
	 * @param array $data Campos a sustituir, por nombre de propiedad.
	 * @return self
	 */
	public function with( array $data ): self {
		$values = array_merge( get_object_vars( $this ), array_intersect_key( $data, get_object_vars( $this ) ) );

		return new self( ...$values );
	}
}
