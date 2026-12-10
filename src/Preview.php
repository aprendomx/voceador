<?php
/**
 * Vista previa del texto final por canal.
 *
 * @package Voceador
 */

namespace Voceador;

use Voceador\Channels\Channel;
use Voceador\Channels\ChannelRegistry;

/**
 * Calcula, para cada canal activo, el caption y el comentario que se publicarían y sus avisos.
 *
 * Usa las mismas plantillas y decisiones que {@see Publisher}: lo que muestra es lo que se
 * publica, carácter por carácter.
 */
final class Preview {

	/**
	 * Constructor.
	 *
	 * @param Settings          $settings Ajustes.
	 * @param ChannelRepository $channels Canales.
	 * @param ChannelRegistry   $registry Adaptadores (preparan la imagen igual que al publicar).
	 */
	public function __construct(
		private Settings $settings,
		private ChannelRepository $channels,
		private ChannelRegistry $registry
	) {}

	/**
	 * Vista previa de un post en cada canal activo.
	 *
	 * @param \WP_Post    $post Post.
	 * @param PostContext $ctx  Valores sin guardar del editor.
	 * @param array       $form Valores sin guardar de Ajustes: `general` (árbol de ajustes del
	 *                          sitio) y `channels` (id de canal => ajustes propios). No se guarda nada.
	 * @return list<array{channel_id:int, alias:string, selected:bool, automatic:bool, caption:string, comment:?string, max_length:int, warnings:list<array{code:string, message:string}>}>
	 */
	public function for_post( \WP_Post $post, PostContext $ctx, array $form = array() ): array {
		$general  = isset( $form['general'] ) && is_array( $form['general'] ) ? $form['general'] : array();
		$channels = isset( $form['channels'] ) && is_array( $form['channels'] ) ? array_filter( $form['channels'], 'is_array' ) : array();

		$settings  = array() !== $general ? $this->settings->with_site_overrides( $general ) : $this->settings;
		$rules     = new Rules( $this->channels, $settings, $channels );
		$templates = new Templates( $settings );

		$published = 'publish' === $post->post_status;
		if ( ! $published ) {
			$ctx = $this->simulate_publication( $post, $ctx );
		}

		$selected  = self::ids( $rules->channels_for( $post, $ctx ) );
		$automatic = self::ids( $rules->automatic_for( $post, $ctx ) );

		$out = array();
		foreach ( $rules->active() as $channel ) {
			$max      = (int) $settings->get( 'templates.max_length', $channel->settings );
			$warnings = array();

			$caption   = $templates->caption( $channel, $post, $ctx );
			$truncated = $max > 0 && $templates->was_truncated( $channel, $templates->raw_caption( $channel, $post, $ctx ) );

			$comment = null;
			$skip    = Publisher::comment_skip_reason( $channel, $settings );
			if ( null === $skip ) {
				$comment   = $templates->comment( $channel, $post, $ctx );
				$truncated = $truncated || ( $max > 0 && $templates->was_truncated( $channel, $templates->raw_comment( $channel, $post, $ctx ) ) );
			}

			if ( $truncated ) {
				$warnings[] = self::warning( 'truncated' );
			}
			if ( null !== $skip ) {
				$warnings[] = self::warning( $skip );
			}
			$media = $this->registry->has( $channel->type ) ? $this->registry->adapter( $channel->type )->prepare_media( $channel, $post ) : null;
			if ( is_wp_error( $media ) ) {
				// La publicación fallaría aquí: se muestra el mismo error.
				$warnings[] = array(
					'code'    => 'media_error',
					'message' => $media->get_error_message(),
				);
			} elseif ( null !== $media && Publisher::skips_for_media( $media, $channel, $settings ) ) {
				$warnings[] = self::warning( 'no_image_skip' );
			}
			if ( ! $published ) {
				$warnings[] = self::warning( 'provisional_link' );
			}

			$out[] = array(
				'channel_id' => $channel->id,
				'alias'      => $channel->alias,
				'selected'   => in_array( $channel->id, $selected, true ),
				'automatic'  => in_array( $channel->id, $automatic, true ),
				'caption'    => $caption,
				'comment'    => $comment,
				'max_length' => $max,
				'warnings'   => $warnings,
			);
		}//end foreach

		return $out;
	}

	/**
	 * Contexto con lo que tendrá el post al publicarse: permalink final y fecha.
	 *
	 * Los valores que ya trae el contexto se respetan.
	 *
	 * @param \WP_Post    $post Post sin publicar.
	 * @param PostContext $ctx  Contexto.
	 * @return PostContext
	 */
	private function simulate_publication( \WP_Post $post, PostContext $ctx ): PostContext {
		$data = array();

		if ( null === $ctx->permalink ) {
			if ( ! function_exists( 'get_sample_permalink' ) ) {
				require_once ABSPATH . 'wp-admin/includes/post.php';
			}

			$title = null !== $ctx->title ? $ctx->title : $post->post_title;
			$slug  = '' !== $post->post_name ? $post->post_name : sanitize_title( $title );

			list( $template, $name ) = get_sample_permalink( $post->ID, $title, $slug );
			$data['permalink']       = str_replace( array( '%postname%', '%pagename%' ), (string) $name, (string) $template );
		}

		if ( null === $ctx->date ) {
			// Fecha programada o elegida a mano; si no, la nota saldrá con la fecha de "ahora".
			$explicit     = 'future' === $post->post_status || '0000-00-00 00:00:00' !== $post->post_date_gmt;
			$data['date'] = $explicit ? $post->post_date : current_time( 'mysql' );
		}

		return $ctx->with( $data );
	}

	/**
	 * Aviso con su código estable y su texto traducido.
	 *
	 * @param string $code Código.
	 * @return array{code:string, message:string}
	 */
	private static function warning( string $code ): array {
		$messages = array(
			'truncated'                  => __( 'El texto supera el límite de caracteres del canal y se recortará.', 'voceador' ),
			'comment_missing_permission' => __( 'El comentario se omitirá: el canal no tiene el permiso pages_manage_engagement.', 'voceador' ),
			'no_image_skip'              => __( 'La nota no tiene imagen destacada y no se publicará en este canal.', 'voceador' ),
			'comment_disabled'           => __( 'El comentario está desactivado para este canal.', 'voceador' ),
			'provisional_link'           => __( 'El enlace es provisional: puede cambiar al publicar.', 'voceador' ),
		);

		return array(
			'code'    => $code,
			'message' => $messages[ $code ] ?? '',
		);
	}

	/**
	 * Ids de una lista de canales.
	 *
	 * @param Channel[] $channels Canales.
	 * @return int[]
	 */
	private static function ids( array $channels ): array {
		return array_map( static fn( Channel $c ) => $c->id, $channels );
	}
}
