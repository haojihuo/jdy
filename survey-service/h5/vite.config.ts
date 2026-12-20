import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

// 这个工程没装 @types/node，所以不直接写 process
const devProxy: string = (globalThis as { process?: { env?: Record<string, string | undefined> } }).process?.env?.VITE_DEV_PROXY || 'http://127.0.0.1:5174';

// 部署在 5174 的 /s/ 下（nginx alias 到 h5/dist），所以 base 固定 /s/
export default defineConfig({
  base: '/s/',
  plugins: [vue()],
  server: {
    port: 5175,
    proxy: {
      // 本地联调的后端地址从环境变量取（审计 Z-165：仓库里不写服务器地址），例：VITE_DEV_PROXY=https://<域名> pnpm dev
      '/api': { target: devProxy, changeOrigin: true },
    },
  },
  build: {
    target: 'es2018',
    cssTarget: 'chrome80',
    outDir: 'dist',
    emptyOutDir: true,
    sourcemap: false,
  },
});
