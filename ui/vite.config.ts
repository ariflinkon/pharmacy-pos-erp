import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// The server has no Node, so what is built here is committed (public/build). The page itself comes from resources/views/app.blade.php.
const RULES = "default-src 'self'; script-src 'self' 'wasm-unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self' https: http://localhost:*; media-src 'self' blob:; worker-src 'self' blob:; frame-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'"

export default defineConfig(({ mode }) => ({
  plugins: [react(), {
    // The page of the phone app has no server that sends this header.
    name: 'rules-of-the-app',
    transformIndexHtml: () => mode === 'app' ? [{ tag: 'meta', injectTo: 'head-prepend' as const, attrs: { 'http-equiv': 'Content-Security-Policy', content: RULES } }] : [],
  }],
  // The app serves every address from the same page, so its files are named from the top.
  base: mode === 'app' ? '/' : './',
  build: mode === 'app'
    ? { outDir: '../mobile/www', emptyOutDir: true }
    : { outDir: '../public/build', emptyOutDir: true, manifest: 'manifest.json', rollupOptions: { input: 'src/main.tsx' } },
}))
