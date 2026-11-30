/**
 * Kurdish handwriting demo.
 *
 * - "One letter": draw or upload a letter and see the top three guesses.
 * - "Write text": write letter by letter; each letter is recognised after a short
 *   pause, added to the text and the canvas clears for the next one.
 *
 * Recognition runs in the browser (onnxruntime-web). Server mode (/demo/classify)
 * is only offered when the page enables it.
 */
import { DrawingPad } from './recognition/drawing-pad.js';
import { TextComposer } from './recognition/text-composer.js';

const root = document.getElementById('demo');
const $ = (id) => document.getElementById(id);

const serverModeEnabled = root.dataset.serverMode === 'true';
const settings = {
    classifyUrl: root.dataset.classifyUrl,
    maxBytes: Number(root.dataset.maxKb) * 1024,
    csrfToken: document.querySelector('meta[name="csrf-token"]').content,
};

/*
 * Nothing heavy loads with the page: onnxruntime-web, the model and its WASM
 * file are fetched on first use (the first pen-down, an upload, or choosing
 * on-device mode). The service worker is registered after that, so offline
 * support starts once the model is on the device.
 */
let enginePromise = null;

function getEngine() {
    enginePromise ??= import('./recognition/on-device.js').then(
        ({ OnDeviceEngine }) =>
            new OnDeviceEngine({
                modelUrl: root.dataset.modelUrl,
                labelsUrl: root.dataset.labelsUrl,
                preprocessUrl: root.dataset.preprocessUrl,
                modelVersion: root.dataset.modelVersion,
            }),
    );

    return enginePromise;
}

let serviceWorkerRegistered = false;

function registerServiceWorker() {
    if (serviceWorkerRegistered || !('serviceWorker' in navigator) || !import.meta.env.PROD) {
        return;
    }

    serviceWorkerRegistered = true;
    navigator.serviceWorker.register(root.dataset.serviceWorkerUrl).catch(() => {});
}

const LETTER_DELAY_MS = 400; // "One letter": classify this long after the last stroke
const WRITE_DELAY_MS = 900; // "Write text": commit the letter this long after the last stroke
const ACCEPTED_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

let mode = serverModeEnabled && localStorage.getItem('khcr-mode') === 'server' ? 'server' : 'on-device';
let tab = localStorage.getItem('khcr-tab') === 'write' ? 'write' : 'letter';
let upload = null; // { file, url } when an uploaded image is the current input
let timer = null;
let requestId = 0;
const composer = new TextComposer();

const pad = new DrawingPad($('pad'), {
    lineWidth: Number($('stroke-width').value),
    onStrokeStart: () => {
        cancelTimer();

        if (mode === 'on-device') {
            prepareOnDevice();
        }
    },
    onStrokeEnd: () => (tab === 'write' ? scheduleCommit() : scheduleClassify()),
    onChange: () => {
        clearUpload();
        updateButtons();

        if (pad.isEmpty && tab === 'letter') {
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

function cancelTimer() {
    clearTimeout(timer);
    $('commit-bar').classList.add('hidden');
}

/* ----- Tabs ----- */

function setTab(next) {
    tab = next;
    localStorage.setItem('khcr-tab', tab);
    cancelTimer();
    clearUpload();
    pad.clear();
    showError('');

    for (const button of document.querySelectorAll('[role="tab"][data-tab]')) {
        button.setAttribute('aria-selected', String(button.dataset.tab === tab));
    }

    $('workspace').dataset.activeTab = tab;
    $('writer').classList.toggle('hidden', tab !== 'write');
    $('letter-only').classList.toggle('hidden', tab !== 'letter');
    $('result').classList.add('hidden');
    $('classify-label').textContent = tab === 'write' ? 'Add letter' : 'Classify';
}

/* ----- Where the model runs ----- */

function setMode(next, { load = true } = {}) {
    if (next === 'server' && (!serverModeEnabled || !navigator.onLine)) {
        next = 'on-device';
    }

    mode = next;
    localStorage.setItem('khcr-mode', mode);

    for (const input of document.querySelectorAll('input[name="mode"]')) {
        input.checked = input.value === mode;
    }

    if (mode === 'on-device' && load) {
        prepareOnDevice();
    }
}

function updateOnlineState() {
    if (!serverModeEnabled) {
        return;
    }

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

    return getEngine()
        .then((engine) => engine.load(showProgress))
        .then(() => {
            progress.classList.add('hidden');
            $('device-ready').classList.remove('hidden');
            registerServiceWorker();
        })
        .catch((error) => {
            progress.classList.add('hidden');
            showError(`The model could not be loaded: ${error.message}`);
        });
}

/* ----- Input: upload and paste ("One letter" only) ----- */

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

    if (!file || tab !== 'letter') {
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

/* ----- Recognition ----- */

async function predictOnServer() {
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

async function predictOnDevice() {
    await prepareOnDevice();
    const imageData = upload ? await imageDataFromFile(upload.file) : pad.imageData();

    return (await getEngine()).classify(imageData.data, imageData.width, imageData.height, 3);
}

function predict() {
    return mode === 'server' ? predictOnServer() : predictOnDevice();
}

/** Run a prediction, ignoring results that a newer request has overtaken. */
async function run(handle) {
    const id = ++requestId;
    showError('');
    setBusy(true);

    try {
        const result = await predict();

        if (id === requestId) {
            handle(result);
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

/* ----- "One letter" ----- */

function scheduleClassify() {
    cancelTimer();
    timer = setTimeout(classify, LETTER_DELAY_MS);
}

function classify() {
    cancelTimer();

    if (!upload && pad.isEmpty) {
        return Promise.resolve();
    }

    return run(showResult);
}

function predictionBars(predictions) {
    return predictions.map((prediction) => {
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
    });
}

function timing(result) {
    const modeName = result.mode === 'server' ? 'Server' : 'On-device';
    const roundTrip = result.round_trip_ms !== undefined ? ` (round trip ${result.round_trip_ms} ms)` : '';

    return `${modeName} · ${result.duration_ms} ms${roundTrip} · ${result.model_version}`;
}

function showResult(result) {
    $('result').classList.toggle('hidden', !result);

    if (!result) {
        return;
    }

    const [top] = result.predictions;
    $('top-letter').textContent = top.letter;
    $('top-class').textContent = `Class ${top.class}`;
    $('bars').replaceChildren(...predictionBars(result.predictions));
    $('timing').textContent = timing(result);
    root.dataset.lastMode = result.mode;
}

/* ----- "Write text" ----- */

function scheduleCommit() {
    cancelTimer();
    const bar = $('commit-bar');
    const fill = $('commit-bar-fill');
    bar.classList.remove('hidden');
    fill.style.transition = 'none';
    fill.style.width = '100%';
    fill.getBoundingClientRect();
    fill.style.transition = `width ${WRITE_DELAY_MS}ms linear`;
    fill.style.width = '0%';
    timer = setTimeout(commitLetter, WRITE_DELAY_MS);
}

function commitLetter() {
    cancelTimer();

    if (pad.isEmpty) {
        return Promise.resolve();
    }

    return run((result) => {
        $('text').value = composer.insert(result.predictions);
        showSuggestions(result.predictions);
        $('writer-timing').textContent = timing(result);
        pad.clear();
    });
}

function showSuggestions(predictions) {
    const chips = predictions.map((prediction, index) => {
        const chip = document.createElement('button');
        chip.type = 'button';
        chip.dir = 'rtl';
        chip.lang = 'ckb';
        chip.className = 'min-h-11 min-w-14 rounded-lg border px-3 font-naskh text-2xl leading-none aria-pressed:border-zinc-900 aria-pressed:bg-zinc-900 aria-pressed:text-white dark:aria-pressed:border-zinc-100 dark:aria-pressed:bg-zinc-100 dark:aria-pressed:text-zinc-900 border-zinc-300 dark:border-zinc-700';
        chip.textContent = prediction.letter;
        chip.title = `Class ${prediction.class}, ${(prediction.probability * 100).toFixed(1)}%`;
        chip.setAttribute('aria-pressed', String(index === 0));
        chip.dataset.class = prediction.class;
        chip.addEventListener('click', () => {
            $('text').value = composer.replaceLast(prediction);

            for (const other of $('suggestions').children) {
                other.setAttribute('aria-pressed', String(other === chip));
            }
        });

        return chip;
    });

    $('suggestions').replaceChildren(...chips);
}

function editText(update) {
    $('text').value = update();
    $('suggestions').replaceChildren();
}

/* ----- Wiring ----- */

for (const button of document.querySelectorAll('[role="tab"][data-tab]')) {
    button.addEventListener('click', () => setTab(button.dataset.tab));
}

for (const input of document.querySelectorAll('input[name="mode"]')) {
    input.addEventListener('change', () => {
        setMode(input.value);

        if (tab === 'letter') {
            classify();
        }
    });
}

$('stroke-width').addEventListener('input', (event) => pad.setLineWidth(Number(event.target.value)));
$('undo').addEventListener('click', () => {
    pad.undo();

    if (tab === 'write') {
        cancelTimer();
    } else {
        scheduleClassify();
    }
});
$('clear').addEventListener('click', () => {
    cancelTimer();
    clearUpload();
    pad.clear();
});
$('classify').addEventListener('click', () => (tab === 'write' ? commitLetter() : classify()));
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
    if (event.target === $('text')) {
        return;
    }

    const item = [...event.clipboardData.items].find((entry) => entry.kind === 'file' && entry.type.startsWith('image/'));

    if (item) {
        event.preventDefault();
        selectFile(item.getAsFile());
    }
});

$('text').addEventListener('input', () => composer.setText($('text').value));
$('space').addEventListener('click', () => editText(() => composer.space()));
$('backspace').addEventListener('click', () => editText(() => composer.backspace()));
$('clear-text').addEventListener('click', () => editText(() => composer.clear()));
$('copy-text').addEventListener('click', async () => {
    await navigator.clipboard.writeText($('text').value).catch(() => {});
    $('copy-text').textContent = 'Copied';
    setTimeout(() => ($('copy-text').textContent = 'Copy'), 1200);
});

window.addEventListener('online', updateOnlineState);
window.addEventListener('offline', updateOnlineState);

// A returning visitor whose model is already cached keeps the service worker up to date.
if ('serviceWorker' in navigator && navigator.serviceWorker.controller) {
    registerServiceWorker();
}

updateOnlineState();
setMode(mode, { load: false });
setTab(tab);
updateButtons();
root.dataset.ready = '';
