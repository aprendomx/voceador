<?php
/**
 * Mensajes de las pantallas de administración, por id.
 *
 * Las redirecciones llevan solo un id conocido (nunca texto libre), así que una URL
 * armada a mano no puede mostrar contenido arbitrario en el panel. Si un mensaje
 * necesita un detalle dinámico (p. ej. el error de Graph), se guarda unos segundos
 * en un transient por usuario y se muestra una sola vez, escapado.
 *
 * @package Voceador
 */

namespace Voceador\Admin;

/**
 * Mapa id → texto traducible y utilidades para la redirección y el pintado.
 */
final class Messages {

	/**
	 * Segundos que vive el detalle dinámico de un mensaje.
	 */
	private const DETAIL_TTL = 60;

	/**
	 * Texto traducible de un id, o null si el id no existe.
	 *
	 * @param string $id Id del mensaje.
	 * @return string|null
	 */
	public static function text( string $id ): ?string {
		$map = array(
			'settings_saved'    => __( 'Ajustes guardados.', 'voceador' ),
			'credentials_saved' => __( 'Credenciales guardadas.', 'voceador' ),
			'check_ok'          => __( 'El token sigue siendo válido.', 'voceador' ),
			'check_paused'      => __( 'El token ya no sirve: el canal quedó pausado.', 'voceador' ),
			'disconnected'      => __( 'Canal desconectado.', 'voceador' ),
			'dismissed'         => __( 'Aviso descartado.', 'voceador' ),
			'channel_missing'   => __( 'Ese canal ya no existe.', 'voceador' ),
			'unknown_action'    => __( 'Acción desconocida.', 'voceador' ),
			'app_not_set'       => __( 'Configura primero el App ID y el App Secret.', 'voceador' ),
			'state_expired'     => __( 'La conexión caducó o no se pudo verificar. Inténtalo otra vez.', 'voceador' ),
			'oauth_denied'      => __( 'Facebook no autorizó la conexión.', 'voceador' ),
			'no_code'           => __( 'Facebook no devolvió el código de autorización.', 'voceador' ),
			'no_pages'          => __( 'Tu cuenta no administra ninguna Página. Si las Páginas están en un Business Manager, activa esa casilla y vuelve a conectar.', 'voceador' ),
			'choose_pages'      => __( 'Elige las Páginas que quieres conectar.', 'voceador' ),
			'no_selection'      => __( 'No marcaste ninguna Página.', 'voceador' ),
			'connected'         => __( 'Listo: las Páginas elegidas quedaron conectadas.', 'voceador' ),
			'connect_failed'    => __( 'No se pudieron conectar algunas Páginas.', 'voceador' ),
			'oauth_failed'      => __( 'La conexión con Facebook falló.', 'voceador' ),
		);

		return $map[ $id ] ?? null;
	}

	/**
	 * Añade a una URL el id del mensaje.
	 *
	 * @param string $base URL base.
	 * @param string $id   Id del mensaje.
	 * @param string $type 'success' (voceador_msg) o 'error' (voceador_error).
	 * @return string
	 */
	public static function url( string $base, string $id, string $type = 'success' ): string {
		return add_query_arg( 'error' === $type ? 'voceador_error' : 'voceador_msg', $id, $base );
	}

	/**
	 * Guarda el detalle dinámico del mensaje `$id` del usuario actual.
	 *
	 * @param string $id     Id del mensaje al que acompaña.
	 * @param string $detail Detalle (se escapa al pintarlo).
	 */
	public static function remember_detail( string $id, string $detail ): void {
		if ( '' === $detail ) {
			return;
		}

		set_transient(
			self::detail_key(),
			array(
				'id'     => $id,
				'detail' => $detail,
			),
			self::DETAIL_TTL
		);
	}

	/**
	 * Pinta los avisos de la URL: solo ids conocidos, y el detalle una única vez.
	 */
	public static function render_notices(): void {
		// Ids propios tras una redirección; el nonce lo validó quien ejecutó la acción.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$success = isset( $_GET['voceador_msg'] ) ? sanitize_key( wp_unslash( $_GET['voceador_msg'] ) ) : '';
		$error   = isset( $_GET['voceador_error'] ) ? sanitize_key( wp_unslash( $_GET['voceador_error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$stored = array();
		if ( '' !== $success || '' !== $error ) {
			$stored = (array) get_transient( self::detail_key() );
			delete_transient( self::detail_key() );
		}

		foreach ( array(
			'success' => $success,
			'error'   => $error,
		) as $type => $id ) {
			$text = '' === $id ? null : self::text( $id );
			if ( null === $text ) {
				continue;
			}

			// El detalle solo acompaña al mensaje para el que se guardó.
			if ( ( $stored['id'] ?? null ) === $id && '' !== (string) ( $stored['detail'] ?? '' ) ) {
				$text .= ' ' . $stored['detail'];
			}

			echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
		}
	}

	/**
	 * Clave del transient del detalle, por usuario.
	 *
	 * @return string
	 */
	private static function detail_key(): string {
		return 'voceador_notice_' . get_current_user_id();
	}
}
