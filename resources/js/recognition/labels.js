/**
 * Softmax and top-k over the model's logits, labelled from labels.json.
 */

/** Numerically stable softmax. */
export function softmax(logits) {
    const max = Math.max(...logits);
    const exps = Array.from(logits, (value) => Math.exp(value - max));
    const sum = exps.reduce((a, b) => a + b, 0);

    return exps.map((value) => value / sum);
}

/** The top k predictions, most probable first (ties: lower index first). */
export function topPredictions(logits, labels, k = 3) {
    const probabilities = softmax(logits);

    return probabilities
        .map((probability, index) => ({ index, probability }))
        .sort((a, b) => b.probability - a.probability || a.index - b.index)
        .slice(0, k)
        .map(({ index, probability }) => ({
            index,
            class: labels[index].class,
            letter: labels[index].letter,
            probability,
        }));
}
