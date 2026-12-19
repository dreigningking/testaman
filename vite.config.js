import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';

export default defineConfig({
    server: process.env.VITE_HMR_HOST
        ? {
              host: '0.0.0.0',
              hmr: {
                  host: process.env.VITE_HMR_HOST,
              },
          }
        : undefined,
    plugins: [
        laravel({
            input: 'resources/js/app.tsx',
            refresh: true,
        }),
        react(),
    ],
});
