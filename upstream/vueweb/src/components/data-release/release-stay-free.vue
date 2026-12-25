<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElMessage } from 'element-plus';
import { postStayFree, stayFreeOver } from '@/service/api/release-me';
import { useReleaseStore } from '@/store/modules/data-release';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { type StayFreeOver, overText } from './release-model';

/** 改用免费版：没超额才能提交；超了就列出每项差多少 */
defineOptions({ name: 'ReleaseStayFree' });

const store = useReleaseStore();
const over = ref<StayFreeOver[]>([]);
const error = ref('');
const saving = ref(false);
const unknown = computed(() => over.value.length === 0 && store.me?.stay_free?.unknown === true);
const blocked = computed(() => over.value.length > 0 || store.me?.stay_free?.ok !== true);

watch(
  () => store.stayFreeOpen,
  (open) => {
    if (!open) return;
    error.value = '';
    over.value = store.me?.stay_free?.over ?? [];
  },
);

async function submit() {
  if (saving.value || blocked.value) return;
  saving.value = true;
  error.value = '';
  try {
    await postStayFree();
    store.stayFreeOpen = false;
    ElMessage.success('已改用免费版，约 1 分钟后所有功能按免费版恢复');
    await store.refresh();
  } catch (e) {
    const latest = stayFreeOver(e);
    if (latest) over.value = latest;
    error.value = latest ? '现在的用量超过免费版，没有改成' : jdy2ErrorMessage(e, '没有改成功，请稍后再试');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="store.stayFreeOpen" title="改用免费版" width="min(480px, calc(100vw - 24px))" append-to-body :close-on-click-modal="false">
    <template v-if="blocked">
      <ElAlert type="warning" :closable="false" :title="unknown ? '有几项用量没查到，暂时不能改，请稍后再试。' : '现在的用量超过免费版，减到上限以内才能改。'" />
      <ul class="release-stay-free__over">
        <li v-for="o in over" :key="o.key">{{ overText(o) }}</li>
        <li v-if="!over.length && !unknown">没有查到具体差多少，请稍后再打开看看。</li>
      </ul>
    </template>
    <p v-else class="m-0 lh-24px">改用后，系统不会因为到期停用，数据保留；付费功能不能用，用量按免费版的上限算。以后随时可以再买套餐。</p>
    <div v-if="error" class="release-stay-free__error">{{ error }}</div>
    <template #footer>
      <ElButton @click="store.stayFreeOpen = false">{{ blocked ? '知道了' : '取消' }}</ElButton>
      <ElButton v-if="!blocked" type="primary" :loading="saving" @click="submit">确定改用免费版</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.release-stay-free__over {
  margin: 12px 0 0;
  padding-left: 18px;
  line-height: 1.8;
  list-style: disc;
}

.release-stay-free__error {
  margin-top: 8px;
  color: var(--el-color-danger);
  font-size: 13px;
}
</style>
