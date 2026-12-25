import { amapConfig } from '@/constants/map-sdk';
import { type AmapPublicConfig, amapServiceOrigin, fetchAmapConfig } from '@/service/api/amap';

type AMapNamespace = typeof AMap;
type AmapWindow = Window & { AMap?: AMapNamespace };

/** 平台还没填高德 Key：页面给提示、让人手动填，不算出错 */
export class AmapNotConfiguredError extends Error {
  constructor() {
    super('平台还没有配置高德地图');
    this.name = 'AmapNotConfiguredError';
  }
}

let loading: Promise<AMapNamespace> | null = null;
let passUntil = 0;

/** 取配置，顺带续通行 Cookie（高德脚本查地址时靠它过我们的转发） */
async function refreshPass(): Promise<AmapPublicConfig> {
  const conf = await fetchAmapConfig();
  passUntil = conf.configured ? Date.now() + conf.ticket_ttl * 600 : 0; // 用到六成就续，不等到期
  return conf;
}

function buildSdkUrl(key: string): string {
  const params = new URLSearchParams({ v: amapConfig.version, key });
  if (amapConfig.plugins.length) params.set('plugin', amapConfig.plugins.join(','));
  return `https://webapi.amap.com/maps?${params.toString()}`;
}

function injectScript(src: string): Promise<void> {
  return new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = src;
    script.async = true;
    script.dataset.amapSdk = '1';
    script.onload = () => resolve();
    script.onerror = () => {
      script.remove(); // 留着的话下次没法重试
      reject(new Error('高德地图加载失败，请检查网络后刷新页面'));
    };
    document.head.appendChild(script);
  });
}

async function doLoad(): Promise<AMapNamespace> {
  const conf = await refreshPass();
  if (!conf.configured || !conf.key) throw new AmapNotConfiguredError();
  // 名字是高德规定的，必须在加载脚本之前设好。只给转发地址，不给安全密钥
  Reflect.set(window, '_AMapSecurityConfig', { serviceHost: `${amapServiceOrigin()}${conf.service_path}` });
  await injectScript(buildSdkUrl(conf.key));
  const ns = (window as AmapWindow).AMap;
  if (!ns) throw new Error('高德地图加载失败，请刷新页面再试');
  return ns;
}

/** 加载高德 JS API 2.0，全站只加载一次；失败了下次可以重试。没配置时抛 AmapNotConfiguredError */
export function loadAmap(): Promise<AMapNamespace> {
  if (!loading) {
    loading = doLoad().catch((error) => {
      loading = null;
      throw error;
    });
  }
  return loading;
}

export async function createGeocoder(): Promise<AMap.Geocoder> {
  const AMapNS = await loadAmap();
  if (Date.now() > passUntil) await refreshPass();
  return new AMapNS.Geocoder({ city: amapConfig.geocodeCity });
}
