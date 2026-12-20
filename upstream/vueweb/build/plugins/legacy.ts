import legacy from '@vitejs/plugin-legacy';

/**
 * 浏览器兼容性插件
 *
 * 目标：Chrome >= 87, Firefox ESR, Safari >= 14, Edge >= 88
 * 仅在生产构建时启用，开发环境跳过以加快 HMR 速度。
 *
 * 需要 terser 作为 minifier（pnpm add -D terser）。
 */
export function setupLegacyPlugin(isBuild: boolean) {
  if (!isBuild) return [];

  return [
    legacy({
      targets: ['Chrome >= 87', 'Firefox ESR', 'Safari >= 14', 'Edge >= 88'],
      // 为不支持 ES Module 的旧版浏览器注入 polyfill
      modernPolyfills: true,
      // 仅在需要时按需注入 legacy polyfill chunk
      renderLegacyChunks: true,
    }),
  ];
}
