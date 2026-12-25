import process from 'node:process';
import { URL, fileURLToPath } from 'node:url';
import { defineConfig, loadEnv } from 'vite';
import { setupVitePlugins } from './build/plugins';
import { getBuildTime } from './build/config';

// jdy2-audit: Z-132 manualChunks —— 首屏必用、互相闭合的框架库单独成包（长期缓存；业务改动不再让它失效）
const JDY2_CORE_PACKAGES = new Set([
  'vue',
  'vue-router',
  'vue-demi',
  'pinia',
  'vue-i18n',
  'element-plus',
  'lodash',
  'lodash-es',
  'lodash-unified',
  'dayjs',
  'async-validator',
  'memoize-one',
  'normalize-wheel-es',
  'axios',
  'nprogress',
]);
const JDY2_CORE_SCOPES = ['@vue/', '@intlify/', '@vueuse/', '@element-plus/', '@floating-ui/', '@popperjs/', '@sxzz/', '@ctrl/'];

function jdy2ManualChunks(id: string): string | undefined {
  const marker = '/node_modules/';
  const at = id.replace(/\\/g, '/').lastIndexOf(marker);
  if (at < 0) return undefined;
  const parts = id.replace(/\\/g, '/').slice(at + marker.length).split('/');
  const name = parts[0].startsWith('@') ? `${parts[0]}/${parts[1] ?? ''}` : parts[0];
  if (JDY2_CORE_PACKAGES.has(name)) return 'vendor-core';
  if (JDY2_CORE_SCOPES.some((scope) => name.startsWith(scope))) return 'vendor-core';
  return undefined;
}

export default defineConfig((configEnv) => {
  const viteEnv = loadEnv(configEnv.mode, process.cwd()) as unknown as Env.ImportMeta;

  const buildTime = getBuildTime();

  return {
    base: viteEnv.VITE_BASE_URL,
    resolve: {
      alias: {
        '~': fileURLToPath(new URL('./', import.meta.url)),
        '@': fileURLToPath(new URL('./src', import.meta.url)),
      },
    },
    css: {
      preprocessorOptions: {
        scss: {
          api: 'modern-compiler',
          additionalData: `@use "@/styles/scss/global.scss" as *;`,
        },
      },
    },
    plugins: setupVitePlugins(viteEnv, buildTime),
    // jdy2-audit: Z-183 pure console —— 生产构建去掉 console.log / info / debug（warn / error 保留，排障要用）
    ...(configEnv.command === 'build' && configEnv.mode === 'production'
      ? { esbuild: { pure: ['console.log', 'console.info', 'console.debug'] } }
      : {}),
    define: {
      BUILD_TIME: JSON.stringify(buildTime),
      // jdy2-audit: Z-005 define —— 就算 .env 里还留着 MQTT 共享账号口令（上游 .env 就带着），也不让它进产物
      'import.meta.env.VITE_MQTT_USERNAME': '""',
      'import.meta.env.VITE_MQTT_PASSWORD': '""',
      // jdy2-amap: define —— 高德的 Key 和安全密钥不许进产物
      'import.meta.env.VITE_AMAP_KEY': '""',
      'import.meta.env.VITE_AMAP_SECURITY_CODE': '""',
    },
    server: {
      host: '0.0.0.0',
      port: 8089,
      open: true,
    },
    preview: {
      port: 9725,
    },
    build: {
      outDir: viteEnv.VITE_BUILD_OUT_DIR || 'dist',
      // jdy2-audit: Z-132 rollup —— 见文件顶部 jdy2ManualChunks
      rollupOptions: { output: { manualChunks: jdy2ManualChunks } },
      reportCompressedSize: false,
      sourcemap: viteEnv.VITE_SOURCE_MAP === 'Y',
      commonjsOptions: {
        ignoreTryCatch: false,
      },
    },
  };
});
