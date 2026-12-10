<?php
/**
 * Ajustes del plugin.
 *
 * @package Voceador
 */

namespace Voceador;

/**
 * Resuelve cada ajuste en este orden: canal → sitio → red → default en código.
 */
final class Settings {

	/**
	 * Nombre corto de la opción del sitio.
	 */
	public const OPTION = 'settings';

	/**
	 * Nombre corto de la opción de red.
	 */
	public const NETWORK_OPTION = 'network_defaults';

	/**
	 * Valores sin guardar que se fusionan sobre la capa del sitio (vista previa).
	 *
	 * @var array
	 */
	private array $site_overrides = array();

	/**
	 * Valores por defecto.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		$defaults = array(
			'graph_version' => 'v26.0',
			'rules'         => array(
				'enabled'    => true,
				'post_types' => array( 'post' ),
				'include'    => array(),
				'exclude'    => array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Clave de ajustes de Voceador (términos cuyas notas no se publican), no un argumento de WP_Query ni de get_terms().
			),
			'templates'     => array(
				'caption'         => "{title}\n\n{social_message}",
				'comment'         => '{permalink}',
				'max_length'      => 0,
				'utm'             => '',
				'social_fallback' => array( 'message', 'excerpt', 'title' ),
			),
			'image'         => array(
				'fb_size'  => 'large',
				'fb_mode'  => 'file',
				'no_image' => 'skip',
			),
			'execution'     => array(
				'delay'               => 30,
				'comment_delay'       => 60,
				'comment_enabled'     => true,
				'retries'             => 5,
				'backoff_base'        => 120,
				'publish_scheduled'   => true,
				'publish_republished' => false,
			),
			'log'           => array(
				'level'          => 'info',
				'retention_days' => 30,
			),
			'uninstall'     => array(
				'delete_meta' => false,
			),
		);

		/**
		 * Permite cambiar los valores por defecto del plugin.
		 *
		 * @param array $defaults Árbol de ajustes.
		 */
		return (array) apply_filters( 'voceador_settings_defaults', $defaults );
	}

	/**
	 * Devuelve un ajuste por su ruta ("execution.delay").
	 *
	 * @param string $path              Ruta con puntos.
	 * @param array  $channel_overrides Ajustes propios del canal (misma forma que el árbol).
	 * @return mixed null si no existe en ningún nivel.
	 */
	public function get( string $path, array $channel_overrides = array() ): mixed {
		$keys = explode( '.', $path );

		foreach ( $this->layers( $channel_overrides ) as $layer ) {
			$value = self::dig( $layer, $keys );
			if ( null !== $value ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * Árbol completo con todas las capas fusionadas (sin canal).
	 *
	 * @return array
	 */
	public function all(): array {
		$layers = array_reverse( $this->layers( array() ) );

		return array_reduce(
			$layers,
			static function ( array $carry, array $layer ): array {
				return self::merge( $carry, $layer );
			},
			array()
		);
	}

	/**
	 * Copia cuya capa de sitio es la guardada fusionada con `$site`, sin guardar nada.
	 *
	 * @param array $site Árbol parcial (por ejemplo, el formulario de Ajustes).
	 * @return Settings
	 */
	public function with_site_overrides( array $site ): Settings {
		$copy                 = clone $this;
		$copy->site_overrides = self::merge( $this->site_overrides, $site );

		return $copy;
	}

	/**
	 * Quita una ruta de un árbol de ajustes y poda las ramas que quedan vacías.
	 *
	 * Sirve para "heredar" en los ajustes propios de un canal: sin la clave, la
	 * resolución pasa al nivel superior.
	 *
	 * @param array  $tree Árbol.
	 * @param string $path Ruta con puntos ("templates.caption").
	 * @return array
	 */
	public static function without_path( array $tree, string $path ): array {
		$keys = explode( '.', $path );
		$key  = array_shift( $keys );

		if ( ! array_key_exists( $key, $tree ) ) {
			return $tree;
		}

		if ( array() === $keys ) {
			unset( $tree[ $key ] );
			return $tree;
		}

		if ( ! is_array( $tree[ $key ] ) ) {
			return $tree;
		}

		$child = self::without_path( $tree[ $key ], implode( '.', $keys ) );
		if ( $child === $tree[ $key ] ) {
			return $tree;
		}
		if ( array() === $child ) {
			unset( $tree[ $key ] );
		} else {
			$tree[ $key ] = $child;
		}

		return $tree;
	}

	/**
	 * Guarda ajustes del sitio fusionándolos con los existentes.
	 *
	 * @param array $values Árbol parcial.
	 */
	public function update( array $values ): void {
		$current = $this->stored_site();
		$merged  = self::merge( $current, $values );

		if ( false === get_option( VOCEADOR_PREFIX . self::OPTION ) ) {
			add_option( VOCEADOR_PREFIX . self::OPTION, $merged, '', false );
			return;
		}

		update_option( VOCEADOR_PREFIX . self::OPTION, $merged, false );
	}

	/**
	 * Capas de mayor a menor prioridad.
	 *
	 * @param array $channel_overrides Ajustes del canal.
	 * @return array[]
	 */
	private function layers( array $channel_overrides ): array {
		$layers = array( $channel_overrides, $this->site() );

		if ( is_multisite() ) {
			$layers[] = (array) get_site_option( VOCEADOR_PREFIX . self::NETWORK_OPTION, array() );
		}

		$layers[] = self::defaults();

		return $layers;
	}

	/**
	 * Capa del sitio: lo guardado más los valores sin guardar de {@see with_site_overrides()}.
	 *
	 * @return array
	 */
	private function site(): array {
		return array() === $this->site_overrides ? $this->stored_site() : self::merge( $this->stored_site(), $this->site_overrides );
	}

	/**
	 * Ajustes guardados en el sitio.
	 *
	 * @return array
	 */
	private function stored_site(): array {
		$stored = get_option( VOCEADOR_PREFIX . self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Fusiona dos árboles de ajustes de forma recursiva.
	 *
	 * Las listas (arrays secuenciales, `array_is_list()` verdadero) se tratan como
	 * un valor atómico: si tanto la base como el override son listas, o si el
	 * override es una lista y la base no lo es (o viceversa), el override
	 * reemplaza a la base por completo en vez de fusionarse índice a índice.
	 * Solo los arrays asociativos (mapas clave → valor) se fusionan clave a clave.
	 * Las claves que solo existen en la base se conservan.
	 *
	 * @param array $base     Árbol base.
	 * @param array $override Árbol que sobrescribe al base.
	 * @return array
	 */
	private static function merge( array $base, array $override ): array {
		foreach ( $override as $key => $value ) {
			$base_value = $base[ $key ] ?? null;

			if ( is_array( $value ) && is_array( $base_value ) && ! array_is_list( $value ) && ! array_is_list( $base_value ) ) {
				$base[ $key ] = self::merge( $base_value, $value );
				continue;
			}

			$base[ $key ] = $value;
		}

		return $base;
	}

	/**
	 * Recorre un árbol por una lista de claves.
	 *
	 * @param array    $tree Árbol.
	 * @param string[] $keys Claves en orden.
	 * @return mixed null si falta alguna clave.
	 */
	private static function dig( array $tree, array $keys ): mixed {
		$node = $tree;

		foreach ( $keys as $key ) {
			if ( ! is_array( $node ) || ! array_key_exists( $key, $node ) ) {
				return null;
			}
			$node = $node[ $key ];
		}

		return $node;
	}
}
