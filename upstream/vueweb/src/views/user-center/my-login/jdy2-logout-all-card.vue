<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElMessage, ElMessageBox } from 'element-plus';
import { authorizedHttp } from '@/service/request/authorized-http';
import { useAuthStore } from '@/store/modules/auth';

/**
 * G3（2026-12-19，功能缺口第 6 项）：「退出所有设备」。
 * 接网关已有的 POST /api/v1/auth/logout-all（Jdy2AuthCacheController → users-service，吊销本人名下全部登录凭证，含当前这一个）。
 * 成功后本机也清掉登录状态回到登录页。放在「修改密码」页（补丁 99z-g3-account-self.mjs 挂上）。
 */
defineOptions({ name: 'Jdy2LogoutAllCard' });

const authStore = useAuthStore();
const busy = ref(false);

async function run() {
  try {
    await ElMessageBox.confirm(
      '会让你在所有电脑、手机、小程序上的登录全部失效（包括现在这个页面），之后需要重新登录。怀疑账号被别人用过时，建议同时修改密码。',
      '退出所有设备',
      { confirmButtonText: '全部退出', cancelButtonText: '取消', type: 'warning' },
    );
  } catch {
    return;
  }
  busy.value = true;
  try {
    await authorizedHttp.post('/api/v1/auth/logout-all');
    ElMessage.success('已退出所有设备，请重新登录');
    await authStore.logout();
  } catch (e) {
    const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
    ElMessage.error(msg || '退出失败，请稍后重试');
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <section class="jdy2-logout-all" data-testid="jdy2-logout-all">
    <div>
      <div class="jdy2-logout-all__title">退出所有设备</div>
      <div class="jdy2-logout-all__desc">在别的电脑或手机上忘了退出、或者怀疑账号被别人用过，可以一键让所有地方的登录失效。</div>
    </div>
    <ElButton type="danger" plain :loading="busy" @click="run">退出所有设备</ElButton>
  </section>
</template>

<style scoped lang="scss">
.jdy2-logout-all {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 16px 24px;
  background: #fff;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}

.jdy2-logout-all__title {
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.jdy2-logout-all__desc {
  margin-top: 4px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
</style>
