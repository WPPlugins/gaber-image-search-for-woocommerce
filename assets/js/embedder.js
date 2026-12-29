/**
 * Image Search: shared CLIP embedder (ES module).
 *
 * Used by BOTH the admin indexer and the frontend search, so catalog images and
 * shopper photos go through identical preprocessing. Port of embed() from
 * clip-test.html, with one addition (spec decision 11): images are drawn on a
 * white background so transparent PNGs are not embedded on black.
 *
 * Rules (spec section 15):
 * - No custom resizing or cropping. The CLIP processor does it (short side 224,
 *   center crop 224, normalize).
 * - embed( url ) fetches the image and then follows the exact same path as embed( blob ).
 *
 * @package ImgSearch
 */

import {
	AutoProcessor,
	AutoTokenizer,
	CLIPTextModelWithProjection,
	CLIPVisionModelWithProjection,
	RawImage,
	env,
} from '../vendor/transformers-3.0.2/transformers.min.js';

export const MODEL_ID = 'Xenova/clip-vit-base-patch32';
export const DIM = 512;

// Load the ONNX runtime (.wasm) from the plugin instead of a CDN.
env.backends.onnx.wasm.wasmPaths = new URL( '../vendor/transformers-3.0.2/', import.meta.url ).href;
// Model files come from the Hugging Face Hub and are cached by the browser.
env.allowLocalModels = false;
env.allowRemoteModels = true;

/**
 * Error with a machine-readable code:
 * 'unsupported' | 'model' | 'network' | 'http' | 'decode' | 'embed'.
 */
export class EmbedError extends Error {
	constructor( code, message, cause ) {
		super( message );
		this.name = 'EmbedError';
		this.code = code;
		this.cause = cause;
	}
}

/**
 * Whether this browser can run the model.
 *
 * @return {boolean}
 */
export function isSupported() {
	return (
		typeof WebAssembly === 'object' &&
		typeof WebAssembly.instantiate === 'function' &&
		typeof createImageBitmap === 'function'
	);
}

let loading = null;
const progressListeners = new Set();
const fileProgress = new Map();

function reportProgress( event ) {
	if ( event.status !== 'progress' || ! event.total ) {
		return;
	}
	fileProgress.set( event.file, { loaded: event.loaded, total: event.total } );
	let loaded = 0;
	let total = 0;
	fileProgress.forEach( ( f ) => {
		loaded += f.loaded;
		total += f.total;
	} );
	progressListeners.forEach( ( listener ) =>
		listener( { loaded, total, ratio: total ? loaded / total : 0 } )
	);
}

/**
 * Load the processor and model once. Safe to call many times.
 *
 * @param {Function} [onProgress] Receives { loaded, total, ratio } while files download.
 * @return {Promise<{processor: Object, model: Object}>}
 */
export function loadModel( onProgress ) {
	if ( onProgress ) {
		progressListeners.add( onProgress );
	}
	if ( ! isSupported() ) {
		return Promise.reject(
			new EmbedError( 'unsupported', 'This browser does not support WebAssembly image processing.' )
		);
	}
	if ( ! loading ) {
		const options = { progress_callback: reportProgress };
		loading = Promise.all( [
			AutoProcessor.from_pretrained( MODEL_ID, options ),
			CLIPVisionModelWithProjection.from_pretrained( MODEL_ID, { ...options, dtype: 'q8' } ),
		] )
			.then( ( [ processor, model ] ) => ( { processor, model } ) )
			.catch( ( error ) => {
				loading = null; // Allow a retry.
				throw new EmbedError( 'model', error && error.message ? error.message : String( error ), error );
			} );
	}
	return loading.finally( () => {
		if ( onProgress ) {
			progressListeners.delete( onProgress );
		}
	} );
}

/**
 * Fetch an image URL as a Blob.
 *
 * @param {string} url Image URL.
 * @return {Promise<Blob>}
 */
async function fetchImage( url ) {
	let response;
	try {
		response = await fetch( url, { credentials: 'same-origin' } );
	} catch ( error ) {
		// A TypeError here means the request was blocked (CORS) or the network failed.
		throw new EmbedError( 'network', `Could not load ${ url } (network or CORS error).`, error );
	}
	if ( ! response.ok ) {
		throw new EmbedError( 'http', `Could not load ${ url } (HTTP ${ response.status }).` );
	}
	return response.blob();
}

/**
 * Decode a Blob to a RawImage on a white background.
 *
 * Mirrors RawImage.fromBlob() in Transformers.js (createImageBitmap + canvas at natural
 * size), adding only the white fill under the image.
 *
 * @param {Blob|HTMLCanvasElement|OffscreenCanvas|ImageBitmap} blob Image data, or an
 *                                                                   already decoded image (for example a cropped area).
 * @return {Promise<RawImage>}
 */
async function toRawImage( blob ) {
	let bitmap;
	try {
		bitmap = await createImageBitmap( blob );
	} catch ( error ) {
		throw new EmbedError( 'decode', 'The image could not be decoded.', error );
	}

	const { width, height } = bitmap;
	const canvas =
		typeof OffscreenCanvas !== 'undefined'
			? new OffscreenCanvas( width, height )
			: Object.assign( document.createElement( 'canvas' ), { width, height } );
	const ctx = canvas.getContext( '2d' );

	ctx.fillStyle = '#ffffff';
	ctx.fillRect( 0, 0, width, height );
	ctx.drawImage( bitmap, 0, 0 );
	if ( bitmap.close ) {
		bitmap.close();
	}

	return new RawImage( ctx.getImageData( 0, 0, width, height ).data, width, height, 4 );
}

/**
 * Embed an image.
 *
 * @param {Blob|File|string|HTMLCanvasElement|OffscreenCanvas|ImageBitmap} input Image file/blob, an image URL,
 *                                                                                or a canvas/bitmap (e.g. a cropped area).
 * @return {Promise<number[]>} 512 numbers with unit length.
 */
export async function embed( input ) {
	const { processor, model } = await loadModel();
	const blob = typeof input === 'string' ? await fetchImage( input ) : input;
	const image = await toRawImage( blob );

	let vector;
	try {
		const inputs = await processor( image );
		const { image_embeds: imageEmbeds } = await model( inputs );
		vector = Float32Array.from( imageEmbeds.data );
	} catch ( error ) {
		throw new EmbedError( 'embed', error && error.message ? error.message : String( error ), error );
	}

	let norm = 0;
	for ( const x of vector ) {
		norm += x * x;
	}
	norm = Math.sqrt( norm ) || 1;

	const out = new Array( vector.length );
	for ( let i = 0; i < vector.length; i++ ) {
		out[ i ] = vector[ i ] / norm;
	}
	return out;
}

/* ------------------------------------------------------------------ */
/* Debug only: describe a photo with words (CLIP zero-shot)            */
/* ------------------------------------------------------------------ */

/** CLIP's learned temperature (logit scale) for ViT-B/32. */
const LOGIT_SCALE = 100;

let textLoading = null;
const promptVectors = new Map();

/**
 * Load the CLIP text model and tokenizer once (about 64 MB, debug only).
 *
 * @param {Function} [onProgress] Receives { loaded, total, ratio }.
 * @return {Promise<{tokenizer: Object, textModel: Object}>}
 */
function loadTextModel( onProgress ) {
	if ( ! textLoading ) {
		const files = new Map();
		const progress_callback = ( event ) => {
			if ( event.status !== 'progress' || ! event.total || ! onProgress ) {
				return;
			}
			files.set( event.file, { loaded: event.loaded, total: event.total } );
			let loaded = 0;
			let total = 0;
			files.forEach( ( f ) => {
				loaded += f.loaded;
				total += f.total;
			} );
			onProgress( { loaded, total, ratio: total ? loaded / total : 0 } );
		};
		textLoading = Promise.all( [
			AutoTokenizer.from_pretrained( MODEL_ID, { progress_callback } ),
			CLIPTextModelWithProjection.from_pretrained( MODEL_ID, { dtype: 'q8', progress_callback } ),
		] )
			.then( ( [ tokenizer, textModel ] ) => ( { tokenizer, textModel } ) )
			.catch( ( error ) => {
				textLoading = null;
				throw new EmbedError( 'model', error && error.message ? error.message : String( error ), error );
			} );
	}
	return textLoading;
}

/**
 * Unit vectors for text prompts (cached per prompt).
 *
 * @param {string[]} prompts Prompts.
 * @return {Promise<number[][]>}
 */
async function embedPrompts( prompts ) {
	const missing = prompts.filter( ( p ) => ! promptVectors.has( p ) );
	if ( missing.length ) {
		const { tokenizer, textModel } = await loadTextModel();
		const inputs = tokenizer( missing, { padding: true, truncation: true } );
		const { text_embeds: embeds } = await textModel( inputs );
		missing.forEach( ( prompt, i ) => {
			const v = Array.from( embeds.data.slice( i * DIM, ( i + 1 ) * DIM ) );
			const norm = Math.sqrt( v.reduce( ( s, x ) => s + x * x, 0 ) ) || 1;
			promptVectors.set( prompt, v.map( ( x ) => x / norm ) );
		} );
	}
	return prompts.map( ( p ) => promptVectors.get( p ) );
}

/**
 * Describe an image vector with the best-matching labels of each group.
 *
 * Scores are softmax probabilities within a group (they add up to 100% per group),
 * so they say which label fits best relative to the others, not how certain CLIP is.
 *
 * @param {number[]} vector     Image vector from embed().
 * @param {Array}    groups     [ { title, labels: [ { label, prompt } ] } ].
 * @param {Object}   [options]  { top: number of labels per group (default 3), onProgress }.
 * @return {Promise<Array<{title: string, top: Array<{label: string, probability: number}>}>>}
 */
export async function describe( vector, groups, options = {} ) {
	const top = options.top || 3;
	await loadTextModel( options.onProgress );

	const out = [];
	for ( const group of groups ) {
		const labels = ( group.labels || [] ).filter( ( l ) => l && l.prompt );
		if ( ! labels.length ) {
			continue;
		}
		const vectors = await embedPrompts( labels.map( ( l ) => l.prompt ) );
		const logits = vectors.map( ( t ) => LOGIT_SCALE * t.reduce( ( s, x, i ) => s + x * vector[ i ], 0 ) );
		const max = Math.max( ...logits );
		const exps = logits.map( ( l ) => Math.exp( l - max ) );
		const sum = exps.reduce( ( a, b ) => a + b, 0 );

		out.push( {
			title: group.title,
			top: labels
				.map( ( l, i ) => ( { label: l.label, probability: exps[ i ] / sum } ) )
				.sort( ( a, b ) => b.probability - a.probability )
				.slice( 0, top ),
		} );
	}
	return out;
}
