import { amapConfig, isAmapConfigured } from '@/constants/map-sdk';

type AMapNamespace = typeof AMap;

let loading: Promise<AMapNamespace> | null = null;

function buildSdkUrl(): string {
  const plugins = amapConfig.plugins.join(',');
  const params = new URLSearchParams({
    v: amapConfig.version,
    key: amapConfig.key,
  });
  if (plugins) {
    params.set('plugin', plugins);
  }
  return `https://webapi.amap.com/maps?${params.toString()}`;
}

function injectScript(src: string): Promise<void> {
  return new Promise((resolve, reject) => {
    const existing = document.querySelector<HTMLScriptElement>(`script[data-amap-sdk="1"]`);
    if (existing) {
      if ((window as Window & { AMap?: AMapNamespace }).AMap) {
        resolve();
        return;
      }
      existing.addEventListener('load', () => resolve(), { once: true });
      existing.addEventListener('error', () => reject(new Error('Failed to load Amap JS API')), {
        once: true,
      });
      return;
    }

    const script = document.createElement('script');
    script.src = src;
    script.async = true;
    script.dataset.amapSdk = '1';
    script.onload = () => resolve();
    script.onerror = () => reject(new Error('Failed to load Amap JS API'));
    document.head.appendChild(script);
  });
}

/**
 * Load Amap JS API 2.0 once (plugins from amapConfig).
 * securityJsCode must be set before the first script load.
 */
export function loadAmap(): Promise<AMapNamespace> {
  if (!isAmapConfigured()) {
    return Promise.reject(
      new Error('Amap is not configured: set VITE_AMAP_KEY and VITE_AMAP_SECURITY_CODE'),
    );
  }

  if (!loading) {
    // Amap JS API requires this exact global name before the first script load.
    Reflect.set(window, '_AMapSecurityConfig', {
      securityJsCode: amapConfig.securityJsCode,
    });

    loading = injectScript(buildSdkUrl()).then(() => {
      const ns = (window as Window & { AMap?: AMapNamespace }).AMap;
      if (!ns) {
        throw new Error('Amap JS API loaded but window.AMap is missing');
      }
      return ns;
    });
  }

  return loading;
}

export async function createGeocoder(): Promise<AMap.Geocoder> {
  const AMapNS = await loadAmap();
  return new AMapNS.Geocoder({ city: amapConfig.geocodeCity });
}
