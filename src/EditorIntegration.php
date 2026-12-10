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
	 * Handle del script del panel "Redes".
	 */
	public const SCRIPT_HANDLE = 'voceador-editor-panel';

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
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_assets' ) );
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

	/**
	 * Encola el panel "Redes" del editor de bloques en los tipos de contenido configurados.
	 */
	public function enqueue_block_assets(): void {
		$post   = get_post();
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$type   = null !== $screen && '' !== (string) $screen->post_type ? (string) $screen->post_type : ( null !== $post ? $post->post_type : '' );

		if ( '' === $type || ! in_array( $type, $this->post_types(), true ) ) {
			return;
		}

		$url = plugin_dir_url( VOCEADOR_FILE );

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			$url . 'assets/js/editor-panel.js',
			array( 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-data', 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n', 'wp-compose' ),
			VOCEADOR_VERSION,
			true
		);
		wp_enqueue_style( self::SCRIPT_HANDLE, $url . 'assets/css/editor.css', array( 'wp-components' ), VOCEADOR_VERSION );
		wp_set_script_translations( self::SCRIPT_HANDLE, 'voceador', VOCEADOR_DIR . '/languages' );

		$taxonomies = array();
		foreach ( get_object_taxonomies( $type, 'objects' ) as $taxonomy ) {
			if ( ! $taxonomy->show_in_rest ) {
				continue;
			}
			$taxonomies[] = array(
				'slug'     => $taxonomy->name,
				'restBase' => is_string( $taxonomy->rest_base ) && '' !== $taxonomy->rest_base ? $taxonomy->rest_base : $taxonomy->name,
			);
		}

		$data = array(
			'postId'       => null !== $post ? (int) $post->ID : 0,
			'taxonomies'   => $taxonomies,
			'pollInterval' => 10000,
			'pollMax'      => 300000,
			'debounce'     => 800,
		);

		wp_add_inline_script( self::SCRIPT_HANDLE, 'window.voceadorEditor = ' . wp_json_encode( $data ) . ';', 'before' );
	}
}
