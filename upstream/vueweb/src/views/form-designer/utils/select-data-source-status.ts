import { reactive } from 'vue';
import {
  isSelectDataSourceDeletedError,
  readSelectDataSpecialSettings,
} from './select-data-runtime-utils';

/**
 * 运行时选择数据的源表单是否已删除（软删）。
 * 同一数据源在主表、子表各行会出现多次，按「系统 + 栏目」共享一次检查结果；
 * 状态为响应式，控件与子表展示列读同一份，检查完成后一起刷新。
 */
const CHECK_TTL_MS = 30_000;

const deletedSources = reactive(new Set<string>());
const checkedAt = new Map<string, number>();
const pendingChecks = new Map<string, Promise<void>>();

function sourceKey(specialSettings: Record<string, unknown> | undefined): string | null {
  const { sourceSystemId, sourceColumnId } = readSelectDataSpecialSettings(specialSettings);
  if (!sourceSystemId || !sourceColumnId) return null;
  return `${sourceSystemId}:${sourceColumnId}`;
}

/** 触发检查；TTL 内或已有请求在途时不重复发。仅明确返回「源表单已删除」才判失效，网络等错误不影响展示 */
export function ensureSelectDataSourceChecked(
  specialSettings: Record<string, unknown> | undefined,
): Promise<void> {
  const key = sourceKey(specialSettings);
  if (!key) return Promise.resolve();

  const pending = pendingChecks.get(key);
  if (pending) return pending;
  const last = checkedAt.get(key);
  if (last !== undefined && Date.now() - last < CHECK_TTL_MS) return Promise.resolve();

  const [systemId, columnId] = key.split(':').map(Number);
  // 接口模块加载时会访问 window，按需引入，避免运行时容器在非浏览器环境（单测）加载即报错
  const task = import('@/service/api/form-designer')
    .then(({ getFormDesignerDisplayFields }) =>
      getFormDesignerDisplayFields({
        system_id: systemId,
        column_id: columnId,
        require_active_column: true,
      }),
    )
    .then(() => {
      deletedSources.delete(key);
    })
    .catch((error: unknown) => {
      if (isSelectDataSourceDeletedError(error)) deletedSources.add(key);
    })
    .finally(() => {
      pendingChecks.delete(key);
      checkedAt.set(key, Date.now());
    });
  pendingChecks.set(key, task);
  return task;
}

export function isSelectDataSourceDeleted(
  specialSettings: Record<string, unknown> | undefined,
): boolean {
  const key = sourceKey(specialSettings);
  return key !== null && deletedSources.has(key);
}

/** 仅供单测重置模块级缓存 */
export function resetSelectDataSourceStatusForTest(): void {
  deletedSources.clear();
  checkedAt.clear();
  pendingChecks.clear();
}
