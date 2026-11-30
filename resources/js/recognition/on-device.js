/**
 * On-device mode: onnxruntime-web (WASM backend) with the JS port of preprocess.json.
 * The model, labels and WASM file are fetched once; the service worker caches them.
 */
import * as ort from 'onnxruntime-web/wasm';
import wasmUrl from 'onnxruntime-web/ort-wasm-simd-threaded.wasm?url';
import { topPredictions } from './labels.js';
import { configFromJson, preprocessRgba, toFloat32 } from './preprocess.js';

// No cross-origin isolation on this page, so no WASM threads: run on one thread.
ort.env.wasm.numThreads = 1;
ort.env.wasm.wasmPaths = { wasm: wasmUrl };

export { wasmUrl };

/** Fetch a URL as bytes, reporting (loaded, total) as it streams. */
export async function fetchWithProgress(url, onProgress = () => {}) {
    const response = await fetch(url);

    if (!response.ok) {
        throw new Error(`Could not download ${url} (${response.status}).`);
    }

    const total = Number(response.headers.get('Content-Length')) || 0;

    if (!response.body) {
        const bytes = new Uint8Array(await response.arrayBuffer());
        onProgress(bytes.length, bytes.length);

        return bytes;
    }

    const reader = response.body.getReader();
    const chunks = [];
    let loaded = 0;

    for (;;) {
        const { done, value } = await reader.read();

        if (done) {
            break;
        }

        chunks.push(value);
        loaded += value.length;
        onProgress(loaded, total);
    }

    const bytes = new Uint8Array(loaded);
    let offset = 0;

    for (const chunk of chunks) {
        bytes.set(chunk, offset);
        offset += chunk.length;
    }

    return bytes;
}

async function fetchJson(url) {
    const response = await fetch(url);

    if (!response.ok) {
        throw new Error(`Could not download ${url} (${response.status}).`);
    }

    return response.json();
}

export class OnDeviceEngine {
    constructor({ modelUrl, labelsUrl, preprocessUrl, modelVersion }) {
        this.urls = { modelUrl, labelsUrl, preprocessUrl };
        this.modelVersion = modelVersion;
        this.loading = null;
    }

    /** Download everything once; later calls reuse the same promise. */
    load(onProgress) {
        this.loading ??= (async () => {
            const [preprocessJson, labels, model] = await Promise.all([
                fetchJson(this.urls.preprocessUrl),
                fetchJson(this.urls.labelsUrl),
                fetchWithProgress(this.urls.modelUrl, onProgress),
            ]);

            this.config = configFromJson(preprocessJson);
            this.labels = labels;
            this.session = await ort.InferenceSession.create(model, { executionProviders: ['wasm'] });
        })().catch((error) => {
            this.loading = null;
            throw error;
        });

        return this.loading;
    }

    /** Classify RGBA pixels (e.g. ImageData.data). */
    async classify(rgba, width, height, topK = 3) {
        await this.load();
        const started = performance.now();
        const size = this.config.size;
        const preprocessed = preprocessRgba(rgba, width, height, this.config);

        if (preprocessed.blank) {
            throw new Error('No handwriting was found in the image.');
        }

        const input = toFloat32(preprocessed);
        const outputs = await this.session.run({ input: new ort.Tensor('float32', input, [1, size, size, 1]) });

        return {
            predictions: topPredictions(Array.from(outputs.logits.data), this.labels, topK),
            duration_ms: Math.round(performance.now() - started),
            model_version: this.modelVersion,
            mode: 'on-device',
        };
    }
}
