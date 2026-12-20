<script setup lang="ts">
import { computed, onBeforeUnmount } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import SupportViewBanner from './support-banner.vue';
import { supportBannerMounted, useSupportSession } from './support-runtime';

/**
 * Y3 代查看外壳（App.vue，所有布局都生效）：
 *  - 全屏页（blank 布局）没有 base 布局横幅时补一条浮动红条；
 *  - 拦掉只读身份不该进的页面（个人中心 / 改密、费用中心、伙伴中心、服务商、平台管理、安全设置）。
 *    只是体验层：真正的拦截在网关（只读 token 只放 GET 白名单）。
 */
defineOptions({ name: 'SupportViewShell' });

const { active } = useSupportSession();
const router = useRouter();
const BLOCKED = ['user-center', 'plan-center', 'partner-center', 'partner-join', 'service-provider', 'platform-manage', 'org-security', 'delegate-enter'];

let removeGuard: (() => void) | undefined;
if (active) {
  removeGuard = router.beforeEach(to => {
    const name = typeof to.name === 'string' ? to.name : '';
    if (BLOCKED.some(p => name === p || name.startsWith(`${p}_`))) {
      ElMessage.warning('代查看是只读的，不能进入该页面');
      return to.name === 'root' ? true : { name: 'root' };
    }
    return true;
  });
}
onBeforeUnmount(() => removeGuard?.());

const showFloating = computed(() => active && supportBannerMounted.value <= 0);
</script>

<template>
  <SupportViewBanner v-if="showFloating" floating />
</template>
