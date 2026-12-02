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
            input: ['resources/css/app.css', 'resources/js/app.ts', 'resources/css/landing.css', 'resources/css/public-form.css', 'resources/js/public-form.ts', 'resources/css/public-board.css', 'resources/js/public-board.ts'],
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
  build: {
    rollupOptions: {
      output: {
        // M7.10 (ADR-0024): Yjs and its Tiptap binding in one lazy chunk of their own — never on a
        // first visit (scripts/check-bundle.mjs fails if a page loads it up front).
        manualChunks(id: string) {
          // M7.11: only Yjs itself — its Tiptap binding imports ProseMirror, and a manual chunk takes its
          // dependencies along: the classic editor would then load Yjs. The binding and the extensions
          // stay in the lazy CrdtDescription chunk, next to the session that uses them.
          if (/\/node_modules\/(yjs|y-protocols|lib0)\//.test(id)) return 'crdt'
          return undefined
        },
      },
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
