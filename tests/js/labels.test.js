import { describe, expect, it } from 'vite-plus/test';
import { softmax, topPredictions } from '../../resources/js/recognition/labels.js';
import { labels } from './golden.js';

describe('labels', () => {
    it('has 35 entries in model output order', () => {
        expect(labels).toHaveLength(35);
        expect(labels.map((entry) => entry.index)).toEqual([...Array(35).keys()]);
    });

    it('softmax sums to one and keeps the order', () => {
        const probabilities = softmax([1, 3, 2]);

        expect(probabilities.reduce((a, b) => a + b, 0)).toBeCloseTo(1, 12);
        expect(probabilities[1]).toBeGreaterThan(probabilities[2]);
    });

    it('returns the top k, most probable first', () => {
        const logits = new Array(35).fill(0);
        logits[2] = 5;
        logits[4] = 3;
        logits[3] = 2;

        expect(topPredictions(logits, labels, 3).map((p) => p.class)).toEqual(['03', '05', '04']);
        expect(topPredictions(logits, labels, 3)[0].letter).toBe('ب');
    });
});
