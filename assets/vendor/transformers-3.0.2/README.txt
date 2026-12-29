Transformers.js 3.0.2 (browser build), bundled unmodified.

Package:  @huggingface/transformers@3.0.2 (npm)
Source:   https://github.com/huggingface/transformers.js/tree/3.0.2
          Human-readable source of transformers.min.js: dist/transformers.js in the npm package,
          or src/ in the repository above.
License:  Apache-2.0 (see LICENSE). Includes ONNX Runtime Web (MIT, https://github.com/microsoft/onnxruntime).

Files:
  transformers.min.js               dist/transformers.min.js
  ort-wasm-simd-threaded.jsep.wasm  dist/ort-wasm-simd-threaded.jsep.wasm (ONNX Runtime Web, MIT,
                                    the engine that runs the model; required, no JavaScript alternative)

The plugin loads both files from this folder; nothing is loaded from a CDN.
The CLIP model weights (Xenova/clip-vit-base-patch32) are downloaded by the visitor's
browser from huggingface.co on first use and cached by the browser.
