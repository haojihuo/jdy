import process from 'node:process';
import type { ProxyOptions } from 'vite';
import { loadEnv } from 'vite';

/**
 * Dev-only proxy for embedding data-factory sub-app and forwarding its API to backend.
 */
export function createDataFactoryDevProxy(mode: string): Record<string, ProxyOptions> | undefined {
  const env = loadEnv(mode, process.cwd(), '');
  const dfDevOrigin = env.VITE_DATA_FACTORY_DEV_ORIGIN || 'http://127.0.0.1:5173';
  const apiOrigin = env.VITE_DATA_FACTORY_API_ORIGIN || env.VITE_API_BASE_URL;

  if (!apiOrigin) {
    return undefined;
  }

  return {
    '/data-factory': {
      target: dfDevOrigin,
      changeOrigin: true,
      ws: true,
    },
    '/api': {
      target: apiOrigin,
      changeOrigin: true,
    },
  };
}
