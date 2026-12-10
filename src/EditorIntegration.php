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
	 * Handle del script de la meta box del editor clásico.
	 */
	public const CLASSIC_HANDLE = 'voceador-classic-box';

	/**
	 * Acción y campo del nonce de la meta box.
	 */
	public const NONCE_ACTION = 'voceador_meta_box';
	public const NONCE_FIELD  = 'voceador_meta_box_nonce';

	/**
	 * Constructor.
	 *
	 * @param Settings          $settings Ajustes.
	 * @param ChannelRepository $channels Canales.
	 * @param Rules             $rules    Reglas de canales.
	 * @param JobRepository     $jobs     Trabajos.
	 */
	public function __construct(
		private Settings $settings,
		private ChannelRepository $channels,
		private Rules $rules,
		private JobRepository $jobs
	) {}

	/**
	 * Registra los hooks.
	 */
	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_meta' ), 20 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_assets' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 10, 2 );
		add_action( 'save_post', array( $this, 'save_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_classic_assets' ) );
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
	 * Aviso que explica el bloqueo: los controles se bloquean al encolar, minutos antes
	 * de que la nota salga, así que el texto depende de cómo van los trabajos.
	 *
	 * @param int $post_id Post.
	 * @return string Vacío si no está bloqueado.
	 */
	public function locked_note( int $post_id ): string {
		if ( ! $this->is_locked( $post_id ) ) {
			return '';
		}

		$statuses = array_map( static fn( Job $job ): string => $job->status, $this->jobs->find_for_post( $post_id ) );

		if ( array() === $statuses || in_array( 'published', $statuses, true ) ) {
			return __( 'Ya se publicó en redes; los cambios aquí no se vuelven a publicar', 'voceador' );
		}

		if ( array() !== array_intersect( array( 'pending', 'running', 'rate_limited' ), $statuses ) ) {
			return __( 'En cola para publicarse en redes; saldrá en unos minutos', 'voceador' );
		}

		return __( 'No se publicó en redes; revisa el estado más abajo', 'voceador' );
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
			array( 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-data', 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ),
			VOCEADOR_VERSION,
			true
		);
		wp_enqueue_style( self::SCRIPT_HANDLE, $url . 'assets/css/editor.css', array( 'wp-components' ), VOCEADOR_VERSION );
		wp_set_script_translations( self::SCRIPT_HANDLE, 'voceador', VOCEADOR_DIR . '/languages' );

		$data = $this->script_data( $post, $type );

		wp_add_inline_script( self::SCRIPT_HANDLE, 'window.voceadorEditor = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * Datos en línea (`voceadorEditor`) comunes al panel de bloques y a la meta box.
	 *
	 * @param \WP_Post|null $post Post en edición.
	 * @param string        $type Tipo de contenido.
	 * @return array<string,mixed>
	 */
	private function script_data( ?\WP_Post $post, string $type ): array {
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

		return array(
			'postId'       => null !== $post ? (int) $post->ID : 0,
			'taxonomies'   => $taxonomies,
			'pollInterval' => 10000,
			'pollMax'      => 300000,
			'debounce'     => 800,
		);
	}

	/**
	 * Indica si el post se edita con el editor clásico y es de un tipo con panel.
	 *
	 * @param \WP_Post|null $post Post.
	 */
	private function uses_classic_box( ?\WP_Post $post ): bool {
		if ( null === $post || ! in_array( $post->post_type, $this->post_types(), true ) ) {
			return false;
		}

		return ! use_block_editor_for_post( $post );
	}

	/**
	 * Registra la meta box "Redes" cuando no se usa el editor de bloques.
	 *
	 * @param string        $post_type Tipo de contenido.
	 * @param \WP_Post|null $post      Post.
	 */
	public function add_meta_box( string $post_type = '', $post = null ): void {
		if ( ! $post instanceof \WP_Post || ! $this->uses_classic_box( $post ) ) {
			return;
		}

		\add_meta_box( 'voceador_redes', __( 'Redes', 'voceador' ), array( $this, 'render_meta_box' ), $post_type, 'side', 'default' );
	}

	/**
	 * Pinta la meta box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function render_meta_box( \WP_Post $post ): void {
		$locked   = $this->is_locked( $post->ID );
		$disabled = $locked ? ' disabled' : '';
		$saved    = array_map( 'intval', (array) get_post_meta( $post->ID, Rules::META_CHANNELS, true ) );
		$saved    = array_filter( $saved );
		$manual   = array() !== $saved;
		if ( ! $manual ) {
			$saved = array_map( static fn( Channels\Channel $channel ): int => $channel->id, $this->rules->channels_for( $post ) );
		}

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<div id="voceador-classic-box" class="voceador-classic-box">';

		if ( $locked ) {
			echo '<p class="voceador-panel__locked" id="voceador-classic-locked">' . esc_html( $this->locked_note( $post->ID ) ) . '</p>';
		}

		echo '<p><label for="voceador_message"><strong>' . esc_html__( 'Texto social', 'voceador' ) . '</strong></label>';
		echo '<textarea id="voceador_message" name="voceador_message" rows="4" class="widefat"' . esc_attr( $disabled ) . '>' . esc_textarea( (string) get_post_meta( $post->ID, self::META_MESSAGE, true ) ) . '</textarea></p>';

		echo '<p><label><input type="checkbox" id="voceador_skip" name="voceador_skip" value="1"' . checked( (bool) get_post_meta( $post->ID, Rules::META_SKIP, true ), true, false ) . esc_attr( $disabled ) . ' /> ' . esc_html__( 'No publicar en redes', 'voceador' ) . '</label></p>';

		echo '<input type="hidden" id="voceador_channels_touched" name="voceador_channels_touched" value="0" />';
		echo '<fieldset class="voceador-panel__channels" data-manual="' . ( $manual ? '1' : '0' ) . '"><legend><strong>' . esc_html__( 'Canales', 'voceador' ) . '</strong></legend>';
		foreach ( $this->channels->active() as $channel ) {
			echo '<label style="display:block"><input type="checkbox" class="voceador-channel" name="voceador_channels[]" value="' . esc_attr( (string) $channel->id ) . '"' . checked( in_array( $channel->id, $saved, true ), true, false ) . esc_attr( $disabled ) . ' /> ' . esc_html( $channel->alias ) . '</label>';
		}
		if ( ! $locked ) {
			echo '<p class="voceador-panel__manual" id="voceador-classic-manual"' . ( $manual ? '' : ' hidden' ) . '>' . esc_html__( 'Selección manual.', 'voceador' ) . ' <button type="button" class="button-link" id="voceador-classic-reset">' . esc_html__( 'Volver a las reglas', 'voceador' ) . '</button></p>';
		}
		echo '</fieldset>';

		echo '<div id="voceador-classic-preview" aria-live="polite"></div>';
		echo '<div id="voceador-classic-status" aria-live="polite"></div>';
		echo '</div>';
	}

	/**
	 * Guarda los campos de la meta box.
	 *
	 * @param int $post_id Id del post.
	 */
	public function save_meta_box( int $post_id ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || $this->is_locked( $post_id ) ) {
			return;
		}

		// Crudo como desde el editor de bloques (REST): Templates::clean() lo limpia al publicar y
		// la vista previa coincide. sanitize_textarea_field() quitaría, p. ej., el "%de" de "50%de".
		$message = isset( $_POST['voceador_message'] ) ? trim( PostContext::raw_text( wp_unslash( (string) $_POST['voceador_message'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PostContext::raw_text() quita UTF-8 inválido y caracteres de control; se escapa al mostrarse.
		if ( '' === $message ) {
			delete_post_meta( $post_id, self::META_MESSAGE );
		} else {
			// update_post_meta() quita barras: se añaden para conservar las del usuario.
			update_post_meta( $post_id, self::META_MESSAGE, wp_slash( $message ) );
		}

		if ( ! empty( $_POST['voceador_skip'] ) ) {
			update_post_meta( $post_id, Rules::META_SKIP, true );
		} else {
			delete_post_meta( $post_id, Rules::META_SKIP );
		}

		// Solo se guarda la selección manual si el usuario tocó los canales.
		if ( empty( $_POST['voceador_channels_touched'] ) ) {
			return;
		}

		$existing = array_map( static fn( Channels\Channel $channel ): int => $channel->id, $this->channels->all() );
		$posted   = isset( $_POST['voceador_channels'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['voceador_channels'] ) ) : array();
		$ids      = array_values( array_unique( array_filter( $posted, static fn( int $id ): bool => in_array( $id, $existing, true ) ) ) );
		update_post_meta( $post_id, Rules::META_CHANNELS, $ids );
	}

	/**
	 * Encola el script de la meta box en la pantalla del editor clásico.
	 *
	 * @param string $hook Pantalla de administración.
	 */
	public function enqueue_classic_assets( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! $this->uses_classic_box( get_post() ) ) {
			return;
		}

		$post = get_post();
		$url  = plugin_dir_url( VOCEADOR_FILE );

		wp_enqueue_script( self::CLASSIC_HANDLE, $url . 'assets/js/classic-box.js', array( 'wp-api-fetch', 'wp-i18n' ), VOCEADOR_VERSION, true );
		wp_set_script_translations( self::CLASSIC_HANDLE, 'voceador', VOCEADOR_DIR . '/languages' );
		wp_add_inline_script( self::CLASSIC_HANDLE, 'window.voceadorEditor = ' . wp_json_encode( $this->script_data( $post, $post->post_type ) ) . ';', 'before' );
		wp_enqueue_style( self::SCRIPT_HANDLE, $url . 'assets/css/editor.css', array(), VOCEADOR_VERSION );
	}
}
