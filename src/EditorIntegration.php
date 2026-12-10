<?php
/**
 * Integración con el editor de contenido.
 *
 * @package Voceador
 */

namespace Voceador;

/**
 * Registra las metas del panel "Redes" para los tipos de contenido configurados.
 */
final class EditorIntegration implements Registrable {

	/**
	 * Meta: mensaje social personalizado para Facebook.
	 */
	public const META_MESSAGE = '_voceador_message_fb';

	/**
	 * Constructor.
	 *
	 * @param Settings          $settings Ajustes.
	 * @param ChannelRepository $channels Canales.
	 */
	public function __construct(
		private Settings $settings,
		private ChannelRepository $channels
	) {}

	/**
	 * Registra los hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_meta' ), 20 );
	}

	/**
	 * Tipos de contenido con panel: unión de los generales y los de cada canal.
	 *
	 * Incluye canales pausados para que el panel siga visible.
	 *
	 * @return string[]
	 */
	public function post_types(): array {
		$types = (array) $this->settings->get( 'rules.post_types' );
		foreach ( $this->channels->all() as $channel ) {
			$types = array_merge( $types, (array) $this->settings->get( 'rules.post_types', $channel->settings ) );
		}

		$types = array_filter( array_map( 'strval', $types ), 'post_type_exists' );

		return array_values( array_unique( $types ) );
	}

	/**
	 * Registra las metas para REST y activa el soporte de campos personalizados.
	 */
	public function register_meta(): void {
		$auth = static fn( $allowed, $meta_key, $post_id ): bool => current_user_can( 'edit_post', (int) $post_id );

		$metas = array(
			self::META_MESSAGE   => array(
				'type'         => 'string',
				'show_in_rest' => true,
			),
			Rules::META_SKIP     => array(
				'type'         => 'boolean',
				'show_in_rest' => true,
			),
			Rules::META_CHANNELS => array(
				'type'         => 'array',
				'show_in_rest' => array(
					'schema' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
				),
			),
		);

		foreach ( $this->post_types() as $post_type ) {
			if ( ! post_type_supports( $post_type, 'custom-fields' ) ) {
				add_post_type_support( $post_type, 'custom-fields' );
			}

			foreach ( $metas as $key => $args ) {
				register_post_meta(
					$post_type,
					$key,
					$args + array(
						'single'        => true,
						'auth_callback' => $auth,
					)
				);
			}
		}
	}

	/**
	 * Indica si el post ya se publicó alguna vez (los controles de "Dónde" se bloquean).
	 *
	 * @param int $post_id Id del post.
	 * @return bool
	 */
	public function is_locked( int $post_id ): bool {
		return '' !== get_post_meta( $post_id, Trigger::META_FIRST_PUBLISHED, true );
	}
}
