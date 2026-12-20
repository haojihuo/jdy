import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import { fileURLToPath, URL } from 'url';

/**
 * base-kit 前端构建（ai-locked）。
 *  - base './' + hash 路由：产物与系统 slug 无关，挂在任何 /hs/{slug}/ 前缀下都能跑。
 *  - 产物输出到 ../public（index.html + assets/）；不清空目录（里面有 index.php），装配脚本负责先删 assets/。
 *  - 本地开发：vite 代理 /api 到 php -S（HS_DEV_USER 伪造身份）。
 */
export default defineConfig({
  plugins: [vue()],
  base: './',
  resolve: {
    alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
  },
  build: {
    outDir: '../public',
    emptyOutDir: false,
    sourcemap: false,
    chunkSizeWarningLimit: 1200,
    rollupOptions: {
      output: {
        manualChunks: {
          'element-plus': ['element-plus', '@element-plus/icons-vue'],
          vue: ['vue', 'vue-router', 'pinia', '@vueuse/core'],
        },
      },
    },
  },
  server: {
    port: 5180,
    proxy: {
      '/api': 'http://127.0.0.1:8080',
      '/healthz': 'http://127.0.0.1:8080',
    },
  },
});
