import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// The server has no Node, so what is built here is committed (public/build). The page itself comes from resources/views/app.blade.php.
export default defineConfig(({ mode }) => ({
  plugins: [react()],
  base: './',
  build: mode === 'app'
    ? { outDir: '../mobile/www', emptyOutDir: true }
    : { outDir: '../public/build', emptyOutDir: true, manifest: 'manifest.json', rollupOptions: { input: 'src/main.tsx' } },
}))
