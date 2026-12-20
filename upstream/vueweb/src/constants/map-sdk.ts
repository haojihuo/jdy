/** Amap JS API 2.0 — single config source for loaders / pickers */
export const amapConfig = {
  key: (import.meta.env.VITE_AMAP_KEY || '').trim(),
  securityJsCode: (import.meta.env.VITE_AMAP_SECURITY_CODE || '').trim(),
  version: '2.0' as const,
  plugins: ['AMap.Geocoder'] as string[],
  /** Geocoder city bias; nationwide */
  geocodeCity: '\u5168\u56FD',
  defaultZoom: 16,
  /** Beijing fallback when no lng/lat yet */
  fallbackCenter: [116.397428, 39.90923] as [number, number],
  geocodeDebounceMs: 500,
  /** Official demo red teardrop POI marker */
  // markerIconUrl: 'https://a.amap.com/jsapi_demos/static/demo-center/icons/poi-marker-default.png',
  // markerIconSize: [25, 34] as [number, number],
  markerIconUrl: 'https://a.amap.com/jsapi_demos/static/demo-center/icons/poi-marker-red.png',
  markerIconSize: [32, 44] as [number, number],
};

export function isAmapConfigured(): boolean {
  return Boolean(amapConfig.key && amapConfig.securityJsCode);
}

/** baidu map sdk url */
export const BAIDU_MAP_SDK_URL = `https://api.map.baidu.com/getscript?v=3.0&ak=KSezYymXPth1DIGILRX3oYN9PxbOQQmU&services=&t=20210201100830&s=1`;

/** @deprecated Prefer amapConfig + @amap/amap-jsapi-loader */
export const AMAP_SDK_URL = `https://webapi.amap.com/maps?v=${amapConfig.version}&key=${amapConfig.key}`;

/** tencent sdk url */
export const TENCENT_MAP_SDK_URL =
  'https://map.qq.com/api/gljs?v=1.exp&key=A6DBZ-KXPLW-JKSRY-ONZF4-CPHY3-K6BL7';
