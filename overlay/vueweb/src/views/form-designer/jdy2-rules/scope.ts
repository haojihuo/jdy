import { type InjectionKey, type Ref, inject, provide } from 'vue';

/**
 * 表单校验规则（Z2）：设计器把「当前系统 / 栏目 / 是否有未保存修改」提供给表头里的「数据校验」按钮。
 * 由 overlay/patches.d/99-form-rules.mjs 在 views/form-designer/index.vue 里加一行 provideJdy2RulesScope(...)。
 */
export interface Jdy2RulesScope {
  systemId: Ref<number | undefined>;
  columnId: Ref<number | undefined>;
  dirty: Ref<boolean>;
}

export const JDY2_RULES_SCOPE_KEY: InjectionKey<Jdy2RulesScope> = Symbol('jdy2-rules-scope');

export function provideJdy2RulesScope(scope: Jdy2RulesScope): void {
  provide(JDY2_RULES_SCOPE_KEY, scope);
}

export function useJdy2RulesScope(): Jdy2RulesScope | null {
  return inject(JDY2_RULES_SCOPE_KEY, null);
}
