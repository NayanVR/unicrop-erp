import react from '@vitejs/plugin-react';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

/**
 * The front-end tests have their own config rather than borrowing the build's.
 *
 * vite.config.ts is a build: the Laravel plugin refuses to start outside a dev
 * server, so on CI the test run died before a single test was read, and the
 * wayfinder plugin shells out to `php artisan` on every run. The tests need
 * none of that — only JSX and the `@/` alias — so they ask for only that.
 */
export default defineConfig({
    plugins: [react()],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
    },
    test: {
        // Only our own: without this vitest walks node_modules and runs every
        // dependency's suite.
        include: ['resources/js/**/*.test.{ts,tsx}'],
        environment: 'node',
    },
});
