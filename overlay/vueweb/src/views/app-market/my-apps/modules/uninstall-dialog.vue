<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElInput, ElRadio, ElRadioGroup } from 'element-plus';
import { operateMarketInstallation } from '@/service/api/market';
import { handleMarketError } from '@/components/market/use-market-error';

/**
 * 卸载（M3 §7，模式按 MI UninstallHandler::MODES）：
 *   keep             保留系统和数据：只解除市场管理，系统和数据都留给企业（托管安装的转成自己的副本）；
 *   export_keep_30d  导出数据后删除：先导出（每张表单一个 CSV + 配置快照，不含附件文件），再删；导出文件保留 30 天；
 *   delete_now       立即删除：系统和数据一起删，不能恢复（需要输入应用名确认）。
 * MI 另有 export_then_delete（导出后删，导出文件按默认期限保留），这里不单列。
 */
defineOptions({ name: 'MarketUninstallDialog' });

const props = defineProps<{ installation: Api.Market.Installation | null; title: string }>();
const emit = defineEmits<{ close: []; started: [taskId: string, title: string] }>();

const mode = ref<'keep' | 'export_keep_30d' | 'delete_now'>('keep');
const confirmText = ref('');
const saving = ref(false);

const open = computed({
  get: () => props.installation !== null,
  set: (v) => {
    if (!v) emit('close');
  },
});

watch(
  () => props.installation,
  () => {
    mode.value = 'keep';
    confirmText.value = '';
  },
);

const canSubmit = computed(() => mode.value !== 'delete_now' || confirmText.value.trim() === props.title);

async function submit() {
  if (!props.installation) return;
  saving.value = true;
  try {
    const r = await operateMarketInstallation(props.installation.installation_id, 'uninstall', { mode: mode.value });
    emit('started', r.task_id, `卸载「${props.title}」`);
    emit('close');
  } catch (e) {
    handleMarketError(e, '卸载失败');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="open" :title="`卸载「${title}」`" width="520px" append-to-body>
    <ElRadioGroup v-model="mode" class="mud">
      <ElRadio value="keep">
        <b>保留系统和数据</b>
        <small>只解除应用市场的管理，系统和数据都留给你，之后不再随市场升级（推荐）</small>
      </ElRadio>
      <ElRadio value="export_keep_30d">
        <b>导出数据后删除</b>
        <small>先导出数据：每张表单一个 CSV 文件 + 一份配置快照（不含附件文件），再删除系统；导出文件保留 30 天</small>
      </ElRadio>
      <ElRadio value="delete_now">
        <b>立即删除</b>
        <small>系统和数据一起删除，不能恢复</small>
      </ElRadio>
    </ElRadioGroup>
    <template v-if="mode === 'delete_now'">
      <ElAlert type="error" :closable="false" show-icon title="删除后不能恢复；授权保留，之后可以重新安装（数据不会回来）" class="mt-12px" />
      <p class="mud__confirm">输入应用名「{{ title }}」确认：</p>
      <ElInput v-model="confirmText" :placeholder="title" />
    </template>
    <p class="mud__note">卸载不会退款；未安装过的授权可以在订单里申请「未使用退款」。</p>
    <template #footer>
      <ElButton @click="open = false">取消</ElButton>
      <ElButton :type="mode === 'delete_now' ? 'danger' : 'primary'" :disabled="!canSubmit" :loading="saving" @click="submit">确认卸载</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.mud {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 10px;

  :deep(.el-radio) {
    height: auto;
    margin-right: 0;
    padding: 10px 12px;
    border-radius: 8px;
    border: 1px solid var(--el-border-color-lighter);
    white-space: normal;
  }

  :deep(.el-radio__label) {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  small {
    font-size: 12px;
    font-weight: 400;
    color: var(--el-text-color-secondary);
  }

  &__confirm {
    margin: 12px 0 6px;
    font-size: 13px;
  }

  &__note {
    margin: 12px 0 0;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
}
</style>
