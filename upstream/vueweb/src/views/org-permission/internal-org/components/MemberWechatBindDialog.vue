<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import {
  confirmMemberWechatBind,
  createMemberWechatBindTicket,
  fetchWechatBindStatus,
} from '@/service/api/auth';
import {
  WECHAT_MEMBER_BIND_MESSAGE_TYPE,
  isWechatOpenMessageOrigin,
  jdy2AcceptWechatOpenMessage, // jdy2-audit: Z-066 import
  mountWechatOpenPlatformQr,
} from '@/utils/wechat-open-platform';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'MemberWechatBindDialog' });

const visible = defineModel<boolean>('visible', { required: true });

const props = defineProps<{
  targetUserId: number;
  targetName: string;
  targetPhone: string;
}>();

const emit = defineEmits<{
  success: [];
}>();

const QR_CONTAINER_ID = 'wechat_member_bind_qr_container';
const loadError = ref('');
const qrLoading = ref(false);
const confirming = ref(false);
const backendConfigError = ref('');
const ticketInfo = ref<{
  bindTicket: string;
  oauthState: string;
  displayName: string;
  mobileMasked: string;
} | null>(null);

function extractApiErrorMessage(error: unknown, fallback: string): string {
  const err = error as {
    response?: { data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return err?.message || fallback;
}

async function onBindMessage(event: MessageEvent) {
  // jdy2-audit: Z-066 listener —— state 和消息来源（二维码 iframe）对不上的一律不处理
  if (!jdy2AcceptWechatOpenMessage('member_bind', event)) return;
  if (!isWechatOpenMessageOrigin(event.origin)) {
    return;
  }

  const data = event.data as { type?: string; code?: string; state?: string } | null;
  if (!data || data.type !== WECHAT_MEMBER_BIND_MESSAGE_TYPE || !data.code) {
    return;
  }

  const ticket = ticketInfo.value?.bindTicket;
  if (!ticket) {
    ElMessage.error('代绑票据已失效，请关闭后重试');
    return;
  }

  if (data.state && data.state !== ticket) {
    ElMessage.error('授权状态校验失败，请重新扫码');
    return;
  }

  confirming.value = true;
  try {
    await confirmMemberWechatBind(ticket, data.code);
    ElMessage.success('微信绑定成功');
    emit('success');
    visible.value = false;
  } catch (error) {
    ElMessage.error(extractApiErrorMessage(error, '微信绑定失败'));
  } finally {
    confirming.value = false;
  }
}

async function renderQr() {
  if (props.targetUserId <= 0) {
    loadError.value = '成员信息无效';
    return;
  }

  loadError.value = '';
  backendConfigError.value = '';
  ticketInfo.value = null;
  qrLoading.value = true;
  await nextTick();

  try {
    const status = await fetchWechatBindStatus();
    if (!status.open_platform.secret_configured) {
      backendConfigError.value =
        '服务端未配置 WECHAT_OPEN_APP_SECRET，请在 users-service/.env 填入开放平台网站应用 AppSecret 后重启服务。';
      return;
    }

    const ticket = await createMemberWechatBindTicket(props.targetUserId);
    ticketInfo.value = {
      bindTicket: ticket.bind_ticket,
      oauthState: ticket.oauth_state,
      displayName: ticket.target_display_name,
      mobileMasked: ticket.target_mobile_masked,
    };

    await mountWechatOpenPlatformQr(QR_CONTAINER_ID, 'member_bind', {
      state: ticket.oauth_state,
    });
  } catch (error) {
    loadError.value = extractApiErrorMessage(error, '二维码加载失败');
  } finally {
    qrLoading.value = false;
  }
}

watch(
  visible,
  (open) => {
    if (open) {
      renderQr().catch(() => undefined);
    }
  },
  { immediate: true },
);

onMounted(() => {
  window.addEventListener('message', onBindMessage);
});

onBeforeUnmount(() => {
  window.removeEventListener('message', onBindMessage);
});
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="绑定微信"
    width="420px"
    :show-fullscreen="false"
    align-center
    :close-on-click-modal="false"
    :close-on-press-escape="!confirming"
    class="member-wechat-bind-dialog"
  >
    <div v-loading="confirming" class="wechat-bind-dialog__body">
      <p class="wechat-bind-dialog__tip">
        请成员
        <strong>{{ ticketInfo?.displayName || props.targetName }}</strong>
        （{{
          ticketInfo?.mobileMasked || props.targetPhone
        }}）使用微信扫描下方二维码，在手机上确认后即可完成绑定。
      </p>

      <div v-if="loadError" class="wechat-bind-dialog__error">
        {{ loadError }}
      </div>

      <div v-if="backendConfigError" class="wechat-bind-dialog__error">
        {{ backendConfigError }}
      </div>

      <div v-loading="qrLoading" class="wechat-bind-dialog__qr">
        <div :id="QR_CONTAINER_ID" class="wechat-bind-dialog__qr-inner" />
      </div>
    </div>
  </StandardDialog>
</template>

<style scoped lang="scss">
.wechat-bind-dialog__body {
  min-height: 320px;
}

.wechat-bind-dialog__tip {
  margin: 0 0 16px;
  font-size: 14px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.wechat-bind-dialog__error {
  margin-bottom: 12px;
  font-size: 13px;
  color: var(--el-color-danger);
}

.wechat-bind-dialog__qr {
  display: flex;
  justify-content: center;
  min-height: 300px;
}

.wechat-bind-dialog__qr-inner {
  display: flex;
  justify-content: center;
  width: 100%;
}
</style>
