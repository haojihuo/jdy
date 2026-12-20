import { ref } from 'vue';
import { type TenantLogContext, fetchTenantLogContext } from '@/service/api/log-center';

/** 企业端日志页先取「我能看什么」（角色、免费 / 完整版、可回看天数）；取不到时页面显示错误，不渲染查询表 */
export function useTenantLogContext() {
  const context = ref<TenantLogContext | null>(null);
  const error = ref('');
  const loading = ref(true);

  async function load() {
    loading.value = true;
    error.value = '';
    try {
      context.value = await fetchTenantLogContext();
    } catch (e) {
      error.value = (e as Error).message || '加载失败';
    } finally {
      loading.value = false;
    }
  }

  void load();

  return { context, error, loading, reload: load };
}

export function tierHint(ctx: TenantLogContext | null): string {
  if (!ctx) return '';
  return ctx.tier === 'full'
    ? `可查看最近 ${ctx.days} 天的记录。`
    : `当前套餐可查看最近 ${ctx.basic_days} 天的登录记录；升级套餐后可查看 ${ctx.full_days} 天，并开放操作日志、平台操作记录与导出。`;
}
