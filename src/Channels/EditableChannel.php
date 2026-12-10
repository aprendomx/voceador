<?php
/**
 * Contrato de los canales que permiten corregir lo ya publicado.
 *
 * @package Voceador
 */

namespace Voceador\Channels;

/**
 * Un canal editable puede cambiar el texto de una publicación y de su comentario.
 */
interface EditableChannel {

	/**
	 * Corrige el texto de una publicación ya hecha.
	 *
	 * @param Channel $c         Canal.
	 * @param string  $remote_id Id de la publicación.
	 * @param string  $text      Texto nuevo.
	 * @return RemoteResult|\WP_Error
	 */
	public function update_text( Channel $c, string $remote_id, string $text ): RemoteResult|\WP_Error;

	/**
	 * Corrige el texto de un comentario ya hecho.
	 *
	 * @param Channel $c                 Canal.
	 * @param string  $remote_comment_id Id del comentario.
	 * @param string  $text              Texto nuevo.
	 * @return RemoteResult|\WP_Error
	 */
	public function update_comment( Channel $c, string $remote_comment_id, string $text ): RemoteResult|\WP_Error;
}
