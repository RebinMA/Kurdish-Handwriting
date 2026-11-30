import tailwindcss from '@tailwindcss/vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/demo.css',
                'resources/js/app.js',
                'resources/js/passkeys.js',
                'resources/js/demo.js',
            ],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
                bunny('Noto Naskh Arabic', {
                    weights: [400, 600],
                    subsets: ['arabic'],
                }),
            ],
        }),
        tailwindcss(),
    ]),
    test: {
        include: ['tests/js/**/*.test.js'],
        environment: 'node',
    },
    server: {
        cors: true,
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/storage/framework/views/**',
                '**/vendor/**',
            ],
        },
    },
});
