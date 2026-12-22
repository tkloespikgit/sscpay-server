import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/css/wallet-tutorial.css', 'resources/js/app.js', 'resources/js/wallet-release.js', 'resources/js/checkout.js', 'resources/js/crypto-payment.js', 'resources/js/combined-payment.js'],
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
