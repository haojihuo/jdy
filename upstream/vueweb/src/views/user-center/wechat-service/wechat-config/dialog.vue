<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import QRCode from 'qrcode';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'WechatConfigDialog' });

// jdy2-audit: Z-170 register origin —— 默认本站；H5 部署在别处时由 VITE_REGISTER_H5_ORIGIN 指定
const REGISTER_H5_ORIGIN =
  String(import.meta.env.VITE_REGISTER_H5_ORIGIN ?? '')
    .trim()
    .replace(/\/$/, '') || window.location.origin;

const visible = defineModel<boolean>({ required: true });

const props = defineProps<{
  companyId: number;
}>();

/** Unicode escapes keep Windows Write encoding stable */
const t = {
  title: '\u4F01\u4E1A\u6CE8\u518C\u767B\u5F55\u9875',
  qrAlt: '\u4F01\u4E1A\u6CE8\u518C\u767B\u5F55\u4E8C\u7EF4\u7801',
  qrLoading: '\u4E8C\u7EF4\u7801\u751F\u6210\u4E2D\u2026',
  companyIdInvalid:
    '\u5F53\u524D\u4F01\u4E1A ID \u65E0\u6548\uFF0C\u65E0\u6CD5\u751F\u6210\u6CE8\u518C\u4E8C\u7EF4\u7801',
  generateFailed: '\u4E8C\u7EF4\u7801\u751F\u6210\u5931\u8D25',
};

const qrLoading = ref(false);
const loadError = ref('');
const qrDataUrl = ref('');

const registerUrl = computed(() => {
  const id = Number(props.companyId);
  if (!Number.isInteger(id) || id < 1) return '';
  return `${REGISTER_H5_ORIGIN}/m/?cid=${id}`;
});

function resetState() {
  qrLoading.value = false;
  loadError.value = '';
  qrDataUrl.value = '';
}

async function renderQr() {
  loadError.value = '';
  qrDataUrl.value = '';

  const url = registerUrl.value;
  if (!url) {
    loadError.value = t.companyIdInvalid;
    return;
  }

  qrLoading.value = true;
  try {
    await nextTick();
    qrDataUrl.value = await QRCode.toDataURL(url, {
      width: 220,
      margin: 1,
    });
  } catch {
    loadError.value = t.generateFailed;
  } finally {
    qrLoading.value = false;
  }
}

watch(visible, (open) => {
  if (open) {
    renderQr().catch(() => undefined);
  } else {
    resetState();
  }
});
</script>

<template>
  <StandardDialog v-model="visible" :title="t.title" width="420px" :show-fullscreen="false">
    <div v-loading="qrLoading" class="wechat-config-dialog__body">
      <div v-if="loadError" class="wechat-config-dialog__error">{{ loadError }}</div>
      <div v-else class="wechat-config-dialog__qr">
        <img v-if="qrDataUrl" :src="qrDataUrl" :alt="t.qrAlt" />
        <p v-else class="wechat-config-dialog__placeholder">{{ t.qrLoading }}</p>
      </div>
    </div>
  </StandardDialog>
</template>

<style scoped lang="scss">
.wechat-config-dialog__body {
  display: flex;
  flex-direction: column;
}

.wechat-config-dialog__error {
  color: var(--el-color-danger);
  font-size: 13px;
  line-height: 1.5;
  text-align: center;
}

.wechat-config-dialog__qr {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  min-height: 260px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: var(--el-border-radius-base);
  background: var(--el-fill-color-light);

  img {
    width: 220px;
    height: 220px;
  }
}

.wechat-config-dialog__placeholder {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: var(--el-font-size-base);
}
</style>
