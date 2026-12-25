import type { Ref } from 'vue';
import type { RuntimeModelContext } from '../context';

function isSameRootModelObject(
  current: unknown,
  root: unknown,
): current is Record<string, unknown> {
  return (
    Boolean(current) &&
    Boolean(root) &&
    typeof current === 'object' &&
    !Array.isArray(current) &&
    current === root
  );
}

/** 当前上下文是否为子表行等嵌套场景（current 与 root 非同一份引用） */
export function isNestedRuntimeContext(
  currentModelRef: RuntimeModelContext | null | undefined,
  rootModelRef: Ref<Record<string, unknown>> | null | undefined,
): boolean {
  if (!currentModelRef || !rootModelRef || currentModelRef === rootModelRef) return false;
  if (isSameRootModelObject(currentModelRef.value, rootModelRef.value)) return false;
  return true;
}

/** 将字段更新写入当前 model；根级场景替换 root ref 以触发 v-model 同步 */
export function applyCurrentModelUpdates(
  currentModelRef: RuntimeModelContext | null | undefined,
  rootModelRef: Ref<Record<string, unknown>> | null | undefined,
  updates: Record<string, unknown>,
): void {
  if (!currentModelRef || !Object.keys(updates).length) return;

  if (isNestedRuntimeContext(currentModelRef, rootModelRef)) {
    const current = currentModelRef.value;
    if (current && typeof current === 'object' && !Array.isArray(current)) {
      Object.assign(current, updates);
    }
    return;
  }

  const writeRef = rootModelRef ?? currentModelRef;
  writeRef.value = {
    ...(writeRef.value ?? {}),
    ...updates,
  };
}
