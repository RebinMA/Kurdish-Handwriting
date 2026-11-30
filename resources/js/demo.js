/**
 * Kurdish handwritten character demo: draw or upload a letter, classify it on
 * the server (/demo/classify) or on this device (onnxruntime-web).
 */
import { DrawingPad } from './recognition/drawing-pad.js';
import { OnDeviceEngine } from './recognition/on-device.js';

const root = document.getElementById('demo');
const $ = (id) => document.getElementById(id);

const settings = {
    classifyUrl: root.dataset.classifyUrl,
    maxBytes: Number(root.dataset.maxKb) * 1024,
    csrfToken: document.querySelector('meta[name="csrf-token"]').content,
};

const engine = new OnDeviceEngine({
    modelUrl: root.dataset.modelUrl,
    labelsUrl: root.dataset.labelsUrl,
    preprocessUrl: root.dataset.preprocessUrl,
    modelVersion: root.dataset.modelVersion,
});

const AUTO_CLASSIFY_DELAY_MS = 400;
const ACCEPTED_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

let mode = localStorage.getItem('khcr-mode') === 'on-device' ? 'on-device' : 'server';
let upload = null; // { file, url } when an uploaded image is the current input
let autoTimer = null;
let requestId = 0;

const pad = new DrawingPad($('pad'), {
    lineWidth: Number($('stroke-width').value),
    onStrokeEnd: () => scheduleClassify(),
    onChange: () => {
        clearUpload();
        updateButtons();

        if (pad.isEmpty) {
            showResult(null);
        }
    },
});

function showError(message) {
    $('error').textContent = message;
    $('error').classList.toggle('hidden', !message);
}

function updateButtons() {
    const hasInput = upload !== null || !pad.isEmpty;
    $('classify').disabled = !hasInput;
    $('undo').disabled = pad.isEmpty;
    $('clear').disabled = !hasInput;
}

function setBusy(busy) {
    $('spinner').classList.toggle('hidden', !busy);
    root.toggleAttribute('data-busy', busy);
}

/* ----- Mode switch and offline handling ----- */

function setMode(next) {
    if (next === 'server' && !navigator.onLine) {
        next = 'on-device';
    }

    mode = next;
    localStorage.setItem('khcr-mode', mode);

    for (const input of document.querySelectorAll('input[name="mode"]')) {
        input.checked = input.value === mode;
    }

    if (mode === 'on-device') {
        prepareOnDevice();
    }
}

function updateOnlineState() {
    const offline = !navigator.onLine;
    $('mode-server').disabled = offline;
    $('offline-note').classList.toggle('hidden', !offline);

    if (offline && mode === 'server') {
        setMode('on-device');
    }
}

function prepareOnDevice() {
    const progress = $('download');
    const bar = $('download-bar');
    const label = $('download-label');
    let shown = false;

    const showProgress = (loaded, total) => {
        if (!shown) {
            progress.classList.remove('hidden');
            shown = true;
        }

        const percent = total ? Math.round((loaded / total) * 100) : null;
        bar.style.width = `${percent ?? 100}%`;
        label.textContent = percent === null
            ? `Downloading the model: ${(loaded / 1e6).toFixed(1)} MB`
            : `Downloading the model: ${percent}% of ${(total / 1e6).toFixed(1)} MB`;
    };

    return engine
        .load(showProgress)
        .then(() => {
            progress.classList.add('hidden');
            $('device-ready').classList.remove('hidden');
        })
        .catch((error) => {
            progress.classList.add('hidden');
            showError(`On-device mode is unavailable: ${error.message}`);
        });
}

/* ----- Input: drawing, upload, paste ----- */

function clearUpload() {
    if (!upload) {
        return;
    }

    URL.revokeObjectURL(upload.url);
    upload = null;
    $('upload-preview').classList.add('hidden');
    $('pad').classList.remove('hidden');
}

function selectFile(file) {
    showError('');

    if (!file) {
        return;
    }

    if (!ACCEPTED_TYPES.includes(file.type)) {
        showError('Please choose a PNG, JPG or WebP image.');

        return;
    }

    if (file.size > settings.maxBytes) {
        showError(`The image is too large. The limit is ${Math.round(settings.maxBytes / 1024 / 1024)} MB.`);

        return;
    }

    pad.strokes = [];
    pad.redraw();
    clearUpload();
    upload = { file, url: URL.createObjectURL(file) };
    $('upload-image').src = upload.url;
    $('upload-preview').classList.remove('hidden');
    $('pad').classList.add('hidden');
    updateButtons();
    classify();
}

async function imageDataFromFile(file) {
    const bitmap = await createImageBitmap(file, {
        imageOrientation: 'from-image',
        premultiplyAlpha: 'none',
        colorSpaceConversion: 'none',
    });
    const canvas = new OffscreenCanvas(bitmap.width, bitmap.height);
    const context = canvas.getContext('2d', { willReadFrequently: true });
    context.drawImage(bitmap, 0, 0);
    bitmap.close();

    return context.getImageData(0, 0, canvas.width, canvas.height);
}

/* ----- Classification ----- */

function scheduleClassify() {
    clearTimeout(autoTimer);
    autoTimer = setTimeout(classify, AUTO_CLASSIFY_DELAY_MS);
}

async function classifyOnServer() {
    const body = new FormData();
    body.append('file', upload ? upload.file : await pad.toBlob(), upload ? upload.file.name : 'drawing.png');
    body.append('top_k', '3');

    const started = performance.now();
    const response = await fetch(settings.classifyUrl, {
        method: 'POST',
        body,
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': settings.csrfToken },
    });
    const json = await response.json().catch(() => null);

    if (!response.ok) {
        throw new Error(json?.error?.message ?? `The server answered ${response.status}.`);
    }

    return { ...json.data, round_trip_ms: Math.round(performance.now() - started) };
}

async function classifyOnDevice() {
    await prepareOnDevice();
    const imageData = upload ? await imageDataFromFile(upload.file) : pad.imageData();

    return engine.classify(imageData.data, imageData.width, imageData.height, 3);
}

async function classify() {
    clearTimeout(autoTimer);

    if (!upload && pad.isEmpty) {
        return;
    }

    const id = ++requestId;
    showError('');
    setBusy(true);

    try {
        const result = mode === 'server' ? await classifyOnServer() : await classifyOnDevice();

        if (id === requestId) {
            showResult(result);
        }
    } catch (error) {
        if (id === requestId) {
            showError(error.message);
        }
    } finally {
        if (id === requestId) {
            setBusy(false);
        }
    }
}

function showResult(result) {
    $('result').classList.toggle('hidden', !result);

    if (!result) {
        return;
    }

    const [top] = result.predictions;
    $('top-letter').textContent = top.letter;
    $('top-class').textContent = `Class ${top.class}`;

    const list = $('bars');
    list.replaceChildren(
        ...result.predictions.map((prediction) => {
            const item = document.createElement('li');
            item.className = 'grid grid-cols-[2.5rem_1fr_3.5rem] items-center gap-3';
            item.dataset.class = prediction.class;

            const letter = document.createElement('span');
            letter.className = 'font-naskh text-2xl leading-none text-center';
            letter.dir = 'rtl';
            letter.lang = 'ckb';
            letter.textContent = prediction.letter;

            const track = document.createElement('span');
            track.className = 'h-3 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-800';
            const fill = document.createElement('span');
            fill.className = 'block h-full rounded-full bg-zinc-900 dark:bg-zinc-100';
            fill.style.width = `${(prediction.probability * 100).toFixed(1)}%`;
            track.append(fill);

            const value = document.createElement('span');
            value.className = 'text-right text-sm tabular-nums';
            value.textContent = `${(prediction.probability * 100).toFixed(1)}%`;

            item.append(letter, track, value);

            return item;
        }),
    );

    const modeName = result.mode === 'server' ? 'Server' : 'On-device';
    const roundTrip = result.round_trip_ms !== undefined ? ` (round trip ${result.round_trip_ms} ms)` : '';
    $('timing').textContent = `${modeName} · ${result.duration_ms} ms${roundTrip} · ${result.model_version}`;
    root.dataset.lastMode = result.mode;
}

/* ----- Wiring ----- */

for (const input of document.querySelectorAll('input[name="mode"]')) {
    input.addEventListener('change', () => {
        setMode(input.value);
        classify();
    });
}

$('stroke-width').addEventListener('input', (event) => pad.setLineWidth(Number(event.target.value)));
$('undo').addEventListener('click', () => {
    pad.undo();
    scheduleClassify();
});
$('clear').addEventListener('click', () => {
    clearUpload();
    pad.clear();
});
$('classify').addEventListener('click', classify);
$('file').addEventListener('change', (event) => selectFile(event.target.files[0]));

$('dropzone').addEventListener('dragover', (event) => {
    event.preventDefault();
    $('dropzone').setAttribute('data-dragging', '');
});
$('dropzone').addEventListener('dragleave', () => $('dropzone').removeAttribute('data-dragging'));
$('dropzone').addEventListener('drop', (event) => {
    event.preventDefault();
    $('dropzone').removeAttribute('data-dragging');
    selectFile(event.dataTransfer.files[0]);
});

document.addEventListener('paste', (event) => {
    const item = [...event.clipboardData.items].find((entry) => entry.kind === 'file' && entry.type.startsWith('image/'));

    if (item) {
        event.preventDefault();
        selectFile(item.getAsFile());
    }
});

window.addEventListener('online', updateOnlineState);
window.addEventListener('offline', updateOnlineState);

// Offline support: precache the page, assets and model (production builds only).
if ('serviceWorker' in navigator && import.meta.env.PROD) {
    navigator.serviceWorker.register(root.dataset.serviceWorkerUrl).catch(() => {});
}

updateOnlineState();
setMode(mode);
updateButtons();
root.dataset.ready = '';
