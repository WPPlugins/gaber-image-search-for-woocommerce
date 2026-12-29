=== Gaber Image Search for WooCommerce ===
Contributors: ahmedgaber
Tags: woocommerce, image search, visual search, similar products, search by photo
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Let shoppers upload a photo and find visually similar products in your WooCommerce store. No API key, no AI server.

== Description ==

Image Search adds a "search by photo" box to your store. A shopper chooses a photo (for example a picture of a shirt they saw), and the store shows the products that look most similar.

**No API key, no paid service, no AI server.** The image recognition model (CLIP) runs in the browser. Your server only stores a short description of each product image (512 numbers) and compares numbers when someone searches.

**Private by design.** The shopper's photo never leaves their device. Only the 512 numbers that describe it are sent to your site, and they are not stored.

= Features =

* `[imgsearch]` shortcode with photo upload, drag and drop, and preview.
* Results use your theme's normal WooCommerce product cards, prices and "Add to cart" buttons.
* Simple and variable products: the featured image and gallery images (configurable, 3 by default).
* Only published products that are visible in the catalog or in search are shown. "Hide out of stock items" is respected.
* A minimum similarity score (default 0.9) keeps unrelated products out of the results.
* Building the index can be stopped and resumed at any time. Running it again only processes new or changed images, so it also handles daily product imports.
* Deleted and trashed products are removed from results immediately.
* Works with page caching: the search request is never cached, and no personal data is put into cached pages.
* Nothing is loaded on pages without the shortcode, and the model is only downloaded once a shopper chooses a photo.

= How it works =

1. On **WooCommerce > Image Search**, you click "Start / Resume indexing". Your browser downloads the model once, then analyzes each product image and stores the result in your database.
2. On the page with the `[imgsearch]` shortcode, the shopper's browser analyzes their photo the same way and asks your site for the closest products.

= Requirements =

* WooCommerce 7.0 or later.
* A current browser with WebAssembly (current Chrome, Edge, Firefox or Safari), for both the store manager who builds the index and the shoppers.
* Product images served from your own domain. If images are served from a CDN on another domain, that domain must send CORS headers (see FAQ).

== Installation ==

1. Upload and activate the plugin. WooCommerce must be active.
2. Go to **WooCommerce > Image Search** and click **Start / Resume indexing**. Keep the page open until it says "Indexing complete". The first run downloads the model (about 90 MB, once per browser). After that, each image takes a fraction of a second.
3. Add the shortcode `[imgsearch]` to a page.

= Shortcode =

`[imgsearch limit="12" columns="4"]`

* `limit`: number of results, 1 to 48. Default: the "Results limit" setting (12).
* `columns`: columns of the results grid, 1 to 6. Default: 4.

== Frequently Asked Questions ==

= Do I need to re-run indexing after adding or changing products? =

Yes. Indexing runs in your browser on the Image Search admin page and does not run automatically. After a product import or image changes, open **WooCommerce > Image Search** and click **Start / Resume indexing**. Only new or changed images are processed, so this is quick when little has changed. Deleted or trashed products are removed from results immediately, without re-indexing.

= Is the shopper's photo uploaded to my server or to anyone else? =

No. The photo is analyzed in the shopper's browser. Only a list of 512 numbers describing the photo is sent to your site, to find similar products, and it is not stored.

= What is downloaded from Hugging Face? =

The CLIP model files (about 90 MB) are downloaded by the browser from huggingface.co the first time the model is needed, then cached by the browser. See "External services" below.

= Indexing reports "network or CORS error" for images =

The browser could not read the image file. This happens when product images are served from a different domain (for example a CDN or an offload plugin) that does not allow your site to read them. Configure that domain to send the header `Access-Control-Allow-Origin` with your site's address.

= The browser console shows "Incorrect response MIME type. Expected 'application/wasm'" =

Your web server does not send the correct content type for .wasm files. Image Search still works (the browser uses a slower fallback), but loading is faster if you add the type to your server configuration. On Apache: `AddType application/wasm .wasm`. On nginx: add `application/wasm wasm;` to the types block.

= How fast is the search? =

The search compares the shopper's photo with every indexed image in PHP. With 10,000 products and 3 images each (30,000 images) expect a few hundred milliseconds per search. If that is too slow on your server, lower "Images per product" to 1 or 2 and run indexing again. To measure it, enable the `imgsearch_log_search_timing` filter (for example `add_filter( 'imgsearch_log_search_timing', '__return_true' );`) and each search's duration is written to the PHP error log.

= Why does a photo show "No similar products found"? =

Only products with a similarity score of at least the **Minimum score** setting (default 0.9) are shown, so unrelated products are not offered just to fill the list. If good matches are being hidden, lower the value. Set it to 0 to always show the closest products.

= How do I choose the minimum score? =

Enable **Debug scores**, then search with a few realistic photos (for example phone photos of products you sell). As an administrator you see each result's score and which product image matched (featured or gallery), and how many products the minimum score hid, with the best hidden score. Set the minimum between the scores of the right and the wrong matches. Scores for clothing are close together, so small changes (0.01 to 0.03) matter.

= Can I see how similar each result is? =

Enable **Debug scores** in the settings. Logged-in administrators then see the similarity score on each result card, with a thumbnail of the product image that matched.

= What is "Detected in your photo"? =

With **Debug scores** enabled, administrators also see what the model recognizes in the searched photo: the best-matching words for item type, color, pattern, photo type and your store's product categories. It helps explain unexpected results. These words are not used for searching (search compares images with images). The words are scored with the text part of the CLIP model, an extra one-time download of about 64 MB from Hugging Face, made only by administrators with debug enabled. Visitors never download it.

= My photo shows several things. Can the search focus on one item? =

Yes. After the first search, the photo is shown larger with a box over it. The shopper drags the box (or its corners) around the item, or draws a new box on the photo, then clicks **Search selected area**. **Reset** searches the whole photo again. Only the selected area is compared with your product images; the photo still never leaves the browser. On a keyboard, the arrow keys move the box, Shift with the arrow keys resizes it, and Enter searches.

= Does it work on multilingual sites? =

Search works, but results are not yet mapped to the current language. This is planned for a future version.

= Which products are indexed? =

Published simple and variable products (the parent product, not individual variations), using the featured image first and then gallery images.

== Screenshots ==

1. A visitor uploads a photo and gets the most similar products from the store.
2. The crop box: draw a box around one item in the photo and search only that area.
3. Debug mode (administrators only): the similarity score and matched image on each result, how many products the minimum score hid, and the words that best describe the photo.
4. The admin page under WooCommerce > Image Search: index status, indexing controls and settings.

== External services ==

This plugin downloads the CLIP image model "Xenova/clip-vit-base-patch32" from the Hugging Face Hub (huggingface.co), a service provided by Hugging Face, Inc.

* What is sent and when: the browser of a store administrator (while building the index on the Image Search admin page) or of a shopper (only after they choose a photo to search with) requests the model files (about 90 MB). Administrators with "Debug scores" enabled also download the model's text part (about 64 MB) to show "Detected in your photo". The request contains the usual browser information such as IP address and user agent. No photo, product data or personal data from your store is sent to Hugging Face.
* The files are cached by the browser, so they are downloaded only once per browser.
* Hugging Face terms of service: https://huggingface.co/terms-of-service
* Hugging Face privacy policy: https://huggingface.co/privacy

The JavaScript library (Transformers.js) and the ONNX Runtime WebAssembly file are bundled with the plugin and loaded from your own site, not from a CDN.

== Privacy ==

* Uploaded photos are never sent to your server or stored anywhere.
* The plugin stores one row per indexed product image (product ID, image ID and 512 numbers). It stores no personal data.
* Suggested text for your privacy policy is added to **Settings > Privacy > Policy Guide**.

== Third-party libraries ==

* Transformers.js 3.0.2 by Hugging Face, Apache License 2.0. Bundled unmodified in assets/vendor/transformers-3.0.2/. Human-readable source: https://github.com/huggingface/transformers.js/tree/3.0.2
* ONNX Runtime Web (included in the Transformers.js build), MIT License. Source: https://github.com/microsoft/onnxruntime

== Developers ==

* Filter `imgsearch_result_ids( int[] $ids, array $scores )`: change or reorder the product IDs returned by a search.
* Filter `imgsearch_log_search_timing( bool $log )`: write each search's duration to the PHP error log (default: off).
* Filter `imgsearch_min_score( float $min_score )`: change the minimum score set on the settings page.
* Filter `imgsearch_debug_labels( array $groups )`: change the word groups used for "Detected in your photo" (debug mode).
* JavaScript event `imgsearch:results` on `document.body` after results are shown (`detail`: `root`, `ids`, and `cropped`, true when a selected area was searched).

== Changelog ==

= 0.3.1 =
* Fix: the search box did not load its script on block themes (such as Twenty Twenty-Five).
* Fix: the database table is verified after creation. If it could not be created, the plugin retries later and shows an admin notice instead of running without it.
* New: a warning on the Image Search page when the uploads folder is not writable.
* Change: search timing is no longer logged when WP_DEBUG is on; enable it with the `imgsearch_log_search_timing` filter.

= 0.3.0 =
* New: crop box. After the first search, shoppers can draw a box around one item in their photo and search only that area (mouse, touch or keyboard).

= 0.2.0 =
* New: "Minimum score" setting (default 0.9) hides products that are not similar enough.
* New: debug details for administrators: the product image that matched (featured or gallery), how many products the minimum score hid, and "Detected in your photo".
* New: delete and trash hooks remove products from results immediately.

= 0.1.0 =
* Initial release: browser-based image indexing, `[imgsearch]` shortcode, similarity search with visibility and stock filters.

== Upgrade Notice ==

= 0.3.1 =
More reliable database setup on activation.

= 0.3.0 =
Shoppers can now search a selected area of their photo. No re-indexing needed.

= 0.2.0 =
Adds a minimum similarity score (default 0.9). Check your results after upgrading and lower the value if good matches are hidden.

= 0.1.0 =
Initial release.
