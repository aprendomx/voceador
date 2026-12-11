/**
 * Meta box "Redes" del editor clásico.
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
	const POST_ID = config.postId || 0;
	const TAXONOMIES = Array.isArray( config.taxonomies ) ? config.taxonomies : [];
	const POLL_INTERVAL = config.pollInterval || 10000;
	const POLL_MAX = config.pollMax || 300000;
	const DEBOUNCE = config.debounce || 800;

	const root = doc.getElementById( 'voceador-classic-box' );
	if ( ! root || ! POST_ID ) {
		return;
	}
	const previewBox = doc.getElementById( 'voceador-classic-preview' );
	const statusBox = doc.getElementById( 'voceador-classic-status' );

	const PUBLISHED_NOTE = __( 'La nota ya está publicada; los cambios aquí no publican en redes', 'voceador' );
	const SAVE_FIRST = __( 'Guarda la nota primero', 'voceador' );

	/**
	 * Crea un elemento con clase y texto.
	 *
	 * @param {string} tag  Etiqueta.
	 * @param {string} cls  Clase.
	 * @param {string} text Texto.
	 * @return {HTMLElement} Elemento.
	 */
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

	function errorMessage( error ) {
		if ( error && typeof error.message === 'string' && error.message ) {
			return error.message;
		}
		return __( 'No se pudo conectar con el servidor.', 'voceador' );
	}

	function statusLabel( status ) {
		const labels = {
			pending: __( 'Pendiente', 'voceador' ),
			running: __( 'Publicando…', 'voceador' ),
			rate_limited: __( 'En espera por el límite de Facebook', 'voceador' ),
			published: __( 'Publicado', 'voceador' ),
			failed: __( 'Falló', 'voceador' ),
			skipped: __( 'Omitido', 'voceador' ),
		};
		return labels[ status ] || status;
	}

	function commentLabel( status ) {
		const labels = {
			pending: __( 'Comentario pendiente', 'voceador' ),
			running: __( 'Publicando comentario…', 'voceador' ),
			done: __( 'Comentario publicado', 'voceador' ),
			failed: __( 'Comentario fallido', 'voceador' ),
			skipped: __( 'Comentario omitido', 'voceador' ),
		};
		return labels[ status ] || '';
	}

	/**
	 * Contenido del editor clásico como se guardará: TinyMCE activo si está en modo visual, si no
	 * el textarea.
	 *
	 * TinyMCE devuelve `<p>a.</p><p>b</p>` sin saltos; al guardar, WordPress le aplica removep()
	 * (párrafos separados por líneas en blanco). Sin ese paso, el extracto automático juntaría
	 * los párrafos ("a.b") y la vista previa no coincidiría con lo publicado.
	 *
	 * @return {string} Contenido.
	 */
	function readContent() {
		const mce = window.tinymce && window.tinymce.get ? window.tinymce.get( 'content' ) : null;
		if ( mce && ! mce.isHidden() ) {
			const html = mce.getContent();
			const autop = typeof mce.getParam !== 'function' || false !== mce.getParam( 'wpautop', true );
			if ( autop && wp.editor && typeof wp.editor.removep === 'function' ) {
				return wp.editor.removep( html );
			}
			return html;
		}
		const area = doc.getElementById( 'content' );
		return area ? area.value : '';
	}

	function readValue( id ) {
		const field = doc.getElementById( id );
		return field ? field.value : '';
	}

	/**
	 * Términos de taxonomías jerárquicas desde sus casillas. Las no jerárquicas
	 * (etiquetas) se escriben por nombre, no por id: se omiten y el servidor usa lo guardado.
	 *
	 * @return {Object} Términos por taxonomía.
	 */
	function readTerms() {
		const terms = {};
		TAXONOMIES.forEach( ( tax ) => {
			const list = doc.getElementById( tax.slug + 'checklist' );
			if ( ! list ) {
				return;
			}
			terms[ tax.slug ] = Array.from( list.querySelectorAll( 'input[type="checkbox"]:checked' ) )
				.map( ( input ) => parseInt( input.value, 10 ) )
				.filter( ( id ) => id > 0 );
		} );
		return terms;
	}

	const touchedField = doc.getElementById( 'voceador_channels_touched' );
	const manualNote = doc.getElementById( 'voceador-classic-manual' );
	const channelFieldset = root.querySelector( '.voceador-panel__channels' );
	// Selección manual ya guardada, tocada por el usuario o vuelta a las reglas.
	let touched = false;
	let reset = false;
	const savedManual = !! ( channelFieldset && '1' === channelFieldset.getAttribute( 'data-manual' ) );

	function isManual() {
		return ( savedManual || touched ) && ! reset;
	}

	function channelBoxes() {
		return Array.from( root.querySelectorAll( 'input.voceador-channel' ) );
	}

	function syncManualUi() {
		if ( manualNote ) {
			manualNote.hidden = ! isManual();
		}
		if ( touchedField ) {
			touchedField.value = touched ? '1' : '0';
		}
	}

	function readChannels() {
		return channelBoxes().filter( ( input ) => input.checked )
			.map( ( input ) => parseInt( input.value, 10 ) )
			.filter( ( id ) => id > 0 );
	}

	/* ---------- Cambios sin guardar ---------- */

	const contentArea = doc.getElementById( 'content' );
	const initialCore = {
		title: readValue( 'title' ),
		excerpt: readValue( 'excerpt' ),
		content: contentArea ? contentArea.value : '',
	};

	/**
	 * Valores de la meta box y de las taxonomías que se guardan con la nota.
	 *
	 * @return {string} Huella comparable.
	 */
	function metaSnapshot() {
		const skipBox = doc.getElementById( 'voceador_skip' );
		return JSON.stringify( {
			message: readValue( 'voceador_message' ),
			skip: !! ( skipBox && skipBox.checked ),
			terms: readTerms(),
			tags: Array.from( doc.querySelectorAll( 'textarea.the-tags' ) ).map( ( area ) => area.value ),
		} );
	}
	const initialMeta = metaSnapshot();

	/**
	 * Título, extracto o contenido cambiados desde que se cargó la página (el editor clásico
	 * recarga al guardar). Usa la comparación de autosave de WordPress si está disponible.
	 *
	 * @return {boolean} Hay cambios.
	 */
	function coreChanged() {
		if ( 'loading' === doc.readyState ) {
			// Nada ha cambiado aún, y autosave todavía no tiene su referencia inicial.
			return false;
		}
		try {
			if ( wp.autosave && wp.autosave.server && typeof wp.autosave.server.postChanged === 'function' ) {
				return !! wp.autosave.server.postChanged();
			}
		} catch ( e ) {
			// Sigue con la comparación propia.
		}
		const mce = window.tinymce && window.tinymce.get ? window.tinymce.get( 'content' ) : null;
		return readValue( 'title' ) !== initialCore.title ||
			readValue( 'excerpt' ) !== initialCore.excerpt ||
			!! ( mce && mce.isDirty() ) ||
			( contentArea ? contentArea.value : '' ) !== initialCore.content;
	}

	/**
	 * Hay cambios sin guardar: "Actualizar en Facebook" usaría lo guardado, no lo que se ve.
	 *
	 * @return {boolean} Hay cambios.
	 */
	function isDirty() {
		return touched || metaSnapshot() !== initialMeta || coreChanged();
	}

	/**
	 * "No publicar en redes" marcado en la casilla o guardado.
	 *
	 * @return {boolean} Marcado.
	 */
	function skipSet() {
		const skipBox = doc.getElementById( 'voceador_skip' );
		return !! ( skipBox && skipBox.checked ) || !! ( lastStatus && lastStatus.skip );
	}

	function readForm() {
		const skip = doc.getElementById( 'voceador_skip' );
		return {
			title: readValue( 'title' ),
			excerpt: readValue( 'excerpt' ),
			content: readContent(),
			message: readValue( 'voceador_message' ),
			skip: !! ( skip && skip.checked ),
			channels: isManual() ? readChannels() : [],
			post_type: readValue( 'post_type' ),
			terms: readTerms(),
		};
	}

	/* ---------- Vista previa ---------- */

	let previewSeq = 0;
	let lastSent = null;
	let previewTimer = 0;
	let previewData = null;

	function renderPreview( channels, error ) {
		previewBox.textContent = '';
		if ( error ) {
			previewBox.appendChild( node( 'p', 'voceador-panel__over', sprintf( /* translators: %s: mensaje de error. */ __( 'No se pudo cargar la vista previa: %s', 'voceador' ), error ) ) );
			return;
		}
		const checked = isManual() ? readChannels() : [];
		channels.forEach( ( ch ) => {
			// Con selección manual solo se previsualizan las marcadas; si no, las de las reglas.
			if ( checked.length ? checked.indexOf( ch.channel_id ) === -1 : ! ch.selected ) {
				return;
			}
			const box = node( 'div', 'voceador-panel__preview' );
			box.appendChild( node( 'p', 'voceador-panel__preview-title', sprintf( /* translators: %s: nombre del canal. */ __( 'Vista previa en %s', 'voceador' ), ch.alias ) ) );
			box.appendChild( node( 'div', 'voceador-panel__caption', ch.caption || '' ) );
			if ( null !== ch.comment && undefined !== ch.comment ) {
				box.appendChild( node( 'p', 'voceador-panel__preview-label', __( 'Comentario', 'voceador' ) ) );
				box.appendChild( node( 'div', 'voceador-panel__caption voceador-panel__caption--comment', ch.comment ) );
			}
			( ch.warnings || [] ).forEach( ( w ) => {
				box.appendChild( node( 'p', 'voceador-panel__warning voceador-panel__warning--' + w.code, w.message || w.code ) );
			} );
			if ( ch.max_length > 0 && Array.from( readValue( 'voceador_message' ) ).length > ch.max_length ) {
				box.appendChild( node( 'p', 'voceador-panel__over', sprintf( /* translators: 1: nombre del canal, 2: máximo de caracteres. */ __( 'Supera el máximo de %2$d caracteres de %1$s.', 'voceador' ), ch.alias, ch.max_length ) ) );
			}
			previewBox.appendChild( box );
		} );
	}

	function requestPreview() {
		refreshStatusUi();
		const data = readForm();
		const key = JSON.stringify( data );
		if ( key === lastSent ) {
			return;
		}
		lastSent = key;
		const seq = ++previewSeq;
		apiFetch( { path: '/voceador/v1/posts/' + POST_ID + '/preview', method: 'POST', data: data } )
			.then( ( res ) => {
				if ( seq === previewSeq ) {
					previewData = res && Array.isArray( res.channels ) ? res.channels : [];
					if ( ! isManual() ) {
						// Siguiendo las reglas: las casillas reflejan lo que ellas eligen.
						channelBoxes().forEach( ( input ) => {
							const ch = previewData.find( ( c ) => String( c.channel_id ) === input.value );
							if ( ch ) {
								input.checked = !! ch.selected;
							}
						} );
					}
					renderPreview( previewData, '' );
				}
			} )
			.catch( ( error ) => {
				if ( seq === previewSeq ) {
					// Permite reintentar con los mismos valores.
					lastSent = null;
					renderPreview( [], errorMessage( error ) );
				}
			} );
	}

	function schedulePreview() {
		clearTimeout( previewTimer );
		previewTimer = setTimeout( requestPreview, DEBOUNCE );
	}

	/* ---------- Estado y acciones ---------- */

	let pollTimer = 0;
	let pollStart = Date.now();
	let lastStatus = null;
	let statusError = '';
	let actionError = '';
	let busy = 0;
	let lastUiKey = '';

	// Aviso de nota publicada sin pasar por redes, arriba de la meta box.
	const publishedNote = node( 'p', 'voceador-panel__locked', PUBLISHED_NOTE );
	publishedNote.hidden = true;
	root.insertBefore( publishedNote, root.firstChild );

	// Aviso del bloqueo que pinta el servidor: cambia de "en cola" a "publicada" con el estado.
	const lockedNote = document.getElementById( 'voceador-classic-locked' );

	function uiKey( dirty ) {
		return ( dirty ? '1' : '0' ) + ( skipSet() ? '1' : '0' );
	}

	/**
	 * Vuelve a pintar el estado si cambian los cambios sin guardar o "No publicar".
	 */
	function refreshStatusUi() {
		if ( uiKey( isDirty() ) !== lastUiKey ) {
			renderStatus();
		}
	}

	function renderStatus() {
		statusBox.textContent = '';
		const dirty = isDirty();
		lastUiKey = uiKey( dirty );
		const jobs = lastStatus && Array.isArray( lastStatus.jobs ) ? lastStatus.jobs : [];
		// Publicada sin pasar por redes (antes de Voceador, o con "No publicar"): nada aquí la publica.
		publishedNote.hidden = ! ( lastStatus && lastStatus.published && ! lastStatus.locked && ! jobs.length );
		if ( lockedNote && lastStatus && lastStatus.locked_note ) {
			lockedNote.textContent = lastStatus.locked_note;
		}
		if ( ! jobs.length && ! statusError && ! actionError ) {
			return;
		}
		const skip = skipSet();
		const wrap = node( 'div', 'voceador-panel__status' );
		wrap.appendChild( node( 'p', 'voceador-panel__preview-title', __( 'Estado', 'voceador' ) ) );
		if ( statusError ) {
			wrap.appendChild( node( 'p', 'voceador-panel__job-error', sprintf( /* translators: %s: mensaje de error. */ __( 'No se pudo consultar el estado: %s', 'voceador' ), statusError ) ) );
		}
		if ( actionError ) {
			wrap.appendChild( node( 'p', 'voceador-panel__job-error', actionError ) );
		}
		jobs.forEach( ( job ) => {
			const box = node( 'div', 'voceador-panel__job voceador-panel__job--' + job.status );
			const head = node( 'p', 'voceador-panel__job-head' );
			head.appendChild( node( 'strong', '', job.alias || sprintf( /* translators: %d: id del canal. */ __( 'Canal %d', 'voceador' ), job.channel_id ) ) );
			head.appendChild( doc.createTextNode( ' — ' + statusLabel( job.status ) ) );
			box.appendChild( head );
			if ( job.remote_url && /^https?:\/\//i.test( job.remote_url ) ) {
				const p = node( 'p' );
				const a = node( 'a', '', __( 'Ver en Facebook', 'voceador' ) );
				a.href = job.remote_url;
				a.target = '_blank';
				a.rel = 'noopener noreferrer';
				p.appendChild( a );
				box.appendChild( p );
			}
			if ( commentLabel( job.comment_status ) ) {
				box.appendChild( node( 'p', 'voceador-panel__job-comment', commentLabel( job.comment_status ) ) );
			}
			if ( job.error_message ) {
				box.appendChild( node( 'p', 'voceador-panel__job-error', job.error_message ) );
			}
			if ( job.remote_edited_at ) {
				box.appendChild( node( 'p', 'voceador-panel__job-edited', sprintf( /* translators: %s: fecha (UTC). */ __( 'Última actualización en Facebook: %s (UTC)', 'voceador' ), job.remote_edited_at ) ) );
			}
			const actions = node( 'p', 'voceador-panel__actions' );
			[
				// Con "No publicar" marcado, un reintento publicaría como manual: no se ofrece.
				[ job.can_retry && ! skip, 'retry', __( 'Reintentar', 'voceador' ) ],
				[ job.can_retry_comment, 'retry-comment', __( 'Reintentar comentario', 'voceador' ) ],
				[ job.can_update, 'update', __( 'Actualizar en Facebook', 'voceador' ) ],
			].forEach( ( def ) => {
				if ( ! def[ 0 ] ) {
					return;
				}
				const button = node( 'button', 'button', def[ 2 ] );
				button.type = 'button';
				button.disabled = busy === job.channel_id || ( 'update' === def[ 1 ] && dirty );
				button.addEventListener( 'click', () => runAction( job, def[ 1 ] ) );
				actions.appendChild( button );
				actions.appendChild( doc.createTextNode( ' ' ) );
			} );
			box.appendChild( actions );
			if ( job.can_update && dirty ) {
				box.appendChild( node( 'p', 'voceador-panel__hint', SAVE_FIRST ) );
			}
			wrap.appendChild( box );
		} );
		statusBox.appendChild( wrap );
	}

	function schedulePoll() {
		clearTimeout( pollTimer );
		const waiting = lastStatus && lastStatus.pending;
		if ( ! waiting || Date.now() - pollStart >= POLL_MAX ) {
			return;
		}
		pollTimer = setTimeout( fetchStatus, POLL_INTERVAL );
	}

	function applyStatus( res ) {
		if ( res && Array.isArray( res.jobs ) ) {
			lastStatus = res;
			statusError = '';
		}
		renderStatus();
		schedulePoll();
	}

	function fetchStatus() {
		return apiFetch( { path: '/voceador/v1/posts/' + POST_ID + '/status' } )
			.then( applyStatus )
			.catch( ( error ) => {
				statusError = errorMessage( error );
				renderStatus();
				// Sigue consultando aunque esta petición haya fallado.
				schedulePoll();
			} );
	}

	function runAction( job, action ) {
		if ( ( 'update' === action && isDirty() ) || ( 'retry' === action && skipSet() ) ) {
			renderStatus();
			return;
		}
		if ( 'update' === action ) {
			const ch = ( previewData || [] ).find( ( c ) => c.channel_id === job.channel_id );
			let text = sprintf( /* translators: %s: nombre del canal. */ __( '¿Actualizar en Facebook el texto publicado en %s con los valores actuales de la nota?', 'voceador' ), job.alias );
			if ( ch ) {
				text += '\n\n' + ch.caption;
				if ( ch.comment ) {
					text += '\n\n' + __( 'Comentario:', 'voceador' ) + '\n' + ch.comment;
				}
			}
			// eslint-disable-next-line no-alert
			if ( ! window.confirm( text ) ) {
				return;
			}
		}
		busy = job.channel_id;
		actionError = '';
		renderStatus();
		apiFetch( { path: '/voceador/v1/posts/' + POST_ID + '/channels/' + job.channel_id + '/' + action, method: 'POST' } )
			.then( ( res ) => {
				pollStart = Date.now();
				busy = 0;
				applyStatus( res );
				// Tras una edición el estado no queda pendiente: se consulta de nuevo en un rato.
				if ( 'update' === action && lastStatus ) {
					lastStatus.pending = true;
					schedulePoll();
				}
			} )
			.catch( ( error ) => {
				busy = 0;
				actionError = errorMessage( error );
				renderStatus();
			} );
	}

	/* ---------- Eventos ---------- */

	const watched = [ 'title', 'excerpt', 'content', 'voceador_message', 'voceador_skip' ];
	watched.forEach( ( id ) => {
		const field = doc.getElementById( id );
		if ( field ) {
			field.addEventListener( 'input', schedulePreview );
			field.addEventListener( 'change', schedulePreview );
		}
	} );
	root.addEventListener( 'change', ( event ) => {
		if ( event.target && event.target.classList && event.target.classList.contains( 'voceador-channel' ) ) {
			touched = true;
			reset = false;
			channelBoxes().forEach( ( input ) => input.setAttribute( 'name', 'voceador_channels[]' ) );
			syncManualUi();
		}
		schedulePreview();
	} );
	const resetButton = doc.getElementById( 'voceador-classic-reset' );
	if ( resetButton ) {
		resetButton.addEventListener( 'click', () => {
			// La siguiente grabación guarda [] (sin casillas enviadas) y se siguen las reglas.
			touched = true;
			reset = true;
			channelBoxes().forEach( ( input ) => {
				input.checked = false;
				input.removeAttribute( 'name' );
			} );
			syncManualUi();
			lastSent = null;
			requestPreview();
		} );
	}
	TAXONOMIES.forEach( ( tax ) => {
		const list = doc.getElementById( tax.slug + 'checklist' );
		if ( list ) {
			list.addEventListener( 'change', schedulePreview );
		}
	} );

	// TinyMCE (modo visual): se engancha cuando el editor existe o cuando se inicializa.
	function bindTinyMce( editor ) {
		if ( editor && editor.id === 'content' && ! editor.voceadorBound ) {
			editor.voceadorBound = true;
			editor.on( 'input keyup change', schedulePreview );
		}
	}
	if ( window.tinymce ) {
		if ( window.tinymce.get ) {
			bindTinyMce( window.tinymce.get( 'content' ) );
		}
		if ( window.tinymce.on ) {
			window.tinymce.on( 'AddEditor', ( event ) => bindTinyMce( event.editor ) );
		}
	}

	requestPreview();
	fetchStatus();
}( window.wp, window.voceadorEditor, document ) );
