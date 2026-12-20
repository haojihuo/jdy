import path from 'node:path';
import { createRequire } from 'node:module';
const root = process.env.XA_TREE;
const req = createRequire(path.join(root, 'package.json'));
const vue = (await import(req.resolve('@vitejs/plugin-vue'))).default;
export default {
  root: path.join(root, 'xa-harness'), base: '/', logLevel: 'warn',
  resolve: { alias: { '@': path.join(root, 'src'), '~': root } },
  css: { preprocessorOptions: { scss: { api: 'modern-compiler', additionalData: '@use "@/styles/scss/global.scss" as *;' } } },
  plugins: [vue()], define: { __VUE_PROD_DEVTOOLS__: false },
  build: { outDir: path.join(root, 'xa-dist'), emptyOutDir: true, minify: false, target: 'es2022' },
};
