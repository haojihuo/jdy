<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { copyWithTip, downloadQrPoster, h5EntryUrl, printQrPoster, renderQr } from './h5-entry';

defineOptions({ name: 'H5QrPanel' });

const props = defineProps<{
  companyId: number;
  companyName: string;
  /** 后台给的地址；没有就按本站拼 */
  url?: string;
  /** 顶栏弹层用：小一号，不显示打印 */
  compact?: boolean;
}>();

const entryUrl = computed(() => {
  const given = props.url?.trim() ?? '';
  return /^https?:\/\//.test(given) ? given : h5EntryUrl(props.companyId);
});
const qr = ref('');
const failed = ref(false);
const working = ref(false);

watch(
  entryUrl,
  async (url) => {
    qr.value = '';
    failed.value = false;
    if (!url) return;
    try {
      const image = await renderQr(url);
      if (entryUrl.value === url) qr.value = image;
    } catch {
      failed.value = true;
    }
  },
  { immediate: true },
);

async function output(action: typeof downloadQrPoster, failText: string) {
  if (working.value || !entryUrl.value) return;
  working.value = true;
  try {
    await action(entryUrl.value, props.companyName);
  } catch {
    ElMessage.error(failText);
  } finally {
    working.value = false;
  }
}
</script>

<template>
  <div class="h5-qr" :class="{ 'h5-qr--compact': compact }">
    <p class="h5-qr__name">{{ companyName || '本企业' }}</p>
    <div class="h5-qr__code">
      <img v-if="qr" :src="qr" alt="本企业手机端二维码" />
      <span v-else>{{ failed || !entryUrl ? '二维码没有生成，请刷新页面' : '正在生成…' }}</span>
    </div>
    <p class="h5-qr__tip">微信或浏览器扫码打开，用手机号和密码登录</p>
    <p class="h5-qr__url">{{ entryUrl }}</p>
    <div class="h5-qr__actions">
      <ElButton
        type="primary"
        :loading="working"
        data-test="qr-download"
        @click="output(downloadQrPoster, '图片没有生成，请换个浏览器再试')"
      >
        下载图片
      </ElButton>
      <ElButton
        data-test="qr-copy"
        @click="copyWithTip(entryUrl, '链接已复制，可以发到员工群里')"
      >
        复制链接
      </ElButton>
      <ElButton
        v-if="!compact"
        @click="output(printQrPoster, '没能打印，请先下载图片再打印')"
      >
        打印
      </ElButton>
    </div>
  </div>
</template>

<style scoped lang="scss">
.h5-qr {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: 0;
}

.h5-qr__name {
  max-width: 100%;
  margin: 0 0 12px;
  color: var(--el-text-color-primary);
  font-size: 16px;
  font-weight: 600;
  line-height: 24px;
  text-align: center;
  overflow-wrap: anywhere;
}

.h5-qr__code {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 220px;
  height: 220px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  // 深色主题下二维码也要白底，否则扫不出来
  background: #fff;
  color: #6b7280;
  font-size: 13px;

  img {
    width: 208px;
    height: 208px;
  }
}

.h5-qr__tip {
  margin: 12px 0 4px;
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 20px;
  text-align: center;
}

.h5-qr__url {
  max-width: 100%;
  margin: 0 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 18px;
  text-align: center;
  overflow-wrap: anywhere;
  user-select: all;
}

.h5-qr__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  justify-content: center;

  .el-button + .el-button {
    margin-left: 0;
  }
}

.h5-qr--compact {
  .h5-qr__code {
    width: 190px;
    height: 190px;

    img {
      width: 180px;
      height: 180px;
    }
  }

  .h5-qr__actions {
    width: 100%;

    .el-button {
      flex: 1;
    }
  }
}
</style>
