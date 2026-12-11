<?php
/**
 * Doble mínimo de WP_CLI\Utils\format_items() para probar los comandos sin WP-CLI.
 *
 * @package Voceador
 */

namespace WP_CLI\Utils;

if ( ! function_exists( __NAMESPACE__ . '\format_items' ) ) {
	/**
	 * Registra la llamada en vez de pintar nada.
	 *
	 * @param string $format Formato.
	 * @param array  $items  Filas.
	 * @param array  $fields Columnas.
	 */
	function format_items( $format, $items, $fields ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $fields solo existe por la firma.
		$GLOBALS['voceador_format_items'] = array(
			'format' => $format,
			'items'  => $items,
		);
	}
}
