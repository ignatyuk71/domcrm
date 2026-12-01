import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import path from 'path';

export default defineConfig({
    resolve: {
        alias: {
            '@': path.resolve(__dirname, 'resources/js'),
        },
    },
    build: {
        rollupOptions: {
            output: {
                assetFileNames: ({ names }) => names.includes('pdf.worker.min.mjs')
                    ? 'assets/[name]-[hash].js'
                    : 'assets/[name]-[hash].[ext]',
            },
        },
    },
    plugins: [
        vue(),
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/crm/index.js',
            ],
            refresh: true,
        }),
    ],
});
