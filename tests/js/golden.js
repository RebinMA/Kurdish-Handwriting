import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { PNG } from 'pngjs';

export const root = resolve(import.meta.dirname, '../..');
export const goldenDir = resolve(root, 'shared/golden');
export const manifest = JSON.parse(readFileSync(resolve(goldenDir, 'manifest.json'), 'utf8'));
export const preprocessJson = JSON.parse(readFileSync(resolve(root, 'public/models/preprocess.json'), 'utf8'));
export const labels = JSON.parse(readFileSync(resolve(root, 'public/models/labels.json'), 'utf8'));

/** Decode a golden PNG to RGBA (lossless, the same pixels PIL saw). */
export function readPng(name) {
    const png = PNG.sync.read(readFileSync(resolve(goldenDir, name)));

    return { rgba: png.data, width: png.width, height: png.height };
}

/** Read a little-endian float32 .npy array written by numpy. */
export function readNpy(name) {
    const bytes = readFileSync(resolve(goldenDir, name));
    const headerLength = bytes.readUInt16LE(8);
    const data = bytes.subarray(10 + headerLength);

    return new Float32Array(data.buffer.slice(data.byteOffset, data.byteOffset + data.byteLength));
}
