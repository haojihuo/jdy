import { computed, reactive } from 'vue';
import { type AiAppAccess, fetchAiAclMe } from '@/service/api/ai-system';
import { useAuthStore } from '@/store/modules/auth';

/**
 * R1（2026-12-17）AI 应用权限：前端各入口按钮读这里决定显不显示。
 *
 * 来源是 ai-service 的 /acl/me（data.apps），它按「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」算：
 *   studio（AI 生成系统 none/view/edit）、experts、cube_build（手动+自动）、insight（AI 问数 none/view/edit）、
 *   tools（AI 小工具）、guide（教程问答）、custom_page（自定义页面）、survey（问卷管理）。
 * 企业超管全有。取不到时一律当没有（入口先不显示）。路由准入另由网关下发的菜单管（requiresServerMenu），接口由各服务判。
 * 一分钟内不重复问；换了登录人重新问。
 */
export type AiAppNeed = 'studio' | 'studio_edit' | 'experts' | 'cube_build' | 'insight' | 'insight_report' | 'tools' | 'guide' | 'custom_page' | 'survey';

const FRESH_MS = 60 * 1000;

const state = reactive<{ owner: string; apps: AiAppAccess | null; at: number }>({ owner: '', apps: null, at: 0 });
let inflight: Promise<AiAppAccess | null> | null = null;

function ownerKey(): string {
  const auth = useAuthStore();
  return auth.token ? `${auth.userInfo.userId ?? ''}:${auth.token.slice(-12)}` : '';
}

export function loadAiApps(force = false): Promise<AiAppAccess | null> {
  const owner = ownerKey();
  if (!owner) {
    state.owner = '';
    state.apps = null;
    return Promise.resolve(null);
  }
  if (state.owner !== owner) {
    state.owner = owner;
    state.apps = null;
    state.at = 0;
    inflight = null;
  }
  if (!force && state.at && Date.now() - state.at < FRESH_MS) return Promise.resolve(state.apps);
  if (inflight) return inflight;
  const job = fetchAiAclMe()
    .then((me) => {
      if (ownerKey() !== owner) return null;
      state.apps = me?.apps ?? null;
      state.at = Date.now();
      return state.apps;
    })
    .catch(() => {
      if (ownerKey() === owner) {
        state.apps = null;
        state.at = Date.now();
      }
      return null;
    })
    .finally(() => {
      if (inflight === job) inflight = null;
    });
  inflight = job;
  return job;
}

export function allows(apps: AiAppAccess | null, need: AiAppNeed): boolean {
  if (!apps) return false;
  switch (need) {
    case 'studio':
      return apps.studio !== 'none';
    case 'studio_edit':
      return apps.studio === 'edit';
    case 'insight':
      return apps.insight !== 'none';
    case 'insight_report':
      return apps.insight === 'edit';
    case 'cube_build':
      return apps.cube_build === true;
    default:
      return apps[need] === true;
  }
}

/** 组件里用：const can = useAiApps(); can('studio') */
export function useAiApps() {
  loadAiApps();
  const apps = computed(() => (state.owner === ownerKey() ? state.apps : null));
  return Object.assign((need: AiAppNeed) => allows(apps.value, need), { apps, reload: () => loadAiApps(true) });
}
