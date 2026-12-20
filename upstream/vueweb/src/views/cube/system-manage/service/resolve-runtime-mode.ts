import type { RuntimeMode } from '../types';

/** 将当前用户命中的 data_scope 映射为 Cube 运行模式 */
export function resolveRuntimeMode(dataScope: string | null | undefined): RuntimeMode {
  const normalized = String(dataScope ?? '').trim();
  if (normalized === 'add_only') return 'create-only';
  return 'data-manage';
}
