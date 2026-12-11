import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import { sunrice } from '@imajiner/admin-sdk/vite';
import { resolve } from 'node:path';

export default defineConfig({
    publicDir: false,
    plugins: [
        react(),
        tailwindcss(),
        sunrice({ entry: 'resources/js/admin.tsx', outDir: 'resources/dist' }),
    ],
    resolve: {
        alias: { '@': resolve(__dirname, 'resources/js') },
    },
});
