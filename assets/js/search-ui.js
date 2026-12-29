/**
 * Image Search: frontend search UI (ES module).
 *
 * The model is not loaded on page load: the embedder module (and the model) load only
 * when the visitor picks or drops a photo. The photo never leaves the browser; only
 * its 512-number vector is sent to /search.
 *
 * @package ImgSearch
 */

const { __, _n, sprintf } = window.wp.i18n;
const config = window.imgsearchConfig;

let embedderPromise = null;

function loadEmbedder() {
	if ( ! embedderPromise ) {
		embedderPromise = import( config.embedderUrl ).catch( ( error ) => {
			embedderPromise = null;
			throw error;
		} );
	}
	return embedderPromise;
}

function isBrowserSupported() {
	return typeof WebAssembly === 'object' && typeof createImageBitmap === 'function';
}

/**
 * POST the vector to /search. If a logged-in user's nonce has expired, retry once
 * without it (the search then runs as a visitor, without debug scores).
 *
 * @param {Object}  body     Request body.
 * @param {boolean} useNonce Send the nonce.
 * @return {Promise<Object>}
 */
async function postSearch( body, useNonce = true ) {
	const headers = { 'Content-Type': 'application/json' };
	if ( useNonce && config.nonce ) {
		headers[ 'X-WP-Nonce' ] = config.nonce;
	}

	let response;
	try {
		response = await fetch( config.searchUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers,
			body: JSON.stringify( body ),
		} );
	} catch ( error ) {
		const networkError = new Error( error.message );
		networkError.code = 'network';
		throw networkError;
	}

	let data = null;
	try {
		data = await response.json();
	} catch ( e ) {
		// Handled below.
	}

	if ( ! response.ok ) {
		if ( useNonce && config.nonce && data && data.code === 'rest_cookie_invalid_nonce' ) {
			return postSearch( body, false );
		}
		const error = new Error( data && data.message ? data.message : `HTTP ${ response.status }` );
		error.code = 'server';
		throw error;
	}
	if ( ! data || typeof data.html !== 'string' ) {
		const error = new Error( 'Invalid response' );
		error.code = 'server';
		throw error;
	}
	return data;
}

const FULL_BOX = Object.freeze( { x: 0, y: 0, w: 1, h: 1 } );
const MIN_BOX = 0.05; // Smallest box side, as a fraction of the photo.

function isFullBox( box ) {
	return ! box || ( box.x <= 0.001 && box.y <= 0.001 && box.w >= 0.999 && box.h >= 0.999 );
}

const clamp = ( value, min, max ) => Math.min( max, Math.max( min, value ) );

let bitmapCache = { file: null, bitmap: null };

/**
 * The image to embed: the original file for the whole photo, otherwise a canvas
 * holding the selected area at full resolution. createImageBitmap() applies the
 * EXIF orientation, so the area matches what the shopper sees.
 *
 * @param {File}        file Photo.
 * @param {Object|null} box  Selected area as fractions, or null.
 * @return {Promise<File|HTMLCanvasElement|OffscreenCanvas>}
 */
async function cropSource( file, box ) {
	if ( isFullBox( box ) ) {
		return file;
	}
	if ( bitmapCache.file !== file ) {
		if ( bitmapCache.bitmap && bitmapCache.bitmap.close ) {
			bitmapCache.bitmap.close();
		}
		bitmapCache = { file: null, bitmap: null };
		try {
			bitmapCache = { file, bitmap: await createImageBitmap( file ) };
		} catch ( e ) {
			const error = new Error( 'decode' );
			error.code = 'decode';
			throw error;
		}
	}
	const bitmap = bitmapCache.bitmap;
	const sx = Math.round( box.x * bitmap.width );
	const sy = Math.round( box.y * bitmap.height );
	const sw = Math.max( 1, Math.round( box.w * bitmap.width ) );
	const sh = Math.max( 1, Math.round( box.h * bitmap.height ) );

	const canvas =
		typeof OffscreenCanvas !== 'undefined'
			? new OffscreenCanvas( sw, sh )
			: Object.assign( document.createElement( 'canvas' ), { width: sw, height: sh } );
	canvas.getContext( '2d' ).drawImage( bitmap, sx, sy, sw, sh, 0, 0, sw, sh );
	return canvas;
}

/**
 * Crop box over a larger copy of the photo. Drag the box to move it, drag a corner
 * to resize it, or drag on the photo to draw a new box. Keyboard: arrow keys move
 * the box, Shift + arrow keys resize it.
 *
 * @param {Object}   callbacks          Callbacks.
 * @param {Function} callbacks.onSearch "Search selected area" pressed.
 * @param {Function} callbacks.onReset  "Reset" pressed (box is back to the whole photo).
 * @return {{ element: HTMLElement, show: Function, getBox: Function }}
 */
function createCropper( { onSearch, onReset } ) {
	const element = document.createElement( 'div' );
	element.className = 'imgsearch-crop';
	element.hidden = true;

	const hint = document.createElement( 'p' );
	hint.className = 'imgsearch-crop-hint';
	hint.textContent = __( 'Not the right item? Drag the box around the product in your photo, then search the selected area.', 'gaber-image-search-for-woocommerce' );

	const stage = document.createElement( 'div' );
	stage.className = 'imgsearch-crop-stage';

	const image = document.createElement( 'img' );
	image.className = 'imgsearch-crop-image';
	image.alt = '';
	image.draggable = false;

	const boxEl = document.createElement( 'div' );
	boxEl.className = 'imgsearch-crop-box';
	boxEl.tabIndex = 0;
	boxEl.setAttribute( 'role', 'group' );
	boxEl.setAttribute(
		'aria-label',
		__( 'Search area. Use the arrow keys to move it and Shift with the arrow keys to resize it.', 'gaber-image-search-for-woocommerce' )
	);
	[ 'nw', 'ne', 'sw', 'se' ].forEach( ( corner ) => {
		const handle = document.createElement( 'span' );
		handle.className = `imgsearch-crop-handle imgsearch-crop-handle-${ corner }`;
		handle.dataset.corner = corner;
		boxEl.append( handle );
	} );
	stage.append( image, boxEl );

	const actions = document.createElement( 'div' );
	actions.className = 'imgsearch-crop-actions';
	const searchButton = document.createElement( 'button' );
	searchButton.type = 'button';
	searchButton.className = 'button imgsearch-crop-search';
	searchButton.textContent = __( 'Search selected area', 'gaber-image-search-for-woocommerce' );
	const resetButton = document.createElement( 'button' );
	resetButton.type = 'button';
	resetButton.className = 'button imgsearch-crop-reset';
	resetButton.textContent = __( 'Reset', 'gaber-image-search-for-woocommerce' );
	actions.append( searchButton, resetButton );

	element.append( hint, stage, actions );

	let box = { ...FULL_BOX };
	let drag = null;

	const render = () => {
		boxEl.style.left = `${ box.x * 100 }%`;
		boxEl.style.top = `${ box.y * 100 }%`;
		boxEl.style.width = `${ box.w * 100 }%`;
		boxEl.style.height = `${ box.h * 100 }%`;
		element.classList.toggle( 'imgsearch-crop-full', isFullBox( box ) );
	};

	const pointAt = ( event ) => {
		const rect = stage.getBoundingClientRect();
		return {
			x: clamp( ( event.clientX - rect.left ) / rect.width, 0, 1 ),
			y: clamp( ( event.clientY - rect.top ) / rect.height, 0, 1 ),
		};
	};

	// Box between a fixed anchor point and the pointer, at least MIN_BOX on each side.
	const boxFromAnchor = ( anchor, point ) => {
		let x1 = Math.min( anchor.x, point.x );
		let x2 = Math.max( anchor.x, point.x );
		let y1 = Math.min( anchor.y, point.y );
		let y2 = Math.max( anchor.y, point.y );
		if ( x2 - x1 < MIN_BOX ) {
			if ( point.x < anchor.x ) {
				x1 = Math.max( 0, anchor.x - MIN_BOX );
				x2 = x1 + MIN_BOX;
			} else {
				x2 = Math.min( 1, anchor.x + MIN_BOX );
				x1 = x2 - MIN_BOX;
			}
		}
		if ( y2 - y1 < MIN_BOX ) {
			if ( point.y < anchor.y ) {
				y1 = Math.max( 0, anchor.y - MIN_BOX );
				y2 = y1 + MIN_BOX;
			} else {
				y2 = Math.min( 1, anchor.y + MIN_BOX );
				y1 = y2 - MIN_BOX;
			}
		}
		return { x: x1, y: y1, w: x2 - x1, h: y2 - y1 };
	};

	stage.addEventListener( 'pointerdown', ( event ) => {
		if ( event.button !== 0 ) {
			return;
		}
		event.preventDefault();
		const point = pointAt( event );
		const corner = event.target.dataset && event.target.dataset.corner;

		if ( corner ) {
			// The anchor is the corner opposite the one being dragged.
			drag = {
				mode: 'anchor',
				anchor: {
					x: corner.includes( 'w' ) ? box.x + box.w : box.x,
					y: corner.includes( 'n' ) ? box.y + box.h : box.y,
				},
			};
		} else if ( event.target === boxEl && ! isFullBox( box ) ) {
			// While the box covers the whole photo, dragging inside it draws a new box (below).
			drag = { mode: 'move', start: point, origin: { ...box } };
		} else {
			drag = { mode: 'anchor', anchor: point };
			box = boxFromAnchor( point, point );
			render();
		}
		stage.setPointerCapture( event.pointerId );
		boxEl.focus( { preventScroll: true } );
	} );

	stage.addEventListener( 'pointermove', ( event ) => {
		if ( ! drag ) {
			return;
		}
		const point = pointAt( event );
		if ( drag.mode === 'move' ) {
			box = {
				...drag.origin,
				x: clamp( drag.origin.x + point.x - drag.start.x, 0, 1 - drag.origin.w ),
				y: clamp( drag.origin.y + point.y - drag.start.y, 0, 1 - drag.origin.h ),
			};
		} else {
			box = boxFromAnchor( drag.anchor, point );
		}
		render();
	} );

	const endDrag = () => {
		drag = null;
	};
	stage.addEventListener( 'pointerup', endDrag );
	stage.addEventListener( 'pointercancel', endDrag );

	boxEl.addEventListener( 'keydown', ( event ) => {
		const step = 0.02;
		const moves = {
			ArrowLeft: [ -step, 0 ],
			ArrowRight: [ step, 0 ],
			ArrowUp: [ 0, -step ],
			ArrowDown: [ 0, step ],
		};
		if ( event.key === 'Enter' ) {
			event.preventDefault();
			onSearch();
			return;
		}
		const move = moves[ event.key ];
		if ( ! move ) {
			return;
		}
		event.preventDefault();
		const [ dx, dy ] = move;
		if ( event.shiftKey ) {
			const w = clamp( box.w + dx, MIN_BOX, 1 - box.x );
			const h = clamp( box.h + dy, MIN_BOX, 1 - box.y );
			box = { ...box, w, h };
		} else {
			box = {
				...box,
				x: clamp( box.x + dx, 0, 1 - box.w ),
				y: clamp( box.y + dy, 0, 1 - box.h ),
			};
		}
		render();
	} );

	searchButton.addEventListener( 'click', () => onSearch() );
	resetButton.addEventListener( 'click', () => {
		box = { ...FULL_BOX };
		render();
		onReset();
	} );

	return {
		element,
		show( url ) {
			box = { ...FULL_BOX };
			image.src = url;
			element.hidden = false;
			render();
		},
		getBox: () => ( isFullBox( box ) ? null : { ...box } ),
	};
}

/**
 * Wire up one [imgsearch] block.
 *
 * @param {HTMLElement} root Shortcode container.
 */
function setup( root ) {
	const input = root.querySelector( '.imgsearch-input' );
	const dropzone = root.querySelector( '.imgsearch-dropzone' );
	const preview = root.querySelector( '.imgsearch-preview' );
	const status = root.querySelector( '.imgsearch-status' );
	const progressWrap = root.querySelector( '.imgsearch-progress' );
	const progress = progressWrap.querySelector( 'progress' );
	const results = root.querySelector( '.imgsearch-results' );

	const limit = parseInt( root.dataset.limit, 10 ) || 12;
	const columns = parseInt( root.dataset.columns, 10 ) || 4;

	let previewUrl = null;
	let currentRun = 0;

	const setStatus = ( message, isError = false ) => {
		status.textContent = message;
		status.classList.toggle( 'imgsearch-status-error', isError );
	};

	const setBusy = ( busy ) => {
		root.classList.toggle( 'imgsearch-busy', busy );
		results.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
	};

	// Debug panel (admins with "Debug scores" on): what CLIP recognizes in the photo.
	let detected = null;
	if ( config.debugLabels ) {
		detected = document.createElement( 'div' );
		detected.className = 'imgsearch-detected';
		detected.hidden = true;
		results.before( detected );
	}

	const showDetected = async ( embedder, vector, isCurrent ) => {
		if ( ! detected || ! embedder.describe ) {
			return;
		}
		detected.hidden = false;
		detected.replaceChildren();

		const heading = document.createElement( 'p' );
		heading.className = 'imgsearch-detected-title';
		heading.textContent = __( 'Detected in your photo (debug, administrators only)', 'gaber-image-search-for-woocommerce' );
		const note = document.createElement( 'p' );
		note.className = 'imgsearch-detected-note';
		note.textContent = __( 'Loading the description model…', 'gaber-image-search-for-woocommerce' );
		detected.append( heading, note );

		try {
			const groups = await embedder.describe( vector, config.debugLabels, {
				top: 3,
				onProgress: ( { loaded, total } ) => {
					note.textContent = sprintf(
						/* translators: 1: megabytes downloaded, 2: total megabytes. */
						__( 'Loading the description model (one-time download, administrators only): %1$s of %2$s MB…', 'gaber-image-search-for-woocommerce' ),
						( loaded / 1048576 ).toFixed( 0 ),
						( total / 1048576 ).toFixed( 0 )
					);
				},
			} );
			if ( ! isCurrent() ) {
				return;
			}

			note.textContent = __( 'Best-matching words in each group, compared with the other words of that group. Search itself compares images, not these words.', 'gaber-image-search-for-woocommerce' );
			const list = document.createElement( 'dl' );
			groups.forEach( ( group ) => {
				const dt = document.createElement( 'dt' );
				dt.textContent = group.title;
				const dd = document.createElement( 'dd' );
				dd.textContent = group.top
					.map( ( item ) => `${ item.label } ${ Math.round( item.probability * 100 ) }%` )
					.join( ' · ' );
				list.append( dt, dd );
			} );
			detected.append( list );
		} catch ( error ) {
			if ( isCurrent() ) {
				note.textContent = sprintf(
					/* translators: %s: error message. */
					__( 'The photo description could not be loaded: %s', 'gaber-image-search-for-woocommerce' ),
					error && error.message ? error.message : String( error )
				);
			}
		}
	};

	// Debug details (admins with "Debug scores" on): score, matched image and its thumbnail.
	const showScores = ( data ) => {
		const scores = data.scores;
		if ( ! scores ) {
			return;
		}
		const matches = data.matches || {};
		Object.keys( scores ).forEach( ( id ) => {
			const card = results.querySelector( `.post-${ parseInt( id, 10 ) }` );
			if ( ! card ) {
				return;
			}
			const match = matches[ id ];
			const badge = document.createElement( 'span' );
			badge.className = 'imgsearch-score';

			if ( match && match.thumb ) {
				const thumb = document.createElement( 'img' );
				thumb.src = match.thumb;
				thumb.alt = '';
				badge.append( thumb );
			}
			const label = document.createElement( 'span' );
			label.textContent = match
				? sprintf(
					/* translators: 1: similarity score, 2: "featured" or "gallery", 3: image ID. */
					__( '%1$s · %2$s #%3$d', 'gaber-image-search-for-woocommerce' ),
					Number( scores[ id ] ).toFixed( 3 ),
					match.image === 'featured' ? __( 'featured', 'gaber-image-search-for-woocommerce' ) : __( 'gallery', 'gaber-image-search-for-woocommerce' ),
					match.attachment_id
				)
				: Number( scores[ id ] ).toFixed( 3 );
			badge.append( label );
			card.prepend( badge );
		} );
	};

	const debugSummary = ( data ) => {
		const t = data.threshold;
		if ( ! t || ! t.min_score ) {
			return '';
		}
		if ( ! t.hidden ) {
			return ' ' + sprintf(
				/* translators: %s: minimum score. */
				__( '[Debug: none hidden by the minimum score %s]', 'gaber-image-search-for-woocommerce' ),
				Number( t.min_score ).toFixed( 2 )
			);
		}
		return ' ' + sprintf(
			/* translators: 1: number of products, 2: minimum score, 3: best hidden score. */
			__( '[Debug: %1$d products hidden below the minimum score %2$s; best hidden score %3$s]', 'gaber-image-search-for-woocommerce' ),
			t.hidden,
			Number( t.min_score ).toFixed( 2 ),
			Number( t.best_below ).toFixed( 3 )
		);
	};

	const validate = ( file ) => {
		if ( ! config.types.includes( file.type ) ) {
			return __( 'Please choose a JPEG, PNG or WebP image.', 'gaber-image-search-for-woocommerce' );
		}
		if ( file.size > config.maxBytes ) {
			return __( 'This image is larger than 10 MB. Please choose a smaller image.', 'gaber-image-search-for-woocommerce' );
		}
		return '';
	};

	// Crop box: the shopper can narrow the search to one item in the photo.
	const crop = createCropper( {
		onSearch: () => searchCurrent(),
		onReset: () => {
			if ( lastSearchCropped ) {
				searchCurrent();
			}
		},
	} );
	status.before( crop.element );

	let currentFile = null;
	let lastSearchCropped = false;

	const searchCurrent = () => {
		if ( currentFile ) {
			runSearch( currentFile, crop.getBox() );
		}
	};

	const handleFile = ( file ) => {
		if ( ! file ) {
			return;
		}
		const invalid = validate( file );
		if ( invalid ) {
			setStatus( invalid, true );
			return;
		}

		currentFile = file;
		if ( previewUrl ) {
			URL.revokeObjectURL( previewUrl );
		}
		previewUrl = URL.createObjectURL( file );
		preview.src = previewUrl;
		preview.hidden = false;
		root.classList.add( 'imgsearch-has-preview' );
		crop.show( previewUrl );

		runSearch( file, null );
	};

	/**
	 * Embed the photo (or the selected area of it) and show the matching products.
	 *
	 * @param {File}        file Photo chosen by the shopper.
	 * @param {Object|null} box  Selected area as fractions { x, y, w, h }, or null for the whole photo.
	 */
	const runSearch = async ( file, box ) => {
		// A newer search replaces any search still running.
		const run = ++currentRun;
		const isCurrent = () => run === currentRun;

		setBusy( true );
		if ( detected ) {
			detected.hidden = true;
		}

		try {
			if ( ! isBrowserSupported() ) {
				const error = new Error( 'unsupported' );
				error.code = 'unsupported';
				throw error;
			}

			setStatus( __( 'Preparing image search, first time may take a moment…', 'gaber-image-search-for-woocommerce' ) );
			const embedder = await loadEmbedder();

			await embedder.loadModel( ( { loaded, total, ratio } ) => {
				if ( ! isCurrent() ) {
					return;
				}
				progressWrap.hidden = false;
				progress.value = ratio;
				setStatus(
					sprintf(
						/* translators: 1: megabytes downloaded, 2: total megabytes. */
						__( 'One-time download (about 90 MB), cached afterwards: %1$s of %2$s MB…', 'gaber-image-search-for-woocommerce' ),
						( loaded / 1048576 ).toFixed( 0 ),
						( total / 1048576 ).toFixed( 0 )
					)
				);
			} );
			progressWrap.hidden = true;
			if ( ! isCurrent() ) {
				return;
			}

			setStatus( __( 'Analyzing your photo…', 'gaber-image-search-for-woocommerce' ) );
			const source = await cropSource( file, box );
			const vector = await embedder.embed( source );
			if ( ! isCurrent() ) {
				return;
			}

			setStatus( __( 'Searching for similar products…', 'gaber-image-search-for-woocommerce' ) );
			const data = await postSearch( { vector, limit, columns } );
			if ( ! isCurrent() ) {
				return;
			}

			lastSearchCropped = source !== file;
			results.innerHTML = data.html; // Server-rendered, escaped product loop HTML.
			showScores( data );
			setStatus(
				( lastSearchCropped ? __( 'Selected area:', 'gaber-image-search-for-woocommerce' ) + ' ' : '' ) +
				( data.ids.length
					? sprintf(
						/* translators: %d: number of products found. */
						_n( '%d similar product found.', '%d similar products found.', data.ids.length, 'gaber-image-search-for-woocommerce' ),
						data.ids.length
					)
					: '' ) +
				debugSummary( data )
			);
			document.body.dispatchEvent(
				new CustomEvent( 'imgsearch:results', { detail: { root, ids: data.ids, cropped: lastSearchCropped } } )
			);

			// Not awaited: the description must never delay or break the results.
			showDetected( embedder, vector, isCurrent );
		} catch ( error ) {
			if ( ! isCurrent() ) {
				return;
			}
			progressWrap.hidden = true;
			const code = error && error.code;
			let message;
			if ( code === 'unsupported' ) {
				message = __( 'Image search is not supported by this browser. Please try a current version of Chrome, Edge, Firefox or Safari.', 'gaber-image-search-for-woocommerce' );
			} else if ( code === 'decode' ) {
				message = __( 'This file could not be read as an image. Please choose another photo.', 'gaber-image-search-for-woocommerce' );
			} else if ( code === 'network' ) {
				message = __( 'Network error. Please check your connection and try again.', 'gaber-image-search-for-woocommerce' );
			} else if ( code === 'model' || ! code ) {
				message = __( 'The image search could not be loaded. Please check your connection and try again.', 'gaber-image-search-for-woocommerce' );
			} else {
				message = __( 'Something went wrong while searching. Please try again.', 'gaber-image-search-for-woocommerce' );
			}
			setStatus( message, true );
		} finally {
			if ( isCurrent() ) {
				setBusy( false );
			}
		}
	};

	input.addEventListener( 'change', () => {
		const file = input.files && input.files[ 0 ];
		handleFile( file );
		input.value = ''; // Allow choosing the same file again.
	} );

	[ 'dragenter', 'dragover' ].forEach( ( type ) =>
		dropzone.addEventListener( type, ( event ) => {
			event.preventDefault();
			dropzone.classList.add( 'imgsearch-dragover' );
		} )
	);
	[ 'dragleave', 'drop' ].forEach( ( type ) =>
		dropzone.addEventListener( type, () => dropzone.classList.remove( 'imgsearch-dragover' ) )
	);
	dropzone.addEventListener( 'drop', ( event ) => {
		event.preventDefault();
		const file = event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files[ 0 ];
		handleFile( file );
	} );
}

if ( config ) {
	document.querySelectorAll( '.imgsearch' ).forEach( setup );
}
