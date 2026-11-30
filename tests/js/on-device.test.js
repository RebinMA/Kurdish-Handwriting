import { existsSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import * as ort from 'onnxruntime-web/wasm';
import { beforeAll, describe, expect, it } from 'vite-plus/test';
import { topPredictions } from '../../resources/js/recognition/labels.js';
import { configFromJson, preprocessRgba, toFloat32 } from '../../resources/js/recognition/preprocess.js';
import { labels, manifest, preprocessJson, readPng, root } from './golden.js';

const modelPath = resolve(root, 'public/models/khcr-v2.onnx');
const config = configFromJson(preprocessJson);
let session;

describe.skipIf(!existsSync(modelPath))('on-device inference (onnxruntime-web, WASM)', () => {
    beforeAll(async () => {
        ort.env.wasm.numThreads = 1;
        ort.env.wasm.wasmBinary = readFileSync(resolve(root, 'node_modules/onnxruntime-web/dist/ort-wasm-simd-threaded.wasm'));
        session = await ort.InferenceSession.create(readFileSync(modelPath), { executionProviders: ['wasm'] });
    });

    it.each(manifest.samples.map((sample) => [sample.name, sample]))('%s gives the golden top-3', async (_name, sample) => {
        const { rgba, width, height } = readPng(sample.image);
        const input = toFloat32(preprocessRgba(rgba, width, height, config));
        const outputs = await session.run({ input: new ort.Tensor('float32', input, [1, config.size, config.size, 1]) });
        const predictions = topPredictions(Array.from(outputs.logits.data), labels, 3);

        expect(predictions[0].class).toBe(sample.top3[0].class);
        expect(predictions.map((p) => p.class)).toEqual(sample.top3.map((p) => p.class));

        predictions.forEach((prediction, i) => {
            expect(Math.abs(prediction.probability - sample.top3[i].probability)).toBeLessThan(1e-4);
        });
    });
});
