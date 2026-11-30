/// <reference types="vitest/config" />
import { defineConfig } from 'vite'
import laravel from 'laravel-vite-plugin'
import vue from '@vitejs/plugin-vue'
import { fileURLToPath, URL } from 'node:url'

export default defineConfig({
  plugins: [
    // laravel-vite-plugin refuses to start in CI and has nothing to do under Vitest.
    ...(process.env.VITEST
      ? []
      : [
          laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts', 'resources/css/landing.css', 'resources/css/public-form.css', 'resources/js/public-form.ts'],
            refresh: true,
          }),
        ]),
    vue({
      template: {
        transformAssetUrls: { base: null, includeAbsolute: false },
      },
    }),
  ],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
      '@lang': fileURLToPath(new URL('./lang', import.meta.url)),
    },
  },
  server: {
    host: '0.0.0.0',
    port: Number(process.env.HOST_PORT_VITE ?? 5170),
    strictPort: true,
    hmr: { host: 'localhost' },
  },
  test: {
    environment: 'jsdom',
    include: ['resources/js/**/*.spec.ts'],
    setupFiles: ['resources/js/test-setup.ts'],
  },
})
