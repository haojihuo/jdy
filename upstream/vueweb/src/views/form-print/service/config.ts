/**
 * 打印模块联调开关。
 *
 * Mock（模板列表 localStorage）仅在：
 * - 显式 VITE_PRINT_USE_MOCK / VITE_USE_MOCK = true
 * - 或远端失败后 forceMockFallback（仅开发环境；生产已登录时禁止静默降级）
 * - 或当前无登录 Bearer
 *
 * 注意：预览里的「演示数据」是 preview-demo-instance，与本 Mock 无关，对接时保留。
 */

import { ref } from 'vue';
import { getAuthorization } from '@/service/request/shared';

const STORAGE_KEY = 'print-studio-dev-config';

export interface StudioDevConfig {
  apiBaseUrl: string;
  token: string;
  companyId: number;
  systemId: number;
  columnId: number;
  definitionId: number;
  mongoInstanceId: string;
  formTitle: string;
  useMock: boolean;
}

/** 远程失败回退 Mock 时为 true；UI「仅存本机 / 重试」依赖此值 */
export const mockFallbackForced = ref(false);

/** @deprecated 同 mockFallbackForced */
export const remotePrintUnavailable = mockFallbackForced;

// jdy2-audit: Z-169 print env —— 静态列出本文件用到的键，避免动态下标把全部 VITE_* 打进产物
const JDY2_PRINT_ENV: Record<string, unknown> = {
  VITE_PRINT_USE_MOCK: import.meta.env.VITE_PRINT_USE_MOCK,
  VITE_USE_MOCK: import.meta.env.VITE_USE_MOCK,
  VITE_PRINT_SEED: import.meta.env.VITE_PRINT_SEED,
  VITE_COMPANY_ID: import.meta.env.VITE_COMPANY_ID,
  VITE_SYSTEM_ID: import.meta.env.VITE_SYSTEM_ID,
  VITE_COLUMN_ID: import.meta.env.VITE_COLUMN_ID,
  VITE_DEFINITION_ID: import.meta.env.VITE_DEFINITION_ID,
};

function envFlagTrue(key: string): boolean {
  const v = JDY2_PRINT_ENV[key]; // jdy2-audit: Z-169
  return v === 'true' || v === '1';
}

function envNum(key: string, fallback: number): number {
  const v = Number(JDY2_PRINT_ENV[key]); // jdy2-audit: Z-169
  return Number.isFinite(v) && v > 0 ? v : fallback;
}

export function isExplicitMockRequested(): boolean {
  return envFlagTrue('VITE_PRINT_USE_MOCK') || envFlagTrue('VITE_USE_MOCK');
}

export function hasPrintGatewayAuth(): boolean {
  const auth = getAuthorization();
  return Boolean(auth && String(auth).trim());
}

/** 生产已登录且未显式开 Mock 时，禁止静默落到 localStorage 当生产存储 */
export function canForceMockFallback(): boolean {
  if (isExplicitMockRequested()) return true;
  if (!hasPrintGatewayAuth()) return true;
  if (import.meta.env.PROD) return false;
  return true;
}

export function isRemotePrintPreferred(): boolean {
  return hasPrintGatewayAuth() && !isExplicitMockRequested();
}

export function isPrintSeedEnabled(): boolean {
  return envFlagTrue('VITE_PRINT_SEED');
}

export function defaultStudioConfig(): StudioDevConfig {
  return {
    apiBaseUrl: String(import.meta.env.VITE_API_BASE_URL ?? ''),
    token: '',
    companyId: envNum('VITE_COMPANY_ID', 1),
    systemId: envNum('VITE_SYSTEM_ID', 0),
    columnId: envNum('VITE_COLUMN_ID', 0),
    definitionId: envNum('VITE_DEFINITION_ID', 0),
    mongoInstanceId: String(import.meta.env.VITE_MONGO_INSTANCE_ID || ''),
    formTitle: String(import.meta.env.VITE_FORM_TITLE || '打印模板'),
    useMock: isExplicitMockRequested(),
  };
}

export function loadStudioConfig(): StudioDevConfig {
  const base = defaultStudioConfig();
  try {
    const raw = localStorage.getItem(STORAGE_KEY);
    if (!raw) return base;
    const saved = JSON.parse(raw) as Partial<StudioDevConfig>;
    return {
      ...base,
      apiBaseUrl: typeof saved.apiBaseUrl === 'string' ? saved.apiBaseUrl : base.apiBaseUrl,
      companyId: Number(saved.companyId) > 0 ? Number(saved.companyId) : base.companyId,
      systemId: Number(saved.systemId) > 0 ? Number(saved.systemId) : base.systemId,
      columnId: Number(saved.columnId) > 0 ? Number(saved.columnId) : base.columnId,
      definitionId:
        Number(saved.definitionId) >= 0 ? Number(saved.definitionId) : base.definitionId,
      mongoInstanceId:
        typeof saved.mongoInstanceId === 'string' ? saved.mongoInstanceId : base.mongoInstanceId,
      formTitle:
        typeof saved.formTitle === 'string' && saved.formTitle ? saved.formTitle : base.formTitle,
      token: '',
      useMock: base.useMock,
    };
  } catch {
    return base;
  }
}

export function saveStudioConfig(cfg: StudioDevConfig): void {
  const safe: StudioDevConfig = {
    ...cfg,
    token: '',
    useMock: isExplicitMockRequested(),
  };
  localStorage.setItem(STORAGE_KEY, JSON.stringify(safe));
}

/**
 * true = 模板/预置走 localStorage Mock。
 * 已登录且未显式 Mock → false（走网关）；失败后 forceMockFallback 可再变 true（生产除外）。
 */
export function shouldUseMock(_cfg?: StudioDevConfig): boolean {
  if (mockFallbackForced.value) return true;
  if (isExplicitMockRequested()) return true;
  if (hasPrintGatewayAuth()) return false;
  return true;
}

export function forceMockFallback(): void {
  if (!canForceMockFallback()) {
    console.warn(
      '[print] 远端不可用，生产环境已登录时禁止静默 Mock；请修复 print 服务或点「重试连接远端」',
    );
    return;
  }
  mockFallbackForced.value = true;
}

export function clearMockFallback(): void {
  mockFallbackForced.value = false;
}

export function markRemotePrintUnavailable(): void {
  forceMockFallback();
}

export function clearRemotePrintUnavailable(): void {
  clearMockFallback();
}

export function isMockFallbackForced(): boolean {
  return mockFallbackForced.value;
}

/** @deprecated */
export function isEnvRemoteRequested(): boolean {
  return !isExplicitMockRequested();
}
