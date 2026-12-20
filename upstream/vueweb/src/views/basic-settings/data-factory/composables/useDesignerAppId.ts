import { useRoute } from 'vue-router';

export function useDesignerAppId() {
  const route = useRoute();

  function resolveAppId(): number {
    const q = route.query.app_id ?? route.query.appId;
    if (q !== undefined && q !== null && String(q) !== '') {
      const n = Number.parseInt(String(q), 10);
      if (Number.isInteger(n) && n > 0) return n;
    }
    const raw = import.meta.env.VITE_DF_APP_ID;
    const parsed = Number(raw);
    if (Number.isInteger(parsed) && parsed > 0) return parsed;
    return 1;
  }

  return { resolveAppId };
}
