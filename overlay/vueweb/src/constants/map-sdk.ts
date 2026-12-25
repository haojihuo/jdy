/**
 * 高德 JS API 2.0 的固定参数（加载见 utils/amap-loader.ts）。
 * 这里不放任何 Key 或密钥：Key 登录后从 /api/v1/amap/config 取，安全密钥只在服务端。
 */
export const amapConfig = {
  version: '2.0' as const,
  plugins: ['AMap.Geocoder'] as string[],
  /** Geocoder city bias; nationwide */
  geocodeCity: '全国',
  defaultZoom: 16,
  /** Beijing fallback when no lng/lat yet */
  fallbackCenter: [116.397428, 39.90923] as [number, number],
  geocodeDebounceMs: 500,
  markerIconUrl: 'https://a.amap.com/jsapi_demos/static/demo-center/icons/poi-marker-red.png',
  markerIconSize: [32, 44] as [number, number],
};
