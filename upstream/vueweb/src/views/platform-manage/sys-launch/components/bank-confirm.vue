<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElDialog, ElSkeleton } from 'element-plus';
import { type LaunchItem, launchErrorInfo, previewLaunchBank, testLaunchItem } from '@/service/api/launch';
import { groupDigits } from './launch-cards';

/** 对公账户第二次核对：显示客户会看到的完整内容，勾选后才能启用 */
defineOptions({ name: 'LaunchBankConfirm' });

const props = defineProps<{ item: LaunchItem | null }>();
const emit = defineEmits<{ close: []; done: [item: LaunchItem]; stale: [] }>();

const visible = computed({ get: () => props.item !== null, set: (v) => !v && emit('close') });
const values = ref<Record<string, string> | null>(null);
const checked = ref(false);
const busy = ref(false);
const error = ref('');

const rows = computed(() =>
  values.value
    ? [
        ['收款户名', values.value.payee_name],
        ['收款账号', groupDigits(values.value.payee_account ?? '')],
        ['开户银行', [values.value.payee_bank, values.value.payee_branch].filter(Boolean).join(' ')],
      ]
    : [],
);

function fail(e: unknown) {
  const info = launchErrorInfo(e);
  if (info.cancelled) {
    emit('close');
    return;
  }
  error.value = info.message;
  if (info.code === 'LAUNCH_CONFLICT') emit('stale');
}

watch(
  () => props.item,
  async (it, old) => {
    if (it && old && it.version === old.version) return;
    values.value = null;
    checked.value = false;
    error.value = '';
    if (!it) return;
    try {
      const r = await previewLaunchBank(it.version);
      if (props.item?.version === it.version) values.value = r.values;
    } catch (e) {
      fail(e);
    }
  },
);

async function confirm() {
  if (!props.item || !checked.value) return;
  busy.value = true;
  error.value = '';
  try {
    emit('done', await testLaunchItem('BANK_TRANSFER', props.item.version, true));
  } catch (e) {
    fail(e);
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="visible" title="核对收款账户" width="520px" align-center destroy-on-close :close-on-click-modal="false">
    <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="mb-12px" />
    <ElSkeleton v-if="!values && !error" :rows="3" animated />
    <div v-else-if="values" data-test="bank-confirm">
      <p class="bc-lead">请拿着开户资料，逐位核对。客户会按这个账户转账，填错了钱很难追回。</p>
      <dl class="bc-list">
        <div v-for="r in rows" :key="r[0]">
          <dt>{{ r[0] }}</dt>
          <dd>{{ r[1] }}</dd>
        </div>
      </dl>
      <ElCheckbox v-model="checked">我已对照开户资料逐位核对，完全一致</ElCheckbox>
    </div>
    <template #footer>
      <ElButton @click="visible = false">先不启用</ElButton>
      <ElButton type="primary" :disabled="!checked || !values" :loading="busy" @click="confirm">确认并启用</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.bc-lead {
  margin: 0 0 14px;
  line-height: 1.7;
}

.bc-list {
  margin: 0 0 14px;
  padding: 14px 16px;
  border: 1px solid var(--el-border-color);
  border-radius: 8px;

  div {
    display: flex;
    gap: 12px;
    padding: 6px 0;
  }

  dt {
    flex: 0 0 72px;
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
    font-size: 17px;
    font-weight: 600;
    word-break: break-all;
    font-variant-numeric: tabular-nums;
  }
}
</style>
