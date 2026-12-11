<?php
/**
 * Pantalla de Ajustes.
 *
 * @package Voceador
 */

namespace Voceador\Admin;

use Voceador\ChannelRepository;
use Voceador\Installer;
use Voceador\Registrable;
use Voceador\Settings;
use Voceador\Templates;

/**
 * Reglas y plantillas generales, y su personalización por canal ("Heredar" por campo).
 */
final class SettingsPage implements Registrable {

	/**
	 * Slug del submenú.
	 */
	public const SLUG = 'voceador-settings';

	/**
	 * Acción de admin-post que guarda los ajustes.
	 */
	public const ACTION_SAVE = 'voceador_save_settings';

	/**
	 * Handle del script de la pantalla.
	 */
	public const SCRIPT_HANDLE = 'voceador-settings';

	/**
	 * Fuentes válidas del texto social, en el orden por defecto.
	 */
	private const FALLBACK_SOURCES = array( 'message', 'excerpt', 'title' );

	/**
	 * Notas publicadas que ofrece el selector de vista previa.
	 */
	private const PREVIEW_POSTS = 10;

	/**
	 * Sufijo de pantalla que devuelve add_submenu_page().
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Caché de {@see taxonomies()} durante la petición.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $taxonomies = null;

	/**
	 * Caché de términos por taxonomía durante la petición.
	 *
	 * @var array<string, \WP_Term[]>
	 */
	private array $terms = array();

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
	 * Engancha el submenú, el guardado y el script.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_' . self::ACTION_SAVE, array( $this, 'handle_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Añade el submenú bajo Voceador.
	 */
	public function add_menu(): void {
		// Primer elemento con el mismo slug que el menú: evita que WordPress lo repita como "Voceador".
		add_submenu_page( ConnectionsPage::SLUG, __( 'Conexiones', 'voceador' ), __( 'Conexiones', 'voceador' ), Installer::CAPABILITY, ConnectionsPage::SLUG );

		$hook = add_submenu_page(
			ConnectionsPage::SLUG,
			__( 'Voceador · Ajustes', 'voceador' ),
			__( 'Ajustes', 'voceador' ),
			Installer::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);

		$this->hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Carga el script solo en esta pantalla.
	 *
	 * @param string $hook Sufijo de la pantalla actual.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}

		$base = array();
		foreach ( $this->channels->all() as $channel ) {
			$base[ $channel->id ] = (object) $this->without_form_paths( $channel->settings );
		}

		wp_enqueue_script( self::SCRIPT_HANDLE, plugin_dir_url( VOCEADOR_FILE ) . 'assets/js/settings.js', array( 'wp-api-fetch', 'wp-i18n' ), VOCEADOR_VERSION, true );
		wp_set_script_translations( self::SCRIPT_HANDLE, 'voceador', VOCEADOR_DIR . '/languages' );
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.voceadorSettings = ' . wp_json_encode(
				array(
					'channelBase' => (object) $base,
					'debounce'    => 800,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Tipos de contenido que se pueden elegir: los públicos, sin adjuntos.
	 *
	 * @return array<string, string> slug => nombre.
	 */
	public function post_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' !== $type->name ) {
				$out[ $type->name ] = (string) $type->labels->name;
			}
		}

		return $out;
	}

	/**
	 * Taxonomías públicas (con interfaz) de los tipos que se pueden elegir.
	 *
	 * @return array<string, string> slug => nombre.
	 */
	public function taxonomies(): array {
		if ( null !== $this->taxonomies ) {
			return $this->taxonomies;
		}

		$out = array();
		foreach ( array_keys( $this->post_types() ) as $post_type ) {
			foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy ) {
				if ( $taxonomy->public && $taxonomy->show_ui ) {
					$out[ $taxonomy->name ] = (string) $taxonomy->labels->name;
				}
			}
		}

		$this->taxonomies = $out;

		return $out;
	}

	/**
	 * Rutas que se pueden personalizar por canal, en el orden de la pantalla.
	 *
	 * @return string[]
	 */
	public function channel_paths(): array {
		$paths = array( 'rules.enabled', 'rules.post_types' );
		foreach ( array( 'include', 'exclude' ) as $kind ) {
			foreach ( array_keys( $this->taxonomies() ) as $taxonomy ) {
				$paths[] = 'rules.' . $kind . '.' . $taxonomy;
			}
		}

		return array_merge( $paths, array( 'templates.caption', 'templates.comment', 'execution.comment_enabled', 'templates.social_fallback', 'templates.utm', 'templates.max_length' ) );
	}

	/**
	 * Sanea la sección general.
	 *
	 * Las casillas y listas sin marcar no llegan en el formulario: valen falso o lista vacía.
	 * Los textos solo se incluyen si vienen.
	 *
	 * @param array $input Datos de `general[...]`, sin barras invertidas.
	 * @return array Árbol parcial.
	 */
	public function sanitize_general( array $input ): array {
		$tree = array(
			'rules'     => array(
				'post_types' => $this->sanitize_post_types( self::dig( $input, 'rules.post_types' ) ),
				'include'    => $this->sanitize_term_map( self::dig( $input, 'rules.include' ) ),
				'exclude'    => $this->sanitize_term_map( self::dig( $input, 'rules.exclude' ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Clave de ajustes de Voceador (términos cuyas notas no se publican), no un argumento de WP_Query ni de get_terms().
			),
			'templates' => array(),
			'execution' => array(
				'comment_enabled' => ! empty( self::dig( $input, 'execution.comment_enabled' ) ),
			),
		);

		foreach ( array( 'caption', 'comment', 'social_fallback', 'utm', 'max_length' ) as $key ) {
			if ( isset( $input['templates'] ) && is_array( $input['templates'] ) && array_key_exists( $key, $input['templates'] ) ) {
				$tree['templates'][ $key ] = $this->sanitize_path( 'templates.' . $key, $input['templates'][ $key ] );
			}
		}

		return $tree;
	}

	/**
	 * Sanea la sección de un canal: solo las rutas sin "Heredar".
	 *
	 * @param array $input Datos de `channels[<id>][...]`, con `inherit[<ruta>]`.
	 * @return array Árbol parcial con las rutas personalizadas.
	 */
	public function sanitize_channel( array $input ): array {
		$inherit = isset( $input['inherit'] ) && is_array( $input['inherit'] ) ? $input['inherit'] : array();
		$tree    = array();

		foreach ( $this->channel_paths() as $path ) {
			if ( ! empty( $inherit[ $path ] ) ) {
				continue;
			}
			$tree = self::set_path( $tree, $path, $this->sanitize_path( $path, self::dig( $input, $path ) ) );
		}

		return $tree;
	}

	/**
	 * Aplica el formulario de un canal sobre sus ajustes guardados.
	 *
	 * @param array $current Ajustes guardados del canal.
	 * @param array $input   Datos de `channels[<id>][...]`.
	 * @return array Ajustes nuevos: lo personalizado fijado, lo heredado borrado, lo ajeno intacto.
	 */
	public function apply_channel( array $current, array $input ): array {
		$custom = $this->sanitize_channel( $input );

		foreach ( $this->channel_paths() as $path ) {
			$current = self::has_path( $custom, $path )
				? self::set_path( $current, $path, self::dig( $custom, $path ) )
				: Settings::without_path( $current, $path );
		}

		return $current;
	}

	/**
	 * Guarda el formulario completo.
	 *
	 * @param array $input Datos del formulario, sin barras invertidas.
	 */
	public function save_from( array $input ): void {
		if ( isset( $input['general'] ) && is_array( $input['general'] ) ) {
			// Los mapas de términos se sustituyen enteros: quitar una taxonomía debe borrarla.
			$this->settings->update(
				array(
					'rules' => array(
						'include' => array(),
						'exclude' => array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Clave de ajustes de Voceador (términos cuyas notas no se publican), no un argumento de WP_Query ni de get_terms().
					),
				)
			);
			$this->settings->update( $this->sanitize_general( $input['general'] ) );
		}

		$channels = isset( $input['channels'] ) && is_array( $input['channels'] ) ? $input['channels'] : array();
		foreach ( $this->channels->all() as $channel ) {
			if ( isset( $channels[ $channel->id ] ) && is_array( $channels[ $channel->id ] ) ) {
				$this->channels->update( $channel->id, array( 'settings' => $this->apply_channel( $channel->settings, $channels[ $channel->id ] ) ) );
			}
		}
	}

	/**
	 * Handler de admin-post.
	 */
	public function handle_save(): void {
		if ( ! current_user_can( Installer::CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permiso para cambiar los ajustes de Voceador.', 'voceador' ), 403 );
		}
		check_admin_referer( self::ACTION_SAVE );

		$this->save_from( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- save_from() sanea cada campo.

		wp_safe_redirect( Messages::url( admin_url( 'admin.php?page=' . self::SLUG ), 'settings_saved' ) );
		exit;
	}

	/**
	 * Pinta la pantalla.
	 */
	public function render(): void {
		echo '<div class="wrap voceador-settings"><h1>' . esc_html__( 'Voceador · Ajustes', 'voceador' ) . '</h1>';

		Messages::render_notices();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="voceador-settings-form">';
		wp_nonce_field( self::ACTION_SAVE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_SAVE ) . '" />';

		echo '<h2>' . esc_html__( 'General', 'voceador' ) . '</h2>';
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $this->general_paths() as $path ) {
			$this->render_field( 'general', $path, $this->field_value( $path, null ), null );
		}
		echo '</tbody></table>';

		$this->render_placeholders();
		$this->render_channels();

		submit_button( __( 'Guardar ajustes', 'voceador' ) );
		echo '</form>';

		$this->render_preview();
		echo '</div>';
	}

	/**
	 * Rutas de la sección general (las del canal sin "Activo en las reglas").
	 *
	 * @return string[]
	 */
	private function general_paths(): array {
		return array_values( array_diff( $this->channel_paths(), array( 'rules.enabled' ) ) );
	}

	/**
	 * Pinta la ayuda de marcadores.
	 */
	private function render_placeholders(): void {
		echo '<h2>' . esc_html__( 'Marcadores', 'voceador' ) . '</h2>';
		echo '<p>' . esc_html__( 'Úsalos en las plantillas y en los UTM; se sustituyen al publicar.', 'voceador' ) . '</p>';
		echo '<table class="widefat striped voceador-placeholders"><tbody>';
		foreach ( Templates::placeholders() as $key => $label ) {
			echo '<tr><td><code>{' . esc_html( $key ) . '}</code></td><td>' . esc_html( $label ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Pinta una sección "Personalizar" por canal.
	 */
	private function render_channels(): void {
		echo '<h2>' . esc_html__( 'Por canal', 'voceador' ) . '</h2>';

		$channels = $this->channels->all();
		if ( ! $channels ) {
			echo '<p>' . esc_html__( 'Todavía no hay ningún canal conectado.', 'voceador' ) . '</p>';
			return;
		}

		echo '<p class="description">' . esc_html__( 'Cada campo hereda el valor general mientras "Heredar" esté marcado. Desmárcalo para dar a ese canal su propio valor.', 'voceador' ) . '</p>';

		foreach ( $channels as $channel ) {
			echo '<details class="voceador-channel-settings" data-channel="' . esc_attr( (string) $channel->id ) . '">';
			echo '<summary><strong>' . esc_html( $channel->alias ) . '</strong> ';
			if ( 'active' !== $channel->status ) {
				echo '<span class="description">(' . esc_html( $channel->status ) . ')</span> ';
			}
			echo '— ' . esc_html__( 'Personalizar', 'voceador' ) . '</summary>';
			echo '<table class="form-table" role="presentation"><tbody>';
			foreach ( $this->channel_paths() as $path ) {
				$this->render_field( (string) $channel->id, $path, $this->field_value( $path, $channel->settings ), ! self::has_path( $channel->settings, $path ) );
			}
			echo '</tbody></table></details>';
		}
	}

	/**
	 * Pinta el selector de notas y el contenedor de la vista previa.
	 */
	private function render_preview(): void {
		echo '<h2>' . esc_html__( 'Vista previa', 'voceador' ) . '</h2>';

		$posts = get_posts(
			array(
				'post_type'        => $this->configured_post_types(),
				'post_status'      => 'publish',
				'numberposts'      => self::PREVIEW_POSTS,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => false,
			)
		);

		if ( ! $posts ) {
			echo '<p>' . esc_html__( 'No hay notas publicadas de los tipos configurados para la vista previa.', 'voceador' ) . '</p>';
			return;
		}

		echo '<p>' . esc_html__( 'Muestra el caption y el comentario de cada canal con los valores del formulario, sin guardarlos.', 'voceador' ) . '</p>';
		echo '<p><label for="voceador-preview-post">' . esc_html__( 'Nota', 'voceador' ) . '</label> ';
		echo '<select id="voceador-preview-post"><option value="">' . esc_html__( '— Elige una nota —', 'voceador' ) . '</option>';
		foreach ( $posts as $post ) {
			echo '<option value="' . esc_attr( (string) $post->ID ) . '">' . esc_html( get_the_title( $post ) ) . '</option>';
		}
		echo '</select></p>';
		echo '<div id="voceador-settings-error" class="notice notice-error inline" hidden style="display:none"><p></p></div>';
		echo '<div id="voceador-settings-preview" aria-live="polite"></div>';
	}

	/**
	 * Tipos de contenido configurados: los generales y los de cada canal.
	 *
	 * @return string[]
	 */
	private function configured_post_types(): array {
		$types = (array) $this->settings->get( 'rules.post_types' );
		foreach ( $this->channels->all() as $channel ) {
			$types = array_merge( $types, (array) $this->settings->get( 'rules.post_types', $channel->settings ) );
		}
		$types = array_values( array_unique( array_filter( array_map( 'strval', $types ), 'post_type_exists' ) ) );

		return $types ? $types : array( 'post' );
	}

	/**
	 * Pinta una fila del formulario.
	 *
	 * @param string    $scope   "general" o id del canal.
	 * @param string    $path    Ruta.
	 * @param mixed     $value   Valor efectivo.
	 * @param bool|null $inherit Estado de "Heredar"; null en la sección general.
	 */
	private function render_field( string $scope, string $path, mixed $value, ?bool $inherit ): void {
		$keys = explode( '.', $path );
		$name = ( 'general' === $scope ? 'general' : 'channels[' . $scope . ']' ) . '[' . implode( '][', $keys ) . ']';
		$id   = 'voceador-' . $scope . '-' . str_replace( '.', '-', $path );
		$kind = $this->kind( $path );

		echo '<tr class="voceador-field" data-scope="' . esc_attr( $scope ) . '" data-path="' . esc_attr( $path ) . '" data-kind="' . esc_attr( $kind ) . '">';
		echo '<th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $this->label( $path ) ) . '</label></th><td>';

		if ( null !== $inherit ) {
			$inherit_name = 'channels[' . $scope . '][inherit][' . $path . ']';
			echo '<label class="voceador-inherit"><input type="checkbox" name="' . esc_attr( $inherit_name ) . '" value="1"' . checked( $inherit, true, false ) . ' /> ' . esc_html__( 'Heredar', 'voceador' ) . '</label><br />';
		}

		switch ( $kind ) {
			case 'checkbox':
				echo '<label><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) $value, true, false ) . ' /> ' . esc_html__( 'Sí', 'voceador' ) . '</label>';
				break;

			case 'textarea':
				echo '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="4" class="large-text code">' . esc_textarea( (string) $value ) . '</textarea>';
				break;

			case 'number':
				echo '<input type="number" min="0" step="1" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) absint( $value ) ) . '" class="small-text" />';
				echo '<p class="description">' . esc_html__( '0 = sin límite.', 'voceador' ) . '</p>';
				break;

			case 'text':
				echo '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" class="large-text code" />';
				echo '<p class="description">' . esc_html__( 'Pares clave=valor separados por &, p. ej. utm_source=facebook&utm_campaign={channel_alias}.', 'voceador' ) . '</p>';
				break;

			case 'post_types':
				$current = array_map( 'strval', (array) $value );
				echo '<fieldset id="' . esc_attr( $id ) . '">';
				foreach ( $this->post_types() as $slug => $label ) {
					echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( $slug ) . '"' . checked( in_array( $slug, $current, true ), true, false ) . ' /> ' . esc_html( $label ) . '</label><br />';
				}
				echo '</fieldset>';
				break;

			case 'terms':
				$current = array_map( 'intval', (array) $value );
				$terms   = $this->term_options( (string) end( $keys ), $current );
				echo '<select multiple size="5" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '[]">';
				foreach ( $terms as $term ) {
					echo '<option value="' . esc_attr( (string) $term->term_id ) . '"' . selected( in_array( (int) $term->term_id, $current, true ), true, false ) . '>' . esc_html( $term->name ) . '</option>';
				}
				echo '</select>';
				break;

			case 'fallback':
				$current = array_values( (array) $value );
				$labels  = $this->fallback_labels();
				echo '<span id="' . esc_attr( $id ) . '">';
				foreach ( array_keys( self::FALLBACK_SOURCES ) as $i ) {
					echo '<select name="' . esc_attr( $name ) . '[]" aria-label="' . esc_attr( sprintf( /* translators: %d: posición */ __( 'Opción %d', 'voceador' ), $i + 1 ) ) . '">';
					echo '<option value="">' . esc_html__( '—', 'voceador' ) . '</option>';
					foreach ( $labels as $source => $label ) {
						echo '<option value="' . esc_attr( $source ) . '"' . selected( $current[ $i ] ?? '', $source, false ) . '>' . esc_html( $label ) . '</option>';
					}
					echo '</select> ';
				}
				echo '</span><p class="description">' . esc_html__( 'Orden en que se busca el texto de {social_message}: se usa el primero que no esté vacío.', 'voceador' ) . '</p>';
				break;
		}//end switch

		echo '</td></tr>';
	}

	/**
	 * Valor efectivo de una ruta para el formulario.
	 *
	 * Los términos se leen como {@see \Voceador\Rules}: el mapa general completo con
	 * las taxonomías que personaliza el canal sustituidas.
	 *
	 * @param string     $path    Ruta.
	 * @param array|null $channel Ajustes del canal, o null en la sección general.
	 * @return mixed
	 */
	private function field_value( string $path, ?array $channel ): mixed {
		if ( 'terms' !== $this->kind( $path ) ) {
			return $this->settings->get( $path, $channel ?? array() );
		}

		list( , $kind, $taxonomy ) = explode( '.', $path, 3 );
		$own                       = $channel['rules'][ $kind ] ?? null;
		if ( is_array( $own ) && array_key_exists( $taxonomy, $own ) ) {
			return (array) $own[ $taxonomy ];
		}
		$general = $this->settings->get( 'rules.' . $kind );

		return is_array( $general ) ? (array) ( $general[ $taxonomy ] ?? array() ) : array();
	}

	/**
	 * Términos de una taxonomía para los selectores, una vez por petición.
	 *
	 * @param string $taxonomy Taxonomía.
	 * @return \WP_Term[]
	 */
	private function terms_of( string $taxonomy ): array {
		if ( ! isset( $this->terms[ $taxonomy ] ) ) {
			$terms                    = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'number'     => 500,
				)
			);
			$this->terms[ $taxonomy ] = is_array( $terms ) ? $terms : array();
		}

		return $this->terms[ $taxonomy ];
	}

	/**
	 * Opciones de un selector de términos: las de {@see terms_of()} más las elegidas que no
	 * estén entre ellas. Si faltara una, guardar el formulario la borraría sin aviso.
	 *
	 * @param string $taxonomy Taxonomía.
	 * @param int[]  $selected Ids elegidos.
	 * @return \WP_Term[]
	 */
	private function term_options( string $taxonomy, array $selected ): array {
		$terms   = $this->terms_of( $taxonomy );
		$listed  = array_map( static fn( \WP_Term $term ): int => (int) $term->term_id, $terms );
		$missing = array_values( array_diff( array_filter( $selected ), $listed ) );
		if ( array() === $missing ) {
			return $terms;
		}

		$extra = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'include'    => $missing,
			)
		);

		return is_array( $extra ) ? array_merge( $terms, $extra ) : $terms;
	}

	/**
	 * Tipo de control de una ruta.
	 *
	 * @param string $path Ruta.
	 * @return string
	 */
	private function kind( string $path ): string {
		if ( str_starts_with( $path, 'rules.include.' ) || str_starts_with( $path, 'rules.exclude.' ) ) {
			return 'terms';
		}

		$kinds = array(
			'rules.enabled'             => 'checkbox',
			'rules.post_types'          => 'post_types',
			'templates.caption'         => 'textarea',
			'templates.comment'         => 'textarea',
			'execution.comment_enabled' => 'checkbox',
			'templates.social_fallback' => 'fallback',
			'templates.utm'             => 'text',
			'templates.max_length'      => 'number',
		);

		return $kinds[ $path ] ?? 'text';
	}

	/**
	 * Etiqueta de una ruta.
	 *
	 * @param string $path Ruta.
	 * @return string
	 */
	private function label( string $path ): string {
		$taxonomies = $this->taxonomies();
		$keys       = explode( '.', $path );

		if ( 'terms' === $this->kind( $path ) ) {
			$taxonomy = $taxonomies[ $keys[2] ] ?? $keys[2];

			return 'include' === $keys[1]
				/* translators: %s: nombre de la taxonomía */
				? sprintf( __( 'Solo con estos términos: %s', 'voceador' ), $taxonomy )
				/* translators: %s: nombre de la taxonomía */
				: sprintf( __( 'Excluir términos: %s', 'voceador' ), $taxonomy );
		}

		$labels = array(
			'rules.enabled'             => __( 'Activo en las reglas', 'voceador' ),
			'rules.post_types'          => __( 'Tipos de contenido', 'voceador' ),
			'templates.caption'         => __( 'Plantilla del caption', 'voceador' ),
			'templates.comment'         => __( 'Plantilla del comentario', 'voceador' ),
			'execution.comment_enabled' => __( 'Publicar el comentario', 'voceador' ),
			'templates.social_fallback' => __( 'Respaldo del texto social', 'voceador' ),
			'templates.utm'             => __( 'UTM', 'voceador' ),
			'templates.max_length'      => __( 'Longitud máxima', 'voceador' ),
		);

		return $labels[ $path ] ?? $path;
	}

	/**
	 * Nombres de las fuentes del texto social.
	 *
	 * @return array<string, string>
	 */
	private function fallback_labels(): array {
		return array(
			'message' => __( 'Texto social del editor', 'voceador' ),
			'excerpt' => __( 'Extracto', 'voceador' ),
			'title'   => __( 'Título', 'voceador' ),
		);
	}

	/**
	 * Sanea el valor de una ruta.
	 *
	 * @param string $path Ruta.
	 * @param mixed  $raw  Valor recibido.
	 * @return mixed
	 */
	private function sanitize_path( string $path, mixed $raw ): mixed {
		switch ( $this->kind( $path ) ) {
			case 'checkbox':
				return ! empty( $raw );
			case 'textarea':
				return is_scalar( $raw ) ? sanitize_textarea_field( str_replace( array( "\r\n", "\r" ), "\n", (string) $raw ) ) : '';
			case 'number':
				return is_scalar( $raw ) ? absint( $raw ) : 0;
			case 'post_types':
				return $this->sanitize_post_types( $raw );
			case 'terms':
				return $this->sanitize_terms( explode( '.', $path )[2], $raw );
			case 'fallback':
				return $this->sanitize_fallback( $raw );
			default:
				return is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
		}
	}

	/**
	 * Tipos de contenido conocidos, sin repetir.
	 *
	 * @param mixed $raw Lista recibida.
	 * @return string[]
	 */
	private function sanitize_post_types( mixed $raw ): array {
		$allowed = array_keys( $this->post_types() );
		$types   = array_map( static fn( $type ) => is_scalar( $type ) ? sanitize_key( (string) $type ) : '', is_array( $raw ) ? $raw : array() );

		return array_values( array_unique( array_intersect( $types, $allowed ) ) );
	}

	/**
	 * Mapa taxonomía => ids, sin taxonomías desconocidas ni listas vacías.
	 *
	 * @param mixed $raw Mapa recibido.
	 * @return array<string, int[]>
	 */
	private function sanitize_term_map( mixed $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $taxonomy => $ids ) {
			$ids = $this->sanitize_terms( (string) $taxonomy, $ids );
			if ( $ids ) {
				$out[ (string) $taxonomy ] = $ids;
			}
		}

		return $out;
	}

	/**
	 * Ids de términos que existen en una taxonomía conocida.
	 *
	 * @param string $taxonomy Taxonomía.
	 * @param mixed  $raw      Lista recibida.
	 * @return int[]
	 */
	private function sanitize_terms( string $taxonomy, mixed $raw ): array {
		if ( ! isset( $this->taxonomies()[ $taxonomy ] ) ) {
			return array();
		}

		$ids = array();
		foreach ( is_array( $raw ) ? $raw : array() as $id ) {
			$id = is_scalar( $id ) ? absint( $id ) : 0;
			if ( $id > 0 && get_term( $id, $taxonomy ) instanceof \WP_Term ) {
				$ids[] = $id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Fuentes del texto social conocidas, en el orden recibido y sin repetir.
	 *
	 * @param mixed $raw Lista recibida.
	 * @return string[]
	 */
	private function sanitize_fallback( mixed $raw ): array {
		$sources = array();
		foreach ( is_array( $raw ) ? $raw : array() as $source ) {
			if ( is_string( $source ) && in_array( $source, self::FALLBACK_SOURCES, true ) && ! in_array( $source, $sources, true ) ) {
				$sources[] = $source;
			}
		}

		// Una cadena vacía dejaría {social_message} siempre en blanco: se usa la de siempre.
		return $sources ? $sources : self::FALLBACK_SOURCES;
	}

	/**
	 * Ajustes del canal sin las rutas que gestiona el formulario (base de la vista previa).
	 *
	 * @param array $settings Ajustes del canal.
	 * @return array
	 */
	private function without_form_paths( array $settings ): array {
		foreach ( $this->channel_paths() as $path ) {
			$settings = Settings::without_path( $settings, $path );
		}

		return $settings;
	}

	/**
	 * Valor de una ruta, o null.
	 *
	 * @param array  $tree Árbol.
	 * @param string $path Ruta.
	 * @return mixed
	 */
	private static function dig( array $tree, string $path ): mixed {
		$node = $tree;
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $node ) || ! array_key_exists( $key, $node ) ) {
				return null;
			}
			$node = $node[ $key ];
		}

		return $node;
	}

	/**
	 * Indica si la ruta existe en el árbol.
	 *
	 * @param array  $tree Árbol.
	 * @param string $path Ruta.
	 * @return bool
	 */
	private static function has_path( array $tree, string $path ): bool {
		$keys = explode( '.', $path );
		$last = array_pop( $keys );
		$node = array() === $keys ? $tree : self::dig( $tree, implode( '.', $keys ) );

		return is_array( $node ) && array_key_exists( $last, $node );
	}

	/**
	 * Fija el valor de una ruta, creando las ramas que falten.
	 *
	 * @param array  $tree  Árbol.
	 * @param string $path  Ruta.
	 * @param mixed  $value Valor.
	 * @return array
	 */
	private static function set_path( array $tree, string $path, mixed $value ): array {
		$keys = explode( '.', $path );
		$key  = array_shift( $keys );

		if ( array() === $keys ) {
			$tree[ $key ] = $value;
			return $tree;
		}

		$child        = isset( $tree[ $key ] ) && is_array( $tree[ $key ] ) ? $tree[ $key ] : array();
		$tree[ $key ] = self::set_path( $child, implode( '.', $keys ), $value );

		return $tree;
	}
}
