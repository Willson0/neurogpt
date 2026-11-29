import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { adminSearchIndex } from './build/adminSearchIndex.js'
import { fileURLToPath } from 'node:url'

const rewritePage = (req, _res, next) => {
  req.url = req.url.replace(/^\/(admin|answer)\/?(?=\?|$)/, '/$1.html')
  next()
}

const standalonePages = {
  name: 'standalone-pages',
  configureServer(server) {
    server.middlewares.use(rewritePage)
  },
  configurePreviewServer(server) {
    server.middlewares.use(rewritePage)
  },
}

export default defineConfig({
  plugins: [adminSearchIndex(), vue(), standalonePages],
  build: {
    rollupOptions: { input: {
      main: fileURLToPath(new URL('./index.html', import.meta.url)),
      admin: fileURLToPath(new URL('./admin.html', import.meta.url)),
      answer: fileURLToPath(new URL('./answer.html', import.meta.url)),
    } },
  },
  server: {
    host: true,
    port: 5173,
    proxy: {
      '/api': { target: process.env.VITE_PROXY_TARGET || 'http://127.0.0.1:8000', changeOrigin: true },
      '/storage': { target: process.env.VITE_PROXY_TARGET || 'http://127.0.0.1:8000', changeOrigin: true },
    },
  },
})
