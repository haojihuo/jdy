<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import QRCode from 'qrcode';
import {
  createWeixinMemberBindTicket,
  extractWeixinErrorMessage,
  fetchWeixinMemberBindStatus,
} from '@/service/api/weixin';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'WeixinOaBindDialog' });

const visible = defineModel<boolean>('visible', { required: true });

const props = defineProps<{
  targetUserId?: number;
  targetName?: string;
}>();

const emit = defineEmits<{
  success: [];
}>();

/** Unicode escapes keep Windows Write encoding stable */
const t = {
  title: '\u7ED1\u5B9A\u4F01\u4E1A\u670D\u52A1\u53F7',
  titleSep: ' \u00B7 ',
  tip: '\u8BF7\u4F7F\u7528\u5FAE\u4FE1\u626B\u7801\u5B8C\u6210\u4F01\u4E1A\u670D\u52A1\u53F7\u6388\u6743\u7ED1\u5B9A\uFF0C\u6388\u6743\u6210\u529F\u540E\u672C\u7A97\u53E3\u5C06\u81EA\u52A8\u5173\u95ED',
  qrAlt: '\u4F01\u4E1A\u670D\u52A1\u53F7\u6388\u6743\u4E8C\u7EF4\u7801',
  qrLoading: '\u4E8C\u7EF4\u7801\u52A0\u8F7D\u4E2D\u2026',
  hint: '\u626B\u7801\u540E\u8BF7\u5728\u5FAE\u4FE1\u5185\u786E\u8BA4\u6388\u6743',
  bindOk: '\u4F01\u4E1A\u670D\u52A1\u53F7\u7ED1\u5B9A\u6210\u529F',
  loadFailed: '\u52A0\u8F7D\u7ED1\u5B9A\u4E8C\u7EF4\u7801\u5931\u8D25',
};

const qrLoading = ref(false);
const loadError = ref('');
const qrDataUrl = ref('');
const authorizeUrl = ref('');
let pollTimer: ReturnType<typeof setInterval> | null = null;

const dialogTitle = computed(() => {
  const name = props.targetName?.trim();
  return name ? `${t.title}${t.titleSep}${name}` : t.title;
});

function buildRedirectUri() {
  return `${window.location.origin}/user-center/weixin-oa-bind-callback`;
}

function stopPolling() {
  if (pollTimer) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
}

async function pollBound() {
  try {
    const status = await fetchWeixinMemberBindStatus(props.targetUserId);
    if (status.bound) {
      stopPolling();
      ElMessage.success(t.bindOk);
      emit('success');
      visible.value = false;
    }
  } catch {
    // ignore transient poll errors
  }
}

async function renderQr() {
  loadError.value = '';
  qrDataUrl.value = '';
  authorizeUrl.value = '';
  qrLoading.value = true;
  stopPolling();

  try {
    const ticket = await createWeixinMemberBindTicket({
      redirect_uri: buildRedirectUri(),
      target_user_id: props.targetUserId,
      scope: 'snsapi_userinfo',
    });
    authorizeUrl.value = ticket.authorize_url;
    await nextTick();
    qrDataUrl.value = await QRCode.toDataURL(ticket.authorize_url, {
      width: 220,
      margin: 1,
    });
    pollTimer = setInterval(() => {
      pollBound().catch(() => undefined);
    }, 2500);
  } catch (error) {
    loadError.value = extractWeixinErrorMessage(error, t.loadFailed);
  } finally {
    qrLoading.value = false;
  }
}

watch(visible, (open) => {
  if (open) {
    renderQr().catch(() => undefined);
  } else {
    stopPolling();
    qrDataUrl.value = '';
    authorizeUrl.value = '';
    loadError.value = '';
  }
});

onBeforeUnmount(() => {
  stopPolling();
});
</script>

<template>
  <StandardDialog
    v-model="visible"
    :title="dialogTitle"
    width="480px"
    :show-fullscreen="false"
    class="weixin-oa-bind-dialog"
  >
    <div v-loading="qrLoading" class="weixin-oa-bind-dialog__body">
      <p class="weixin-oa-bind-dialog__tip">{{ t.tip }}</p>
      <div v-if="loadError" class="weixin-oa-bind-dialog__error">{{ loadError }}</div>
      <div v-else class="weixin-oa-bind-dialog__qr">
        <img v-if="qrDataUrl" :src="qrDataUrl" :alt="t.qrAlt" />
        <p v-else class="weixin-oa-bind-dialog__placeholder">{{ t.qrLoading }}</p>
      </div>
      <p v-if="authorizeUrl" class="weixin-oa-bind-dialog__hint">{{ t.hint }}</p>
    </div>
  </StandardDialog>
</template>

<style scoped lang="scss">
.weixin-oa-bind-dialog__body {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.weixin-oa-bind-dialog__tip {
  margin: 0;
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 1.6;
}

.weixin-oa-bind-dialog__error {
  color: var(--el-color-danger);
  font-size: 13px;
  line-height: 1.5;
}

.weixin-oa-bind-dialog__qr {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 240px;
  padding: 16px;
  background: #fafafa;
  border: 1px solid #ebeef5;
  border-radius: 8px;

  img {
    width: 220px;
    height: 220px;
  }
}

.weixin-oa-bind-dialog__placeholder {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}

.weixin-oa-bind-dialog__hint {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  text-align: center;
}
</style>
