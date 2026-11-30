import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';

// The PHP front controller serves the built app: assets live under /app/, every other path falls back to index.html.
// `npm run dev` proxies the API and sign-in routes to the PHP container (or `php -S localhost:8082 -t public public/index.php`).
const backend = process.env.ADMIN_V2_BACKEND ?? 'http://localhost:8082';

export default defineConfig({
  plugins: [react()],
  base: '/app/',
  build: {
    outDir: '../public/app',
    emptyOutDir: true,
    chunkSizeWarningLimit: 900,
  },
  server: {
    port: 5173,
    proxy: {
      '/api': backend,
      '/account': backend,
      '/signin-oidc': backend,
    },
  },
});
