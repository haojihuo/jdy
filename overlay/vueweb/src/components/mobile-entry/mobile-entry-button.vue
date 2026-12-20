<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { Iphone } from '@element-plus/icons-vue';
import { useAuthStore } from '@/store/modules/auth';
import { bindGuideRequest } from './h5-entry';
import H5QrPanel from './h5-qr-panel.vue';

/** 顶栏「手机端入口」：所有登录的企业成员可见；「绑定公众号」只给有微信服务权限的管理员 */
defineOptions({ name: 'MobileEntryButton' });

const router = useRouter();
const authStore = useAuthStore();
const visible = ref(false);

const companyId = computed(() => Number(authStore.userInfo.companyId) || 0);
const companyName = computed(() => authStore.userInfo.companyName?.trim() || '');
const canBind = computed(() => authStore.wechatServiceAccess === 'edit');

// 权限可能是登录后才给的，打开时再问一次
watch(visible, (open) => {
  if (open) authStore.refreshWechatServiceAccess();
});

function openBindGuide() {
  visible.value = false;
  bindGuideRequest.value += 1;
  router
    .push({ name: 'user-center_wechat-service', query: { guide: '1' } })
    .catch(() => undefined);
}
</script>

<template>
  <ElPopover
    v-if="authStore.isLogin && companyId > 0"
    v-model:visible="visible"
    trigger="click"
    placement="bottom-end"
    :width="300"
  >
    <template #reference>
      <span class="inline-flex" data-test="mobile-entry-button">
        <ElButton
          text
          class="h-[36px] text-icon"
          title="手机端入口"
          aria-label="手机端入口"
          aria-haspopup="dialog"
        >
          <ElIcon :size="18"><Iphone /></ElIcon>
        </ElButton>
      </span>
    </template>
    <div v-if="visible" data-test="mobile-entry-popover">
      <H5QrPanel :company-id="companyId" :company-name="companyName" compact />
      <ElButton
        v-if="canBind"
        class="mt-12px w-full"
        data-test="open-bind-guide"
        @click="openBindGuide"
      >
        绑定公众号
      </ElButton>
    </div>
  </ElPopover>
</template>
