/**
 * Image Search: admin indexer (ES module).
 *
 * Loop (spec section 8): POST /index/next with the cursor, embed each task's image
 * one at a time, POST /index/save in groups of 10, repeat until done. A failed task
 * is logged and skipped. Stopping, closing the tab and running again are all safe:
 * the server only returns images that are new or changed.
 *
 * @package ImgSearch
 */

const { __, sprintf } = window.wp.i18n;
const config = window.imgsearchAdmin;

const BATCH_SIZE = 50;
const SAVE_GROUP = 10;
const MAX_LOG = 20;

const el = ( id ) => document.getElementById( id );
const ui = {
	start: el( 'imgsearch-start' ),
	stop: el( 'imgsearch-stop' ),
	rebuild: el( 'imgsearch-rebuild' ),
	progress: el( 'imgsearch-progress' ),
	bar: el( 'imgsearch-progress-bar' ),
	text: el( 'imgsearch-progress-text' ),
	notice: el( 'imgsearch-notice' ),
	errors: el( 'imgsearch-errors' ),
	log: el( 'imgsearch-log' ),
};

let embedder = null;
let running = false;
let stopRequested = false;
let cursor = 0;
let corsWarned = false;

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */

async function api( path, body ) {
	const options = {
		method: body === undefined ? 'GET' : 'POST',
		credentials: 'same-origin',
		headers: { 'X-WP-Nonce': config.nonce },
	};
	if ( body !== undefined ) {
		options.headers[ 'Content-Type' ] = 'application/json';
		options.body = JSON.stringify( body );
	}

	const response = await fetch( config.restUrl + path, options );
	let data = null;
	try {
		data = await response.json();
	} catch ( e ) {
		// Non-JSON response; handled below.
	}
	if ( ! response.ok ) {
		const error = new Error( data && data.message ? data.message : `HTTP ${ response.status }` );
		error.code = data && data.code;
		throw error;
	}
	return data;
}

function showNotice( type, message ) {
	ui.notice.className = `notice notice-${ type } inline`;
	ui.notice.querySelector( 'p' ).textContent = message;
	ui.notice.hidden = false;
}

function setText( message ) {
	ui.text.textContent = message;
}

function addError( message ) {
	const item = document.createElement( 'li' );
	item.textContent = message;
	ui.log.prepend( item );
	while ( ui.log.children.length > MAX_LOG ) {
		ui.log.lastElementChild.remove();
	}
	ui.errors.hidden = false;
}

function megabytes( bytes ) {
	return ( bytes / 1048576 ).toFixed( 1 );
}

function setButtons() {
	ui.start.disabled = running;
	ui.rebuild.disabled = running;
	ui.stop.disabled = ! running;
}

function isBrowserSupported() {
	return typeof WebAssembly === 'object' && typeof createImageBitmap === 'function';
}

async function refreshStatus() {
	try {
		const status = await api( 'index/status' );
		document.querySelectorAll( '[data-imgsearch-status]' ).forEach( ( node ) => {
			const key = node.getAttribute( 'data-imgsearch-status' );
			if ( key === 'last_updated' ) {
				node.textContent = status.last_updated
					? new Date( status.last_updated ).toLocaleString()
					: __( 'Never', 'gaber-image-search-for-woocommerce' );
			} else if ( key in status ) {
				node.textContent = Number( status[ key ] ).toLocaleString();
			}
		} );
	} catch ( e ) {
		// The status block is informational; ignore refresh errors.
	}
}

async function loadEmbedder() {
	if ( ! embedder ) {
		embedder = await import( config.embedderUrl );
	}
	return embedder;
}

/* ------------------------------------------------------------------ */
/* Indexing loop                                                       */
/* ------------------------------------------------------------------ */

function reportProgress( batch, scannedBefore, taskIndex, stats ) {
	const total = batch.scan_total || 0;
	const share = batch.tasks.length ? taskIndex / batch.tasks.length : 1;
	ui.bar.max = Math.max( 1, total );
	ui.bar.value = scannedBefore + ( batch.scanned - scannedBefore ) * share;

	setText(
		sprintf(
			/* translators: 1: products scanned, 2: total products, 3: images embedded, 4: images failed. */
			__( 'Scanned %1$s of %2$s products · %3$s images embedded · %4$s failed', 'gaber-image-search-for-woocommerce' ),
			Math.round( ui.bar.value ).toLocaleString(),
			total.toLocaleString(),
			stats.embedded.toLocaleString(),
			stats.failed.toLocaleString()
		)
	);
}

function handleTaskError( task, error ) {
	addError(
		sprintf(
			/* translators: 1: product ID, 2: image (attachment) ID, 3: error message. */
			__( 'Product #%1$d, image #%2$d: %3$s', 'gaber-image-search-for-woocommerce' ),
			task.product_id,
			task.attachment_id,
			error && error.message ? error.message : String( error )
		)
	);

	if ( error && error.code === 'network' && ! corsWarned ) {
		corsWarned = true;
		showNotice(
			'warning',
			__(
				'Some images could not be loaded by the browser. If product images are served from another domain (for example a CDN), that domain must send CORS headers (Access-Control-Allow-Origin) for this site.',
				'gaber-image-search-for-woocommerce'
			)
		);
	}
}

async function save( items, stats ) {
	const result = await api( 'index/save', { items } );
	( result.rejected || [] ).forEach( ( item ) => {
		stats.failed++;
		stats.embedded--;
		addError(
			sprintf(
				/* translators: 1: product ID, 2: image (attachment) ID, 3: error message. */
				__( 'Product #%1$d, image #%2$d: %3$s', 'gaber-image-search-for-woocommerce' ),
				item.product_id,
				item.attachment_id,
				item.message
			)
		);
	} );
}

async function run() {
	if ( running ) {
		return;
	}
	running = true;
	stopRequested = false;
	setButtons();
	ui.progress.hidden = false;
	ui.bar.max = 1;
	ui.bar.value = 0;

	const stats = { embedded: 0, failed: 0 };
	let finished = false;

	try {
		setText( __( 'Loading the image model…', 'gaber-image-search-for-woocommerce' ) );
		const mod = await loadEmbedder();
		await mod.loadModel( ( { loaded, total, ratio } ) => {
			ui.bar.max = 1;
			ui.bar.value = ratio;
			setText(
				sprintf(
					/* translators: 1: megabytes downloaded, 2: total megabytes. */
					__( 'Downloading the image model: %1$s of %2$s MB (one-time download, cached afterwards)…', 'gaber-image-search-for-woocommerce' ),
					megabytes( loaded ),
					megabytes( total )
				)
			);
		} );

		let scannedBefore = 0;
		while ( ! finished && ! stopRequested ) {
			const batch = await api( 'index/next', { cursor, batch: BATCH_SIZE } );
			let pending = [];

			for ( let i = 0; i < batch.tasks.length && ! stopRequested; i++ ) {
				const task = batch.tasks[ i ];
				try {
					const vector = await mod.embed( task.url );
					pending.push( {
						product_id: task.product_id,
						attachment_id: task.attachment_id,
						sig: task.sig,
						vector,
					} );
					stats.embedded++;
				} catch ( error ) {
					stats.failed++;
					handleTaskError( task, error );
				}

				if ( pending.length >= SAVE_GROUP ) {
					await save( pending, stats );
					pending = [];
				}
				reportProgress( batch, scannedBefore, i + 1, stats );
			}

			if ( pending.length ) {
				await save( pending, stats );
			}
			if ( stopRequested ) {
				// Keep the cursor: unprocessed tasks of this batch are returned again on resume.
				break;
			}

			reportProgress( batch, scannedBefore, batch.tasks.length, stats );
			scannedBefore = batch.scanned;
			cursor = batch.next_cursor;
			finished = batch.done;
		}

		if ( finished ) {
			cursor = 0;
			ui.bar.value = ui.bar.max;
			setText(
				sprintf(
					/* translators: 1: images embedded, 2: images failed. */
					__( 'Indexing complete. %1$s images embedded, %2$s failed.', 'gaber-image-search-for-woocommerce' ),
					stats.embedded.toLocaleString(),
					stats.failed.toLocaleString()
				)
			);
		} else {
			setText(
				sprintf(
					/* translators: %s: images embedded. */
					__( 'Stopped. %s images embedded. Click "Start / Resume indexing" to continue.', 'gaber-image-search-for-woocommerce' ),
					stats.embedded.toLocaleString()
				)
			);
		}
	} catch ( error ) {
		if ( error && error.code === 'unsupported' ) {
			showNotice( 'error', __( 'This browser cannot run the image model (WebAssembly is not available). Use a current version of Chrome, Edge, Firefox or Safari.', 'gaber-image-search-for-woocommerce' ) );
		} else if ( error && error.code === 'model' ) {
			showNotice(
				'error',
				sprintf(
					/* translators: %s: error message. */
					__( 'The image model could not be loaded: %s', 'gaber-image-search-for-woocommerce' ),
					error.message
				)
			);
		} else if ( error && error.code === 'rest_cookie_invalid_nonce' ) {
			showNotice( 'error', __( 'Your login session expired. Reload this page and click "Start / Resume indexing" to continue.', 'gaber-image-search-for-woocommerce' ) );
		} else {
			showNotice(
				'error',
				sprintf(
					/* translators: %s: error message. */
					__( 'Indexing stopped because of an error: %s. Click "Start / Resume indexing" to continue.', 'gaber-image-search-for-woocommerce' ),
					error && error.message ? error.message : String( error )
				)
			);
		}
		setText( __( 'Indexing stopped.', 'gaber-image-search-for-woocommerce' ) );
	} finally {
		running = false;
		setButtons();
		refreshStatus();
	}
}

async function rebuild() {
	// eslint-disable-next-line no-alert
	const confirmed = window.confirm(
		__( 'Delete the whole image index and build it again? Search returns no results until indexing finishes.', 'gaber-image-search-for-woocommerce' )
	);
	if ( ! confirmed ) {
		return;
	}
	try {
		await api( 'index/reset', {} );
		cursor = 0;
		await refreshStatus();
		run();
	} catch ( error ) {
		showNotice(
			'error',
			sprintf(
				/* translators: %s: error message. */
				__( 'The index could not be reset: %s', 'gaber-image-search-for-woocommerce' ),
				error.message
			)
		);
	}
}

/* ------------------------------------------------------------------ */
/* Init                                                                */
/* ------------------------------------------------------------------ */

if ( config && ui.start ) {
	if ( ! isBrowserSupported() ) {
		showNotice( 'error', __( 'This browser cannot run the image model (WebAssembly is not available). Use a current version of Chrome, Edge, Firefox or Safari.', 'gaber-image-search-for-woocommerce' ) );
	} else {
		ui.start.addEventListener( 'click', run );
		ui.stop.addEventListener( 'click', () => {
			stopRequested = true;
			ui.stop.disabled = true;
			setText( __( 'Stopping after the current image…', 'gaber-image-search-for-woocommerce' ) );
		} );
		ui.rebuild.addEventListener( 'click', rebuild );
		setButtons();
	}
}
