import { describe, expect, it } from 'vite-plus/test';
import { areaWeights, checksum, configFromJson, otsu, preprocessRgba, toFloat32 } from '../../resources/js/recognition/preprocess.js';
import { manifest, preprocessJson, readNpy, readPng } from './golden.js';

const config = configFromJson(preprocessJson);

describe('golden vectors', () => {
    it.each(manifest.samples.map((sample) => [sample.name, sample]))('%s matches the Python checksum', async (_name, sample) => {
        const { rgba, width, height } = readPng(sample.image);
        const result = preprocessRgba(rgba, width, height, config);

        expect(result.blank).toBe(sample.blank);
        expect(result.inverted).toBe(sample.inverted);

        const values = toFloat32(result);
        const expected = readNpy(sample.array);
        let maxDifference = 0;

        for (let i = 0; i < values.length; i++) {
            maxDifference = Math.max(maxDifference, Math.abs(values[i] - expected[i]));
        }

        expect(maxDifference).toBeLessThan(1e-6);
        expect(await checksum(result)).toBe(sample.sha256);
    });
});

describe('building blocks', () => {
    it('area weights sum to the source length per output pixel', () => {
        for (const [source, target] of [[460, 64], [37, 64], [5, 3]]) {
            for (const [, weights] of areaWeights(source, target)) {
                expect(weights.reduce((a, b) => a + b, 0)).toBe(source);
            }
        }
    });

    it('otsu splits a bimodal histogram', () => {
        const histogram = new Array(256).fill(0);
        histogram[20] = 100;
        histogram[230] = 900;
        const [threshold, ink, background] = otsu(histogram);

        expect(threshold).toBeGreaterThanOrEqual(20);
        expect(threshold).toBeLessThan(230);
        expect([ink, background]).toEqual([20, 230]);
    });

    it('returns a blank, all-background image for an empty canvas', () => {
        const rgba = new Uint8ClampedArray(50 * 50 * 4).fill(255);
        const result = preprocessRgba(rgba, 50, 50, config);

        expect(result.blank).toBe(true);
        expect(Array.from(toFloat32(result)).every((v) => v === 1)).toBe(true);
    });
});
