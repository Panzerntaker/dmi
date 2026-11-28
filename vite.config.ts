import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import fs from 'fs';
import path from 'path';
import {defineConfig} from 'vite';

export default defineConfig(() => {
  return {
    // Root-relative: hasil build disajikan Laravel dari public/dist pada origin yang sama.
    base: '/',

    // WAJIB false: default Vite menunjuk publicDir ke `public/`, sehingga build
    // menyalin ulang isi public/ (index.php, .htaccess, images/, css/) ke dalam
    // public/dist/ dan menghasilkan rekursi `dist/dist` pada build berikutnya.
    // Aset publik (css/dmi.css, images/, assets/) tetap tinggal di public/ apa adanya.
    publicDir: false as const,

    build: {
      outDir: 'public/dist',
      // false: public/ adalah direktori induk outDir. `emptyOutDir: true`
      // memicu peringatan Vite dan berisiko menghapus aset publik, jadi dist
      // dibersihkan eksplisit lewat script `npm run build` sebelum compile.
      emptyOutDir: false,
      // Aset sangat kecil di-inline agar jumlah request tetap rendah di VPS 1 GB.
      assetsInlineLimit: 4096,
      sourcemap: false,
      chunkSizeWarningLimit: 1400,
    },
    plugins: [
      react(),
      tailwindcss(),
      // Copies src/assets into dist/ so root-relative URLs like
      // "/src/assets/images/..." (e.g. generate_image output) still resolve
      // in production builds. Do not remove.
      {
        name: 'copy-unbundled-src-assets',
        apply: 'build',
        closeBundle(error?: Error): void {
          if (error) {
            return;
          }
          const distDir = path.resolve(__dirname, 'public/dist');
          const srcAssets = path.resolve(__dirname, 'src/assets');
          const distAssets = path.resolve(distDir, 'src/assets');
          if (fs.existsSync(distDir) && fs.existsSync(srcAssets)) {
            fs.cpSync(srcAssets, distAssets, {recursive: true, force: true});
          }
        },
      },
    ],
    resolve: {
      alias: {
        '@': path.resolve(__dirname, '.'),
      },
    },
    server: {
      // Proxy ke Laravel saat pengembangan lokal: VITE_API_BASE_URL=/api diarahkan ke backend.
      proxy: {
        '/api': {
          target: process.env.VITE_DEV_API_TARGET || 'http://127.0.0.1:8000',
          changeOrigin: true,
        },
      },
      // HMR is disabled in AI Studio via DISABLE_HMR env var.
      // Do not modify—file watching is disabled to prevent flickering during agent edits.
      hmr: process.env.DISABLE_HMR !== 'true',
      // Disable file watching when DISABLE_HMR is true to save CPU during agent edits.
      watch: process.env.DISABLE_HMR === 'true' ? null : {},
    },
  };
});
