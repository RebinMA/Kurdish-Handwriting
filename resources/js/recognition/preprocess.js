/**
 * JavaScript implementation of preprocess.json, bit-identical to
 * training/khcr/preprocess.py and app/Recognition/Preprocessor.php.
 *
 * Every intermediate value is an integer below 2^53, so plain JS numbers are
 * exact; integer division is done as (a - a % b) / b.
 */

/** Exact floor division for non-negative integers. */
function idiv(a, b) {
    return (a - (a % b)) / b;
}

/** Convert preprocess.json `params` (snake_case) into the options used here. */
export function configFromJson(json) {
    const p = json.params;

    return {
        size: p.size,
        binarize: p.binarize,
        marginRatio: p.margin_ratio,
        borderRatio: p.border_ratio,
        polarityThreshold: p.polarity_threshold,
        minInkRatio: p.min_ink_ratio,
        minContrast: p.min_contrast,
        maxSide: p.max_side,
        edgeComponentRatio: p.edge_component_ratio,
    };
}

/** Composite RGBA over white, then integer luma. */
export function toGray(rgba, width, height) {
    const gray = new Uint8Array(width * height);

    for (let i = 0, j = 0; i < gray.length; i++, j += 4) {
        const a = rgba[j + 3];
        const r = idiv(rgba[j] * a + 255 * (255 - a) + 127, 255);
        const g = idiv(rgba[j + 1] * a + 255 * (255 - a) + 127, 255);
        const b = idiv(rgba[j + 2] * a + 255 * (255 - a) + 127, 255);
        gray[i] = idiv(299 * r + 587 * g + 114 * b + 500, 1000);
    }

    return gray;
}

/**
 * For each output pixel i: the first source index and the integer overlaps of
 * [i * source, (i + 1) * source) with [j * target, (j + 1) * target).
 */
export function areaWeights(source, target) {
    const result = [];

    for (let i = 0; i < target; i++) {
        const low = i * source;
        const high = (i + 1) * source;
        const first = idiv(low, target);
        const last = idiv(high - 1, target);
        const weights = [];

        for (let j = first; j <= last; j++) {
            weights.push(Math.min(high, (j + 1) * target) - Math.max(low, j * target));
        }

        result.push([first, weights]);
    }

    return result;
}

/** Exact area resampling: integer sums (divide by width * height for the mean). */
export function areaTotals(plane, width, height, outWidth, outHeight) {
    const weightsX = areaWeights(width, outWidth);
    const weightsY = areaWeights(height, outHeight);
    const horizontal = new Float64Array(height * outWidth);

    for (let y = 0; y < height; y++) {
        const offset = y * width;

        for (let i = 0; i < outWidth; i++) {
            const [start, weights] = weightsX[i];
            let sum = 0;

            for (let k = 0; k < weights.length; k++) {
                sum += weights[k] * plane[offset + start + k];
            }

            horizontal[y * outWidth + i] = sum;
        }
    }

    const totals = new Float64Array(outWidth * outHeight);

    for (let o = 0; o < outHeight; o++) {
        const [start, weights] = weightsY[o];

        for (let i = 0; i < outWidth; i++) {
            let sum = 0;

            for (let k = 0; k < weights.length; k++) {
                sum += weights[k] * horizontal[(start + k) * outWidth + i];
            }

            totals[o * outWidth + i] = sum;
        }
    }

    return totals;
}

function limitSize(gray, width, height, maxSide) {
    const longest = Math.max(width, height);

    if (longest <= maxSide) {
        return { gray, width, height };
    }

    const outWidth = Math.max(1, idiv(width * maxSide, longest));
    const outHeight = Math.max(1, idiv(height * maxSide, longest));
    const denominator = width * height;
    const totals = areaTotals(gray, width, height, outWidth, outHeight);
    const limited = new Uint8Array(totals.length);

    for (let i = 0; i < totals.length; i++) {
        limited[i] = idiv(2 * totals[i] + denominator, 2 * denominator);
    }

    return { gray: limited, width: outWidth, height: outHeight };
}

function frameWidth(width, height, ratio) {
    return Math.max(1, Math.floor(Math.min(width, height) * ratio));
}

function inFrame(x, y, width, height, frame) {
    return x < frame || x >= width - frame || y < frame || y >= height - frame;
}

/** Otsu's threshold, same evaluation order as the Python reference. Returns [t, meanInk, meanBackground] or null. */
export function otsu(histogram) {
    let total = 0;
    let sumAll = 0;

    for (let i = 0; i < 256; i++) {
        total += histogram[i];
        sumAll += i * histogram[i];
    }

    let weightB = 0;
    let sumB = 0;
    let best = -1;
    let result = null;

    for (let i = 0; i < 256; i++) {
        weightB += histogram[i];

        if (weightB === 0) {
            continue;
        }

        const weightF = total - weightB;

        if (weightF === 0) {
            break;
        }

        sumB += i * histogram[i];
        const meanB = sumB / weightB;
        const meanF = (sumAll - sumB) / weightF;
        const diff = meanB - meanF;
        const between = weightB * weightF * diff * diff;

        if (between > best) {
            best = between;
            result = [i, meanB, meanF];
        }
    }

    return result;
}

/** Remove 8-connected ink components that touch the frame and hold < ratio of all ink. */
function removeEdgeComponents(ink, width, height, frame, ratio) {
    if (ratio <= 0) {
        return ink;
    }

    const labels = new Int32Array(ink.length).fill(-1);
    const sizes = [];
    const touching = [];
    const stack = [];
    let totalInk = 0;

    for (let start = 0; start < ink.length; start++) {
        if (!ink[start] || labels[start] !== -1) {
            continue;
        }

        const label = sizes.length;
        let size = 0;
        let touches = false;
        labels[start] = label;
        stack.push(start);

        while (stack.length) {
            const index = stack.pop();
            const x = index % width;
            const y = (index - x) / width;
            size++;
            touches = touches || inFrame(x, y, width, height, frame);

            for (let dy = -1; dy <= 1; dy++) {
                const ny = y + dy;

                if (ny < 0 || ny >= height) {
                    continue;
                }

                for (let dx = -1; dx <= 1; dx++) {
                    const nx = x + dx;

                    if (nx < 0 || nx >= width) {
                        continue;
                    }

                    const neighbour = ny * width + nx;

                    if (ink[neighbour] && labels[neighbour] === -1) {
                        labels[neighbour] = label;
                        stack.push(neighbour);
                    }
                }
            }
        }

        sizes.push(size);
        touching.push(touches);
        totalInk += size;
    }

    const kept = new Uint8Array(ink.length);

    for (let i = 0; i < ink.length; i++) {
        const label = labels[i];
        kept[i] = label !== -1 && !(touching[label] && sizes[label] < ratio * totalInk) ? 1 : 0;
    }

    return kept;
}

function inkBoundingBox(ink, width, height, minRatio) {
    const minCount = Math.max(1, Math.floor(Math.max(width, height) * minRatio));
    const rows = new Int32Array(height);
    const columns = new Int32Array(width);

    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            if (ink[y * width + x]) {
                rows[y]++;
                columns[x]++;
            }
        }
    }

    const firstLast = (counts) => {
        let first = -1;
        let last = -1;

        for (let i = 0; i < counts.length; i++) {
            if (counts[i] >= minCount) {
                if (first === -1) {
                    first = i;
                }

                last = i;
            }
        }

        return [first, last];
    };

    const [y0, y1] = firstLast(rows);
    const [x0, x1] = firstLast(columns);

    return y0 === -1 || x0 === -1 ? null : [x0, y0, x1, y1];
}

function blankResult(size, inverted) {
    return { totals: new Float64Array(size * size).fill(1), denominator: 1, size, blank: true, inverted };
}

/**
 * Preprocess RGBA pixels. Returns exact integer totals and their denominator:
 * value = totals[i] / denominator, dark ink near 0 and background near 1.
 */
export function preprocessRgba(rgba, width, height, config) {
    let { gray, width: w, height: h } = limitSize(toGray(rgba, width, height), width, height, config.maxSide);

    const frame = frameWidth(w, h, config.borderRatio);
    let borderSum = 0;
    let borderCount = 0;

    for (let y = 0; y < h; y++) {
        for (let x = 0; x < w; x++) {
            if (inFrame(x, y, w, h, frame)) {
                borderSum += gray[y * w + x];
                borderCount++;
            }
        }
    }

    const inverted = borderSum < config.polarityThreshold * borderCount;

    if (inverted) {
        gray = gray.map((v) => 255 - v);
        borderSum = 255 * borderCount - borderSum;
    }

    const histogram = new Array(256).fill(0);

    for (let i = 0; i < gray.length; i++) {
        histogram[gray[i]]++;
    }

    const split = otsu(histogram);

    if (split === null || split[2] - split[1] < config.minContrast) {
        return blankResult(config.size, inverted);
    }

    const threshold = split[0];
    const rawInk = gray.map((v) => (v <= threshold ? 1 : 0));
    const ink = removeEdgeComponents(rawInk, w, h, frame, config.edgeComponentRatio);
    const bbox = inkBoundingBox(ink, w, h, config.minInkRatio);

    if (bbox === null) {
        return blankResult(config.size, inverted);
    }

    const [x0, y0, x1, y1] = bbox;
    const background = config.binarize ? 255 : idiv(2 * borderSum + borderCount, 2 * borderCount);
    const boxWidth = x1 - x0 + 1;
    const boxHeight = y1 - y0 + 1;
    const side = Math.max(boxWidth, boxHeight);
    const margin = Math.floor(side * config.marginRatio);
    const square = side + 2 * margin;
    const offsetX = margin + idiv(side - boxWidth, 2);
    const offsetY = margin + idiv(side - boxHeight, 2);
    const canvas = new Uint8Array(square * square).fill(background);

    for (let y = 0; y < boxHeight; y++) {
        for (let x = 0; x < boxWidth; x++) {
            const source = (y0 + y) * w + (x0 + x);
            let value;

            if (config.binarize) {
                value = ink[source] ? 0 : 255;
            } else {
                value = rawInk[source] && !ink[source] ? background : gray[source];
            }

            canvas[(offsetY + y) * square + offsetX + x] = value;
        }
    }

    return {
        totals: areaTotals(canvas, square, square, config.size, config.size),
        denominator: square * square * 255,
        size: config.size,
        blank: false,
        inverted,
    };
}

/** Model input: Float32Array of total / denominator, row-major [size * size]. */
export function toFloat32(result) {
    const values = new Float32Array(result.totals.length);

    for (let i = 0; i < values.length; i++) {
        values[i] = result.totals[i] / result.denominator;
    }

    return values;
}

/** SHA-256 hex of the little-endian float32 values rounded half up to 4 decimals. */
export async function checksum(result) {
    const view = new DataView(new ArrayBuffer(result.totals.length * 4));
    const doubled = 2 * result.denominator;

    for (let i = 0; i < result.totals.length; i++) {
        view.setFloat32(i * 4, idiv(2 * result.totals[i] * 10000 + result.denominator, doubled) / 10000, true);
    }

    const digest = await crypto.subtle.digest('SHA-256', view.buffer);

    return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('');
}
