/**
 * Pantalla de Ajustes: "Heredar" por campo y vista previa con el formulario sin guardar.
 *
 * Sin paso de compilación: ES2017, DOM plano y globals de WordPress.
 * Todo el texto del servidor se inserta con textContent.
 *
 * @package Voceador
 */

( function ( wp, cfg, doc ) {
	'use strict';

	if ( ! wp || ! wp.apiFetch || ! wp.i18n ) {
		return;
	}

	const apiFetch = wp.apiFetch;
	const __ = wp.i18n.__;
	const sprintf = wp.i18n.sprintf;

	const config = cfg || {};
	const DEBOUNCE = config.debounce || 800;
	const BASE = config.channelBase && typeof config.channelBase === 'object' ? config.channelBase : {};

	const form = doc.getElementById( 'voceador-settings-form' );
	if ( ! form ) {
		return;
	}
	const select = doc.getElementById( 'voceador-preview-post' );
	const previewBox = doc.getElementById( 'voceador-settings-preview' );
	const errorBox = doc.getElementById( 'voceador-settings-error' );

	function node( tag, cls, text ) {
		const n = doc.createElement( tag );
		if ( cls ) {
			n.className = cls;
		}
		if ( undefined !== text && null !== text ) {
			n.textContent = text;
		}
		return n;
	}

	function fields() {
		return Array.from( form.querySelectorAll( '.voceador-field' ) );
	}

	function inheritBox( field ) {
		return field.querySelector( '.voceador-inherit input[type="checkbox"]' );
	}

	/**
	 * Controles de valor de un campo (todo menos la casilla "Heredar").
	 *
	 * @param {HTMLElement} field Fila del campo.
	 * @return {HTMLElement[]} Controles.
	 */
	function controls( field ) {
		return Array.from( field.querySelectorAll( 'input, select, textarea' ) )
			.filter( ( el ) => ! el.closest( '.voceador-inherit' ) );
	}

	function syncInherit( field ) {
		const box = inheritBox( field );
		if ( ! box ) {
			return;
		}
		controls( field ).forEach( ( el ) => {
			el.disabled = box.checked;
		} );
	}

	/**
	 * Valor de un campo según su tipo.
	 *
	 * @param {HTMLElement} field Fila del campo.
	 * @return {*} Valor con la forma del árbol de ajustes.
	 */
	function readField( field ) {
		const kind = field.getAttribute( 'data-kind' );
		const els = controls( field );

		switch ( kind ) {
			case 'checkbox':
				return !! ( els[ 0 ] && els[ 0 ].checked );
			case 'number': {
				const n = parseInt( els[ 0 ] ? els[ 0 ].value : '0', 10 );
				return isNaN( n ) || n < 0 ? 0 : n;
			}
			case 'post_types':
				return els.filter( ( el ) => el.checked ).map( ( el ) => el.value );
			case 'terms':
				return els[ 0 ]
					? Array.from( els[ 0 ].selectedOptions ).map( ( o ) => parseInt( o.value, 10 ) ).filter( ( id ) => id > 0 )
					: [];
			case 'fallback': {
				const out = [];
				els.forEach( ( el ) => {
					if ( el.value && out.indexOf( el.value ) === -1 ) {
						out.push( el.value );
					}
				} );
				return out;
			}
			default:
				return els[ 0 ] ? els[ 0 ].value : '';
		}
	}

	function setPath( tree, path, value ) {
		const keys = path.split( '.' );
		let cur = tree;
		keys.slice( 0, -1 ).forEach( ( key ) => {
			if ( ! cur[ key ] || typeof cur[ key ] !== 'object' || Array.isArray( cur[ key ] ) ) {
				cur[ key ] = {};
			}
			cur = cur[ key ];
		} );
		cur[ keys[ keys.length - 1 ] ] = value;
	}

	function clone( value ) {
		return value && typeof value === 'object' && ! Array.isArray( value ) ? JSON.parse( JSON.stringify( value ) ) : {};
	}

	/**
	 * Formulario como árboles parciales: general completo; por canal, sus ajustes ajenos
	 * al formulario más los campos sin "Heredar".
	 *
	 * @return {Object} { general, channels }.
	 */
	function collect() {
		const general = {};
		const channels = {};

		fields().forEach( ( field ) => {
			const scope = field.getAttribute( 'data-scope' );
			const path = field.getAttribute( 'data-path' );
			if ( 'general' === scope ) {
				setPath( general, path, readField( field ) );
				return;
			}
			if ( ! channels[ scope ] ) {
				channels[ scope ] = clone( BASE[ scope ] );
			}
			const box = inheritBox( field );
			if ( box && ! box.checked ) {
				setPath( channels[ scope ], path, readField( field ) );
			}
		} );

		return { general, channels };
	}

	function showError( message ) {
		if ( ! errorBox ) {
			return;
		}
		errorBox.querySelector( 'p' ).textContent = message || '';
		errorBox.hidden = ! message;
		// Las reglas de .notice pueden ganar a [hidden]: se oculta también en línea.
		errorBox.style.display = message ? '' : 'none';
	}

	function textBlock( text ) {
		const pre = node( 'pre', 'voceador-settings-preview__text', text );
		pre.style.whiteSpace = 'pre-wrap';
		return pre;
	}

	function renderPreview( list ) {
		previewBox.textContent = '';
		if ( ! list.length ) {
			previewBox.appendChild( node( 'p', '', __( 'No hay canales activos.', 'voceador' ) ) );
			return;
		}
		list.forEach( ( item ) => {
			const card = node( 'div', 'card voceador-settings-preview__channel' );
			card.appendChild( node( 'h3', '', item.alias ) );
			let state;
			if ( item.selected ) {
				state = __( 'Las reglas la publicarían en este canal.', 'voceador' );
			} else {
				state = __( 'Las reglas no la publicarían en este canal.', 'voceador' );
			}
			card.appendChild( node( 'p', 'description', state ) );

			card.appendChild( node( 'strong', '', __( 'Caption', 'voceador' ) ) );
			card.appendChild( textBlock( item.caption ) );
			card.appendChild( node( 'strong', '', __( 'Comentario', 'voceador' ) ) );
			if ( null === item.comment || undefined === item.comment ) {
				card.appendChild( node( 'p', 'description', __( 'Sin comentario.', 'voceador' ) ) );
			} else {
				card.appendChild( textBlock( item.comment ) );
			}
			if ( item.max_length > 0 ) {
				/* translators: %d: número de caracteres */
				card.appendChild( node( 'p', 'description', sprintf( __( 'Longitud máxima: %d caracteres.', 'voceador' ), item.max_length ) ) );
			}
			( item.warnings || [] ).forEach( ( warning ) => {
				const notice = node( 'div', 'notice notice-warning inline' );
				notice.appendChild( node( 'p', '', warning.message || warning.code ) );
				card.appendChild( notice );
			} );
			previewBox.appendChild( card );
		} );
	}

	let timer = null;
	let sequence = 0;

	function refresh() {
		const postId = select ? parseInt( select.value, 10 ) : 0;
		if ( ! previewBox || ! postId ) {
			if ( previewBox ) {
				previewBox.textContent = '';
			}
			showError( '' );
			return;
		}
		const current = ++sequence;
		previewBox.setAttribute( 'aria-busy', 'true' );
		apiFetch( {
			path: '/voceador/v1/posts/' + postId + '/preview',
			method: 'POST',
			data: { form: collect() },
		} ).then( ( response ) => {
			if ( current !== sequence ) {
				return;
			}
			previewBox.removeAttribute( 'aria-busy' );
			showError( '' );
			renderPreview( response && Array.isArray( response.channels ) ? response.channels : [] );
		}, ( error ) => {
			if ( current !== sequence ) {
				return;
			}
			previewBox.removeAttribute( 'aria-busy' );
			showError( error && error.message ? error.message : __( 'No se pudo calcular la vista previa.', 'voceador' ) );
		} );
	}

	function schedule() {
		clearTimeout( timer );
		timer = setTimeout( refresh, DEBOUNCE );
	}

	fields().forEach( syncInherit );

	form.addEventListener( 'change', ( event ) => {
		const field = event.target.closest( '.voceador-field' );
		if ( field && event.target.closest( '.voceador-inherit' ) ) {
			syncInherit( field );
		}
		schedule();
	} );
	form.addEventListener( 'input', schedule );

	if ( select ) {
		select.addEventListener( 'change', refresh );
	}
}( window.wp, window.voceadorSettings, document ) );
