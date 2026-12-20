import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';

// 挂在反代子路径下时构建：ZY_WEB_BASE=/zhenyin/ npm run build（服务端 PUBLIC_BASE_URL 要带同一个路径）
const base = (process.env.ZY_WEB_BASE ?? '/').replace(/\/*$/, '/');

export default defineConfig({
  base: base.startsWith('/') ? base : `/${base}`,
  plugins: [react()],
  build: { outDir: 'dist', sourcemap: false, chunkSizeWarningLimit: 800 },
  server: { port: 5175, proxy: { '/v1': 'http://localhost:5174', '/api': 'http://localhost:5174', '/files': 'http://localhost:5174', '/fonts': 'http://localhost:5174', '/e': 'http://localhost:5174' } },
});
