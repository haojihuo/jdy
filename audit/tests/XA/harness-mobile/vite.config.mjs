// 手机端真实编辑器组件的走查页面。XA_MOBILE = mobile-h5 源码目录（cli/node_modules 已装）
import path from 'node:path';
import { createRequire } from 'node:module';
const root = process.env.XA_MOBILE;
const req = createRequire(path.join(root, 'cli/package.json'));
const imp = async (n) => (await import(req.resolve(n)));
const vue = (await imp('@vitejs/plugin-vue')).default;
const nm = path.join(root, 'cli/node_modules');
export default {
  root: path.join(root, 'xa-harness'), base: '/', logLevel: 'warn',
  resolve: { alias: [{ find: /^@\//, replacement: `${root}/` }, { find: /^(@wangeditor\/.*|dompurify|vue)$/, replacement: `${nm}/$1` }] },
  plugins: [vue({ template: { compilerOptions: { isCustomElement: (t) => ['view', 'text'].includes(t) } } })], define: { __VUE_PROD_DEVTOOLS__: false, __VUE_OPTIONS_API__: true },
  build: { outDir: path.join(root, 'xa-dist'), emptyOutDir: true, minify: false },
};
