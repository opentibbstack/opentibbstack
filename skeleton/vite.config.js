import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

// No fonts option, and no font helper import. AGENTS.md rule 31 forbids assets
// loaded from third-party CDNs: the stock Laravel skeleton pulled Instrument
// Sans from fonts.bunny.net, which the browser fetched in development and the
// Vite build fetched at build time. The theme uses the system font stack
// instead. A self-hosted web font would be added under resources/, never
// fetched from another host.
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
