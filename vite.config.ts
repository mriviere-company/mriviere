import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import symfonyPlugin from 'vite-plugin-symfony';
import { fileURLToPath, URL } from 'node:url';

export default defineConfig({
  plugins: [
    vue(),
    symfonyPlugin(),
  ],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./assets', import.meta.url)),
      '@legal': fileURLToPath(new URL('./config/legal', import.meta.url)),
    },
  },
  build: {
    outDir: 'public/build',
    emptyOutDir: true,
    manifest: true,
    // Top-level await (used in assets/i18n/index.ts to lazy-load the active locale)
    // requires the 2022 baseline. All evergreen browsers support it since 2022/2023.
    target: 'es2022',
    rolldownOptions: {
      input: {
        app: './assets/main.ts',
      },
      output: {
        // Vite 8 (Rolldown): one group per library family, cached across deploys.
        codeSplitting: {
          groups: [
            { name: 'vue-i18n', test: /node_modules[\\/](vue-i18n|@intlify)[\\/]/, priority: 3 },
            { name: 'motion', test: /node_modules[\\/]@vueuse[\\/]/, priority: 2 },
            { name: 'icons', test: /node_modules[\\/]lucide-vue-next[\\/]/, priority: 2 },
            { name: 'vue-runtime', test: /node_modules[\\/](vue|@vue|vue-router|pinia)[\\/]/, priority: 4 },
          ],
        },
      },
    },
    sourcemap: false,
  },
  server: {
    port: 5173,
    strictPort: true,
    origin: 'http://localhost:5173',
  },
  test: {
    globals: true,
    environment: 'happy-dom',
    setupFiles: ['./assets/__tests__/setup.ts'],
    include: ['assets/**/*.test.ts'],
    exclude: ['node_modules', 'tests/e2e/**', 'public/**'],
  },
});
