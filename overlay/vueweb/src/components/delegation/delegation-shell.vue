<script setup lang="ts">
import { computed, onBeforeUnmount } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { delegateBannerMounted, useDelegateSession } from './delegate-state';
import { exitDelegation } from './delegate-runtime';

/**
 * 委托模式外壳（挂在 App.vue，所有布局都生效）：
 *  - 全屏页面（blank 布局：表单设计器、数据工厂设计器……）没有 base 布局的横幅，这里补一条浮动提示条；
 *  - 拦掉委托身份不该进的页面（个人中心 / 改密、费用中心、合作伙伴中心、服务商、平台管理、企业认证）。
 *    这只是体验层：真正的拦截在网关（委托 token 的路由白名单 / 黑名单），前端拦不拦都不影响安全。
 * 非委托模式什么都不做。
 */
defineOptions({ name: 'DelegationShell' });

const { active, info, remainingText } = useDelegateSession();
const router = useRouter();

const BLOCKED_PREFIXES = ['user-center', 'plan-center', 'partner-center', 'partner-join', 'service-provider', 'platform-manage', 'delegate-enter'];

let removeGuard: (() => void) | undefined;
if (active) {
  removeGuard = router.beforeEach((to) => {
    const name = typeof to.name === 'string' ? to.name : '';
    // delegate-enter 只在「已结束」状态才有意义，委托中访问它没有用途
    if (BLOCKED_PREFIXES.some((p) => name === p || name.startsWith(`${p}_`))) {
      ElMessage.warning('委托模式下不能访问该页面');
      return to.name === 'root' ? true : { name: 'root' };
    }
    return true;
  });
}
onBeforeUnmount(() => removeGuard?.());

const showFloating = computed(() => active && delegateBannerMounted.value <= 0);
const isProd = computed(() => info?.mode === 'production');
</script>

<template>
  <div v-if="showFloating" class="dlg-float" :class="isProd ? 'dlg-float--prod' : 'dlg-float--sandbox'">
    <span>委托模式 · {{ isProd ? '生产' : '沙箱' }}<template v-if="remainingText"> · 剩余 {{ remainingText }}</template></span>
    <button type="button" @click="exitDelegation()">退出</button>
  </div>
</template>

<style scoped>
.dlg-float {
  position: fixed;
  top: 8px;
  left: 50%;
  z-index: 10000;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 4px 6px 4px 14px;
  border-radius: 16px;
  font-size: 12px;
  color: #fff;
  transform: translateX(-50%);
  box-shadow: 0 4px 12px rgb(0 0 0 / 18%);
}
.dlg-float--sandbox {
  background: #ea580c;
}
.dlg-float--prod {
  background: #dc2626;
}
.dlg-float button {
  padding: 1px 10px;
  border: 1px solid rgb(255 255 255 / 70%);
  border-radius: 10px;
  background: transparent;
  color: #fff;
  cursor: pointer;
}
</style>
