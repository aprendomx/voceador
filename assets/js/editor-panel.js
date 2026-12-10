/**
 * Panel "Redes" del editor de bloques.
 *
 * Sin paso de compilación: ES2017 y globals de WordPress.
 *
 * @package Voceador
 */

( function ( wp, cfg ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.element || ! wp.data || ! wp.components || ! wp.apiFetch || ! wp.i18n ) {
		return;
	}

	const Panel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	if ( ! Panel ) {
		return;
	}

	const el = wp.element.createElement;
	const Fragment = wp.element.Fragment;
	const useState = wp.element.useState;
	const useEffect = wp.element.useEffect;
	const useRef = wp.element.useRef;
	const useCallback = wp.element.useCallback;
	const useSelect = wp.data.useSelect;
	const useDispatch = wp.data.useDispatch;
	const apiFetch = wp.apiFetch;
	const __ = wp.i18n.__;
	const sprintf = wp.i18n.sprintf;
	const C = wp.components;

	const META_MESSAGE = '_voceador_message_fb';
	const META_SKIP = '_voceador_skip';
	const META_CHANNELS = '_voceador_channels';

	const config = cfg || {};
	const TAXONOMIES = Array.isArray( config.taxonomies ) ? config.taxonomies : [];
	const POLL_INTERVAL = config.pollInterval || 10000;
	const POLL_MAX = config.pollMax || 300000;
	const DEBOUNCE = config.debounce || 800;

	const LOCKED_NOTE = __( 'Ya se publicó en redes; los cambios aquí no se vuelven a publicar', 'voceador' );
	const PUBLISHED_NOTE = __( 'La nota ya está publicada; los cambios aquí no publican en redes', 'voceador' );
	const SAVE_FIRST = __( 'Guarda la nota primero', 'voceador' );

	/**
	 * Longitud en caracteres (puntos de código), como mb_strlen.
	 *
	 * @param {string} text Texto.
	 * @return {number} Longitud.
	 */
	function length( text ) {
		return Array.from( text || '' ).length;
	}

	/**
	 * Mensaje legible de un error de apiFetch.
	 *
	 * @param {*} error Error.
	 * @return {string} Mensaje.
	 */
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

	function toIds( list ) {
		if ( ! Array.isArray( list ) ) {
			return [];
		}
		return list.map( Number ).filter( ( id ) => id > 0 );
	}

	/**
	 * Valores del editor que afectan a la vista previa y al estado.
	 */
	function useEditorValues() {
		return useSelect( ( select ) => {
			const editor = select( 'core/editor' );
			const terms = {};
			TAXONOMIES.forEach( ( tax ) => {
				const ids = editor.getEditedPostAttribute( tax.restBase );
				if ( Array.isArray( ids ) ) {
					terms[ tax.slug ] = toIds( ids );
				}
			} );
			return {
				postId: editor.getCurrentPostId() || config.postId || 0,
				postType: editor.getCurrentPostType(),
				title: editor.getEditedPostAttribute( 'title' ) || '',
				excerpt: editor.getEditedPostAttribute( 'excerpt' ) || '',
				blocks: editor.getEditorBlocks(),
				meta: editor.getEditedPostAttribute( 'meta' ),
				// Cadena para que useSelect compare por valor.
				termsKey: JSON.stringify( terms ),
				isSaving: editor.isSavingPost() && ! editor.isAutosavingPost(),
				// "Actualizar en Facebook" usa lo guardado: con cambios sin guardar se desactiva.
				isDirty: editor.isEditedPostDirty(),
			};
		}, [] );
	}

	function Warnings( props ) {
		if ( ! props.warnings || ! props.warnings.length ) {
			return null;
		}
		return el(
			'ul',
			{ className: 'voceador-panel__warnings' },
			props.warnings.map( ( w, i ) => el( 'li', { key: w.code + i, className: 'voceador-panel__warning voceador-panel__warning--' + w.code }, w.message || w.code ) )
		);
	}

	function ChannelPreview( props ) {
		const ch = props.channel;
		return el(
			'div',
			{ className: 'voceador-panel__preview' },
			el( 'p', { className: 'voceador-panel__preview-title' }, sprintf( /* translators: %s: nombre del canal. */ __( 'Vista previa en %s', 'voceador' ), ch.alias ) ),
			el( 'div', { className: 'voceador-panel__caption' }, ch.caption || '' ),
			null !== ch.comment && undefined !== ch.comment
				? el(
					Fragment,
					null,
					el( 'p', { className: 'voceador-panel__preview-label' }, __( 'Comentario', 'voceador' ) ),
					el( 'div', { className: 'voceador-panel__caption voceador-panel__caption--comment' }, ch.comment )
				)
				: null,
			el( Warnings, { warnings: ch.warnings } )
		);
	}

	function JobStatus( props ) {
		const job = props.job;
		const busy = props.busy;
		const dirty = props.dirty;
		const comment = commentLabel( job.comment_status );
		// Con "No publicar" marcado (guardado o no), un reintento publicaría como manual.
		const canRetry = job.can_retry && ! props.skip;

		return el(
			'div',
			{ className: 'voceador-panel__job voceador-panel__job--' + job.status },
			el(
				'p',
				{ className: 'voceador-panel__job-head' },
				el( 'strong', null, job.alias || sprintf( /* translators: %d: id del canal. */ __( 'Canal %d', 'voceador' ), job.channel_id ) ),
				' — ',
				statusLabel( job.status )
			),
			/^https?:\/\//i.test( job.remote_url || '' ) ? el( 'p', null, el( C.ExternalLink, { href: job.remote_url }, __( 'Ver en Facebook', 'voceador' ) ) ) : null,
			comment ? el( 'p', { className: 'voceador-panel__job-comment' }, comment ) : null,
			job.error_message ? el( 'p', { className: 'voceador-panel__job-error' }, job.error_message ) : null,
			job.remote_edited_at
				? el( 'p', { className: 'voceador-panel__job-edited' }, sprintf( /* translators: %s: fecha (UTC). */ __( 'Última actualización en Facebook: %s (UTC)', 'voceador' ), job.remote_edited_at ) )
				: null,
			el(
				'div',
				{ className: 'voceador-panel__actions' },
				canRetry ? el( C.Button, { variant: 'secondary', isBusy: busy, disabled: busy, onClick: () => props.onAction( job, 'retry' ) }, __( 'Reintentar', 'voceador' ) ) : null,
				job.can_retry_comment ? el( C.Button, { variant: 'secondary', isBusy: busy, disabled: busy, onClick: () => props.onAction( job, 'retry-comment' ) }, __( 'Reintentar comentario', 'voceador' ) ) : null,
				job.can_update ? el( C.Button, { variant: 'secondary', isBusy: busy, disabled: busy || dirty, onClick: () => props.onAction( job, 'update' ) }, __( 'Actualizar en Facebook', 'voceador' ) ) : null
			),
			job.can_update && dirty ? el( 'p', { className: 'voceador-panel__hint' }, SAVE_FIRST ) : null
		);
	}

	function RedesPanel() {
		const values = useEditorValues();
		const editPost = useDispatch( 'core/editor' ).editPost;

		const meta = values.meta || {};
		const message = typeof meta[ META_MESSAGE ] === 'string' ? meta[ META_MESSAGE ] : '';
		const skip = !! meta[ META_SKIP ];
		const manual = toIds( meta[ META_CHANNELS ] );
		const manualKey = manual.join( ',' );

		const [ preview, setPreview ] = useState( null );
		const [ previewError, setPreviewError ] = useState( '' );
		const [ status, setStatus ] = useState( null );
		const [ statusError, setStatusError ] = useState( '' );
		const [ actionError, setActionError ] = useState( '' );
		const [ busy, setBusy ] = useState( 0 );
		const [ pollStart, setPollStart ] = useState( 0 );
		const [ awaiting, setAwaiting ] = useState( {} );
		const [ previewTick, setPreviewTick ] = useState( 0 );

		const [ pollTick, setPollTick ] = useState( 0 );

		const mounted = useRef( false );
		const previewSeq = useRef( 0 );
		const lastSent = useRef( null );
		const wasSaving = useRef( false );

		// StrictMode monta, desmonta y vuelve a montar: se marca en cada montaje.
		useEffect( () => {
			mounted.current = true;
			return () => {
				mounted.current = false;
			};
		}, [] );

		// Vista previa con retraso tras dejar de escribir.
		useEffect( () => {
			if ( ! values.postId ) {
				return undefined;
			}
			const timer = setTimeout( () => {
				let content = '';
				try {
					content = wp.data.select( 'core/editor' ).getEditedPostContent() || '';
				} catch ( e ) {
					content = '';
				}
				const data = {
					title: values.title,
					excerpt: values.excerpt,
					content: content,
					message: message,
					skip: skip,
					channels: manual,
					post_type: values.postType,
					terms: JSON.parse( values.termsKey ),
				};
				const key = JSON.stringify( data );
				if ( key === lastSent.current ) {
					return;
				}
				lastSent.current = key;
				const seq = ++previewSeq.current;
				apiFetch( { path: '/voceador/v1/posts/' + values.postId + '/preview', method: 'POST', data: data } )
					.then( ( res ) => {
						if ( mounted.current && seq === previewSeq.current ) {
							setPreview( res && Array.isArray( res.channels ) ? res.channels : [] );
							setPreviewError( '' );
						}
					} )
					.catch( ( error ) => {
						if ( mounted.current && seq === previewSeq.current ) {
							// Permite reintentar con los mismos valores.
							lastSent.current = null;
							setPreviewError( errorMessage( error ) );
						}
					} );
			}, DEBOUNCE );
			return () => clearTimeout( timer );
		}, [ values.postId, values.title, values.excerpt, values.blocks, values.postType, values.termsKey, message, skip, manualKey, previewTick ] );

		const applyStatus = useCallback( ( res ) => {
			if ( ! mounted.current ) {
				return;
			}
			// Cada respuesta (buena o mala) permite programar la siguiente consulta.
			setPollTick( ( t ) => t + 1 );
			if ( ! res || ! Array.isArray( res.jobs ) ) {
				setStatusError( __( 'Respuesta inesperada del servidor.', 'voceador' ) );
				return;
			}
			setStatus( res );
			setStatusError( '' );
			setAwaiting( ( prev ) => {
				const next = {};
				Object.keys( prev ).forEach( ( cid ) => {
					const job = res.jobs.find( ( j ) => String( j.channel_id ) === cid );
					if ( job && job.remote_edited_at === prev[ cid ].edited && job.error_message === prev[ cid ].error ) {
						next[ cid ] = prev[ cid ];
					}
				} );
				return next;
			} );
		}, [] );

		const fetchStatus = useCallback( () => {
			if ( ! values.postId ) {
				return Promise.resolve();
			}
			return apiFetch( { path: '/voceador/v1/posts/' + values.postId + '/status' } )
				.then( applyStatus )
				.catch( ( error ) => {
					if ( mounted.current ) {
						setStatusError( errorMessage( error ) );
						setPollTick( ( t ) => t + 1 );
					}
				} );
		}, [ values.postId, applyStatus ] );

		// Estado al cargar.
		useEffect( () => {
			setPollStart( Date.now() );
			fetchStatus();
		}, [ fetchStatus ] );

		// Estado y vista previa tras guardar o publicar.
		useEffect( () => {
			if ( wasSaving.current && ! values.isSaving ) {
				lastSent.current = null;
				setPreviewTick( ( t ) => t + 1 );
				setPollStart( Date.now() );
				fetchStatus();
			}
			wasSaving.current = values.isSaving;
		}, [ values.isSaving, fetchStatus ] );

		// Consulta periódica mientras haya trabajos pendientes, una edición en curso
		// o la última consulta haya fallado.
		useEffect( () => {
			const waiting = ( status && status.pending ) || Object.keys( awaiting ).length > 0 || '' !== statusError;
			if ( ! waiting || ! pollStart || Date.now() - pollStart >= POLL_MAX ) {
				return undefined;
			}
			const timer = setTimeout( fetchStatus, POLL_INTERVAL );
			return () => clearTimeout( timer );
		}, [ status, statusError, awaiting, pollStart, pollTick, fetchStatus ] );

		const previewFor = ( cid ) => ( preview || [] ).find( ( ch ) => ch.channel_id === cid );

		const onAction = ( job, action ) => {
			if ( 'update' === action && values.isDirty ) {
				return;
			}
			if ( 'retry' === action && ( skip || ( status && status.skip ) ) ) {
				return;
			}
			if ( 'update' === action ) {
				const ch = previewFor( job.channel_id );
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
			setBusy( job.channel_id );
			setActionError( '' );
			apiFetch( { path: '/voceador/v1/posts/' + values.postId + '/channels/' + job.channel_id + '/' + action, method: 'POST' } )
				.then( ( res ) => {
					if ( 'update' === action && mounted.current ) {
						setAwaiting( ( prev ) => Object.assign( {}, prev, { [ String( job.channel_id ) ]: { edited: job.remote_edited_at, error: job.error_message } } ) );
					}
					applyStatus( res );
					if ( mounted.current ) {
						setPollStart( Date.now() );
					}
				} )
				.catch( ( error ) => {
					if ( mounted.current ) {
						setActionError( errorMessage( error ) );
					}
				} )
				.then( () => {
					if ( mounted.current ) {
						setBusy( 0 );
					}
				} );
		};

		const locked = !! ( status && status.locked );
		const channels = preview || [];
		const isChecked = ( ch ) => ( manual.length ? manual.indexOf( ch.channel_id ) !== -1 : !! ch.selected );

		const toggleChannel = ( ch, checked ) => {
			const ids = channels.filter( ( c ) => ( c.channel_id === ch.channel_id ? checked : isChecked( c ) ) ).map( ( c ) => c.channel_id );
			editPost( { meta: { [ META_CHANNELS ]: ids } } );
		};

		const count = length( message );
		const over = channels.filter( ( ch ) => ch.max_length > 0 && count > ch.max_length );
		const jobs = status && Array.isArray( status.jobs ) ? status.jobs : [];
		// Publicada sin pasar por redes (antes de Voceador, o con "No publicar"): nada aquí la publica.
		const publishedOff = !! ( status && status.published && ! locked && ! jobs.length );

		return el(
			Panel,
			{ name: 'voceador-redes', title: __( 'Redes', 'voceador' ), className: 'voceador-panel' },
			locked ? el( C.Notice, { status: 'info', isDismissible: false, className: 'voceador-panel__locked' }, LOCKED_NOTE ) : null,
			publishedOff ? el( C.Notice, { status: 'info', isDismissible: false, className: 'voceador-panel__locked' }, PUBLISHED_NOTE ) : null,
			el( C.TextareaControl, {
				label: __( 'Texto social', 'voceador' ),
				value: message,
				disabled: locked,
				rows: 4,
				onChange: ( value ) => editPost( { meta: { [ META_MESSAGE ]: value } } ),
				help: sprintf( /* translators: %d: número de caracteres. */ __( '%d caracteres', 'voceador' ), count ),
			} ),
			over.map( ( ch ) => el(
				'p',
				{ key: 'over-' + ch.channel_id, className: 'voceador-panel__over' },
				sprintf( /* translators: 1: nombre del canal, 2: máximo de caracteres. */ __( 'Supera el máximo de %2$d caracteres de %1$s.', 'voceador' ), ch.alias, ch.max_length )
			) ),
			el( C.CheckboxControl, {
				label: __( 'No publicar en redes', 'voceador' ),
				checked: skip,
				disabled: locked,
				onChange: ( value ) => editPost( { meta: { [ META_SKIP ]: !! value } } ),
			} ),
			el(
				'fieldset',
				{ className: 'voceador-panel__channels' },
				el( 'legend', null, __( 'Canales', 'voceador' ) ),
				null === preview && ! previewError ? el( C.Spinner ) : null,
				null !== preview && ! channels.length ? el( 'p', null, __( 'No hay canales activos.', 'voceador' ) ) : null,
				channels.map( ( ch ) => el( C.CheckboxControl, {
					key: ch.channel_id,
					label: ch.alias,
					checked: isChecked( ch ),
					disabled: locked,
					onChange: ( value ) => toggleChannel( ch, !! value ),
				} ) ),
				manual.length
					? el(
						'p',
						{ className: 'voceador-panel__manual' },
						__( 'Selección manual.', 'voceador' ),
						' ',
						el( C.Button, { variant: 'link', disabled: locked, onClick: () => editPost( { meta: { [ META_CHANNELS ]: [] } } ) }, __( 'Volver a las reglas', 'voceador' ) )
					)
					: null
			),
			previewError ? el( C.Notice, { status: 'error', isDismissible: false }, sprintf( /* translators: %s: mensaje de error. */ __( 'No se pudo cargar la vista previa: %s', 'voceador' ), previewError ) ) : null,
			channels.filter( isChecked ).map( ( ch ) => el( ChannelPreview, { key: 'preview-' + ch.channel_id, channel: ch } ) ),
			jobs.length || statusError || actionError
				? el(
					'div',
					{ className: 'voceador-panel__status' },
					el( 'p', { className: 'voceador-panel__preview-title' }, __( 'Estado', 'voceador' ) ),
					statusError ? el( C.Notice, { status: 'error', isDismissible: false }, sprintf( /* translators: %s: mensaje de error. */ __( 'No se pudo consultar el estado: %s', 'voceador' ), statusError ) ) : null,
					actionError ? el( C.Notice, { status: 'error', isDismissible: false }, actionError ) : null,
					jobs.map( ( job ) => el( JobStatus, { key: 'job-' + job.channel_id, job: job, busy: busy === job.channel_id, dirty: !! values.isDirty, skip: skip || !! ( status && status.skip ), onAction: onAction } ) )
				)
				: null
		);
	}

	wp.plugins.registerPlugin( 'voceador-redes', {
		icon: 'share',
		render: RedesPanel,
	} );
}( window.wp, window.voceadorEditor ) );
