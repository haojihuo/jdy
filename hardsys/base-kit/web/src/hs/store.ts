/** 会话态（ai-locked）：/api/me 的结果 + 权限判断。 */
import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { platform, type Me } from './api';

export const useHsStore = defineStore('hs', () => {
  const me = ref<Me | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);

  async function load(): Promise<void> {
    loading.value = true;
    error.value = null;
    try {
      me.value = await platform.me();
    } catch (e) {
      error.value = (e as { message?: string })?.message ?? '加载失败';
      throw e;
    } finally {
      loading.value = false;
    }
  }

  const user = computed(() => me.value?.user ?? null);
  const permissions = computed(() => me.value?.permissions ?? {});
  const menus = computed(() => me.value?.menus ?? []);
  const systemName = computed(() => me.value?.system.name ?? '');
  const isSuperAdmin = computed(() => user.value?.level === 'super_admin');
  const isAdmin = computed(() => user.value?.level === 'super_admin' || user.value?.level === 'admin');

  function can(permission: string): boolean {
    return permission in permissions.value;
  }
  function scope(permission: string): 'self' | 'dept' | 'all' | null {
    return permissions.value[permission] ?? null;
  }

  return { me, loading, error, load, user, permissions, menus, systemName, isSuperAdmin, isAdmin, can, scope };
});
