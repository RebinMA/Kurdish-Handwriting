@php
    $pageTitle = 'Kurdish Handwriting Recognition | ناسینەوەی پیتی دەستنووسی کوردی';
    $pageDescription = 'Write Central Kurdish (Sorani) letters with your finger, a pen or the mouse and turn them into text. Free, private and offline: the model runs in your browser.';
    $structuredData = [
        '@context' => 'https://schema.org',
        '@type' => 'WebApplication',
        'name' => 'Kurdish Handwriting Recognition',
        'alternateName' => ['ناسینەوەی پیتی دەستنووسی کوردی', 'Sorani handwriting recognition'],
        'url' => $canonicalUrl,
        'description' => $pageDescription,
        'applicationCategory' => 'UtilitiesApplication',
        'operatingSystem' => 'Any',
        'browserRequirements' => 'Requires JavaScript and WebAssembly',
        'inLanguage' => ['ckb', 'en'],
        'isAccessibleForFree' => true,
        'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD'],
        'image' => $shareImageUrl,
        'author' => ['@type' => 'Person', 'name' => 'Rebin', 'url' => 'https://github.com/RebinMA'],
        'isBasedOn' => [
            '@type' => 'Dataset',
            'name' => 'An extensive dataset of handwritten central Kurdish isolated characters',
            'url' => 'https://doi.org/10.17632/f8z9jts5nb.3',
            'license' => 'https://creativecommons.org/licenses/by/4.0/',
        ],
        'citation' => [
            '@type' => 'ScholarlyArticle',
            'name' => 'An extensive dataset of handwritten central Kurdish isolated characters',
            'url' => 'https://doi.org/10.1016/j.dib.2021.107479',
        ],
    ];
    $linkClass = 'underline underline-offset-2 hover:text-zinc-900 dark:hover:text-zinc-100';
    $buttonClass = 'inline-flex min-h-11 items-center justify-center gap-2 rounded-lg border border-zinc-300 px-4 text-sm font-medium hover:bg-zinc-100 disabled:cursor-not-allowed disabled:opacity-40 dark:border-zinc-700 dark:hover:bg-zinc-800';
    $tabClass = 'min-h-11 rounded-lg px-3 font-medium aria-selected:bg-white aria-selected:shadow-sm dark:aria-selected:bg-zinc-950';
@endphp
<!DOCTYPE html>
<html lang="en" dir="ltr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $pageTitle }}</title>
        <meta name="description" content="{{ $pageDescription }}">
        <meta name="robots" content="index, follow, max-image-preview:large">
        <link rel="canonical" href="{{ $canonicalUrl }}">

        <meta property="og:type" content="website">
        <meta property="og:site_name" content="Kurdish Handwriting Recognition">
        <meta property="og:title" content="{{ $pageTitle }}">
        <meta property="og:description" content="{{ $pageDescription }}">
        <meta property="og:url" content="{{ $canonicalUrl }}">
        <meta property="og:image" content="{{ $shareImageUrl }}">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
        <meta property="og:image:alt" content="Kurdish handwriting recognition: ناسینەوەی پیتی دەستنووسی کوردی">
        <meta property="og:locale" content="en_US">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:title" content="{{ $pageTitle }}">
        <meta name="twitter:description" content="{{ $pageDescription }}">
        <meta name="twitter:image" content="{{ $shareImageUrl }}">

        <script type="application/ld+json">@json($structuredData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG)</script>

        <meta name="theme-color" content="#fafafa" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="#09090b" media="(prefers-color-scheme: dark)">
        <link rel="manifest" href="/site.webmanifest">
        <link rel="icon" href="/icon-192.png" type="image/png">
        <link rel="apple-touch-icon" href="/icon-192.png">

        @fonts
        @vite(['resources/css/demo.css', 'resources/js/demo.js'])
    </head>
    <body class="min-h-screen bg-zinc-50 font-sans text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100">
        <main id="demo" class="mx-auto flex max-w-3xl flex-col gap-8 px-4 py-10 sm:py-16"
              data-server-mode="{{ $serverModeEnabled ? 'true' : 'false' }}"
              data-classify-url="{{ route('demo.classify') }}"
              data-max-kb="{{ $maxUploadKb }}"
              data-model-url="{{ $modelUrl }}"
              data-labels-url="{{ $labelsUrl }}"
              data-preprocess-url="{{ $preprocessUrl }}"
              data-model-version="{{ $modelVersion }}"
              data-service-worker-url="{{ route('service-worker', absolute: false) }}">
            <header class="space-y-2 text-center">
                <h1 class="space-y-1">
                    <span class="block font-naskh text-4xl font-semibold leading-relaxed" dir="rtl" lang="ckb">ناسینەوەی پیتی دەستنووسی کوردی</span>
                    <span class="block text-lg font-medium">Kurdish handwriting recognition</span>
                </h1>
                <p class="text-sm text-zinc-500 dark:text-zinc-400">
                    Write Central Kurdish (Sorani) letters with your finger, a pen or the mouse. Recognise one letter, or write text letter by letter.
                </p>
            </header>

            <section class="space-y-5 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm sm:p-6 dark:border-zinc-800 dark:bg-zinc-900">
                <div role="tablist" aria-label="What to do" class="grid grid-cols-2 gap-1 rounded-xl bg-zinc-100 p-1 dark:bg-zinc-800">
                    <button type="button" role="tab" data-tab="letter" aria-selected="true" aria-controls="letter-only" class="{{ $tabClass }}">One letter</button>
                    <button type="button" role="tab" data-tab="write" aria-selected="false" aria-controls="writer" class="{{ $tabClass }}">Write text</button>
                </div>

                <div class="space-y-2">
                    @if ($serverModeEnabled)
                        <fieldset class="space-y-2">
                            <legend class="text-sm font-medium">Where the model runs</legend>
                            <div class="grid grid-cols-2 gap-1 rounded-xl bg-zinc-100 p-1 dark:bg-zinc-800">
                                @foreach (['server' => ['Server', 'Laravel runs the model'], 'on-device' => ['On-device', 'Your browser runs it, works offline']] as $value => [$label, $hint])
                                    <label class="cursor-pointer rounded-lg px-3 py-2 text-center has-checked:bg-white has-checked:shadow-sm has-disabled:cursor-not-allowed has-disabled:opacity-40 dark:has-checked:bg-zinc-950">
                                        <input type="radio" name="mode" value="{{ $value }}" id="mode-{{ $value }}" class="sr-only">
                                        <span class="block font-medium">{{ $label }}</span>
                                        <span class="block text-xs text-zinc-500 dark:text-zinc-400">{{ $hint }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <p id="offline-note" role="status" class="hidden text-sm text-amber-700 dark:text-amber-400">
                                You are offline, so server mode is off. On-device mode keeps working.
                            </p>
                        </fieldset>
                    @else
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Runs entirely in your browser: your writing never leaves this device, and it works offline.</p>
                    @endif
                    <div id="download" class="hidden space-y-1" role="status">
                        <div class="h-1.5 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-800">
                            <div id="download-bar" class="h-full w-0 rounded-full bg-zinc-900 transition-[width] dark:bg-zinc-100"></div>
                        </div>
                        <p id="download-label" class="text-xs text-zinc-500 dark:text-zinc-400">Downloading the model…</p>
                    </div>
                    <p id="device-ready" class="hidden text-xs text-zinc-500 dark:text-zinc-400">The model is on this device.</p>
                </div>

                <div id="workspace" data-active-tab="letter" class="grid gap-5 sm:grid-cols-[minmax(0,1fr)_14rem] sm:data-[active-tab=write]:grid-cols-2">
                    <div class="space-y-3">
                        <div id="dropzone" class="relative aspect-square w-full overflow-hidden rounded-xl border border-zinc-300 data-[dragging]:border-2 data-[dragging]:border-dashed data-[dragging]:border-zinc-900 dark:border-zinc-700 dark:data-[dragging]:border-zinc-100">
                            <canvas id="pad" width="384" height="384" aria-label="Drawing area: write one letter here"
                                    class="block size-full cursor-crosshair touch-none select-none bg-white [-webkit-touch-callout:none]"></canvas>
                            <div id="upload-preview" class="hidden size-full bg-white">
                                <img id="upload-image" alt="The uploaded image" class="size-full object-contain">
                            </div>
                            <div id="commit-bar" class="pointer-events-none absolute inset-x-0 bottom-0 hidden h-1.5 bg-zinc-200 dark:bg-zinc-800" aria-hidden="true">
                                <div id="commit-bar-fill" class="h-full w-full bg-zinc-900 dark:bg-zinc-100"></div>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <label class="flex flex-1 items-center gap-2 text-sm">
                                <span class="shrink-0">Stroke</span>
                                <input id="stroke-width" type="range" min="6" max="36" step="2" value="18" class="h-11 w-full accent-zinc-900 dark:accent-zinc-100">
                            </label>
                            <button type="button" id="undo" class="{{ $buttonClass }}" disabled>Undo</button>
                            <button type="button" id="clear" class="{{ $buttonClass }}" disabled>Clear</button>
                        </div>

                        <div class="flex flex-wrap items-center gap-3">
                            <button type="button" id="classify" disabled
                                    class="inline-flex min-h-11 items-center justify-center gap-2 rounded-lg bg-zinc-900 px-5 font-medium text-white transition hover:bg-zinc-700 disabled:cursor-not-allowed disabled:opacity-40 dark:bg-zinc-100 dark:text-zinc-900 dark:hover:bg-zinc-300">
                                <svg id="spinner" class="hidden size-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/>
                                    <path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>
                                </svg>
                                <span id="classify-label">Classify</span>
                            </button>
                            <span id="letter-only" class="flex flex-wrap items-center gap-3">
                                <label for="file" class="{{ $buttonClass }} cursor-pointer">Upload image</label>
                                <input id="file" type="file" accept="image/png,image/jpeg,image/webp" class="sr-only">
                                <span class="text-xs text-zinc-500 dark:text-zinc-400">
                                    or paste (<kbd class="rounded border border-zinc-300 px-1 font-sans dark:border-zinc-600">⌘ V</kbd>) · up to {{ number_format($maxUploadKb / 1024, 0) }} MB
                                </span>
                            </span>
                        </div>

                        <p id="error" role="alert" class="hidden rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-950 dark:text-red-300"></p>
                    </div>

                    <div id="result" class="hidden space-y-4" aria-live="polite">
                        <div class="text-center">
                            <p id="top-letter" class="font-naskh text-8xl leading-normal" dir="rtl" lang="ckb"></p>
                            <p id="top-class" class="text-xs text-zinc-500 dark:text-zinc-400"></p>
                        </div>
                        <ol id="bars" class="space-y-2" aria-label="Top three predictions"></ol>
                        <p id="timing" class="text-xs text-zinc-500 dark:text-zinc-400"></p>
                    </div>

                    <div id="writer" role="tabpanel" class="hidden space-y-3 max-sm:order-first">
                        <label for="text" class="sr-only">Your text</label>
                        <textarea id="text" dir="rtl" lang="ckb" rows="4" placeholder="دەقەکەت لێرە دەردەکەوێت"
                                  class="w-full rounded-xl border border-zinc-200 bg-white p-4 font-naskh text-3xl leading-loose focus:outline-none focus:ring-2 focus:ring-zinc-500 dark:border-zinc-800 dark:bg-zinc-950"></textarea>
                        <div id="suggestions" class="flex gap-2" aria-label="Other guesses for the last letter"></div>
                        <div class="flex flex-wrap items-center gap-2">
                            <div class="flex flex-wrap gap-2">
                                <button type="button" id="space" class="{{ $buttonClass }}">Space</button>
                                <button type="button" id="backspace" class="{{ $buttonClass }}" aria-label="Delete the last character">⌫</button>
                                <button type="button" id="clear-text" class="{{ $buttonClass }}">Clear text</button>
                                <button type="button" id="copy-text" class="{{ $buttonClass }}">Copy</button>
                            </div>
                        </div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">
                            Write one letter at a time. It is added when you pause; tap a guess above to fix the last letter. <span id="writer-timing"></span>
                        </p>
                    </div>
                </div>
            </section>

            <section aria-labelledby="how-heading" class="space-y-3">
                <h2 id="how-heading" class="text-xl font-semibold">How it works</h2>
                <p class="leading-relaxed text-zinc-700 dark:text-zinc-300">
                    Your drawing is converted to grayscale, cropped to the ink, centred on a square and scaled down to
                    a small grid of pixels. A compact convolutional network then scores all 35 letter classes, right here
                    in your browser. In <strong>Write text</strong>, each recognised letter is added to the text and the
                    browser joins the letters into words.
                </p>
                <p class="leading-relaxed text-zinc-700 dark:text-zinc-300">
                    The model was trained on the KHCR dataset: 40,944 images of isolated Central Kurdish letters handwritten
                    by 390 people at universities in Erbil. It reads one isolated letter at a time, and writing with a finger
                    or a mouse looks different from pen on paper, so expect some mistakes.
                </p>
                <p class="leading-relaxed text-zinc-700 dark:text-zinc-300">
                    For printed text, try <a href="https://ocr.rebin.info" class="font-medium underline underline-offset-2">Kurdish OCR</a>,
                    a free tool that turns photos, scans and screenshots of Sorani Kurdish text into editable Unicode text.
                </p>
                <p class="font-naskh text-xl leading-loose text-zinc-700 dark:text-zinc-300" dir="rtl" lang="ckb">
                    ئەم ئامرازە پیتە دەستنووسەکانی کوردیی سۆرانی دەناسێتەوە. بە پەنجە، قەڵەم یان ماوس پیتێک بنووسە،
                    یان لە بەشی «Write text» پیت بە پیت بنووسە و دەقەکە کۆپی بکە. هەموو شتێک لە وێبگەڕەکەتدا ڕوودەدات:
                    دەستنووسەکەت بۆ هیچ شوێنێک نانێردرێت، و بێ ئینتەرنێتیش کاردەکات.
                </p>
            </section>

            <section aria-labelledby="faq-heading" class="space-y-4">
                <h2 id="faq-heading" class="text-xl font-semibold">Frequently asked questions</h2>
                <div class="divide-y divide-zinc-200 rounded-2xl border border-zinc-200 bg-white dark:divide-zinc-800 dark:border-zinc-800 dark:bg-zinc-900">
                    @foreach ([
                        'Which letters does it recognise?' => 'The 35 letter classes of the KHCR dataset: the Central Kurdish (Sorani) alphabet, plus the older Arabic ك, which Kurdish has replaced with ک.',
                        'Does my handwriting leave my device?' => 'No. The model runs in your browser, so your drawings are never uploaded or stored.',
                        'Does it work offline? Can I install it?' => 'Yes. After you write your first letter, the page and the model are saved on your device, and the demo keeps working without internet. You can also install it as an app from your browser.',
                        'Can it read whole words or pages?' => 'Not yet. It recognises one isolated letter at a time; in Write text you build words letter by letter. Handwritten words and full pages are on the roadmap.',
                        'How accurate is it?' => 'The model is evaluated on writers it never saw during training. The current results are in the model card on GitHub.',
                    ] as $question => $answer)
                        <details class="group p-4 sm:px-5">
                            <summary class="cursor-pointer list-none font-medium marker:hidden">
                                <span class="flex min-h-11 items-center justify-between gap-4">
                                    {{ $question }}
                                    <span class="text-zinc-400 transition group-open:rotate-45" aria-hidden="true">+</span>
                                </span>
                            </summary>
                            <p class="mt-2 leading-relaxed text-zinc-600 dark:text-zinc-400">{{ $answer }}</p>
                        </details>
                    @endforeach
                </div>
            </section>
        </main>

        <footer class="mx-auto max-w-3xl space-y-1 px-4 pb-10 text-center text-sm text-zinc-500 dark:text-zinc-400">
            <p>Drawings are not stored.</p>
            <p>
                Dataset:
                <a href="https://doi.org/10.17632/f8z9jts5nb.3" class="{{ $linkClass }}" rel="noopener">Mendeley Data</a> ·
                <a href="https://www.kaggle.com/datasets/rebinma/central-kurdish-handwritten-characters" class="{{ $linkClass }}" rel="noopener">Kaggle</a> ·
                <a href="https://doi.org/10.1016/j.dib.2021.107479" class="{{ $linkClass }}" rel="noopener">Data in Brief paper</a>
            </p>
            <p>
                Please cite: Ahmed, R. M., Rashid, T. A., Fatah, P., Alsadoon, A., &amp; Mirjalili, S. (2021).
                An extensive dataset of handwritten central Kurdish isolated characters. <em>Data in Brief</em>, 39, 107479.
            </p>
            <p>
                @if ($githubUrl)
                    <a href="{{ $githubUrl }}" class="{{ $linkClass }}" rel="noopener">Source on GitHub</a> ·
                @endif
                Made by <a href="https://github.com/RebinMA" class="{{ $linkClass }}" rel="noopener">Rebin</a> ·
                Also by Rebin: <a href="https://ocr.rebin.info" class="{{ $linkClass }}">Kurdish OCR</a> ·
                Code licensed under Apache-2.0 · Dataset CC BY 4.0
            </p>
        </footer>
    </body>
</html>
