<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElDialog, ElMessage, ElSkeleton } from 'element-plus';
import { fetchMarketProduct, operateMarketInstallation } from '@/service/api/market';
import MarketBindingsEditor from '@/components/market/market-bindings-editor.vue';
import { handleMarketError } from '@/components/market/use-market-error';
import { fromInstallerBindings, toInstallerBindings } from '@/components/market/market-utils';

/**
 * 装好之后改角色 / 部门绑定（PUT /market/installations/{iid}/bindings → MA 转 MI repair 任务，带 bindings）。
 * 角色与部门占位取自商品当前版本的 inventory；已有绑定由 installer 回显（installation.bindings，MI 待补，没有就从默认开始）。
 * 注意（MI 交接单已知问题）：repair 的重新绑定只更新实例上的绑定，已装对象里的成员 / 部门不会回写。
 */
defineOptions({ name: 'MarketBindingsDialog' });

const props = defineProps<{ installation: Api.Market.Installation | null; license: Api.Market.License | null }>();
const emit = defineEmits<{ close: [] }>();

const loading = ref(false);
const saving = ref(false);
const inv = ref<Api.Market.Inventory | null>(null);
const model = ref<Api.Market.Bindings>({ roles: {}, departments: {} });

const open = computed({
  get: () => props.installation !== null,
  set: (v) => {
    if (!v) emit('close');
  },
});

watch(
  () => props.installation,
  async (i) => {
    if (!i) return;
    model.value = fromInstallerBindings(i.bindings ?? null);
    inv.value = null;
    if (!props.license?.product_code) return;
    loading.value = true;
    try {
      const p = await fetchMarketProduct(props.license.product_code);
      const v = p.versions.find((x) => x.id === i.version_id) ?? p.version;
      inv.value = v?.inventory ?? null;
    } catch (e) {
      handleMarketError(e, '加载失败');
    } finally {
      loading.value = false;
    }
  },
);

function formName(key: string) {
  const k = key.replace(/^form:/, '');
  return inv.value?.forms?.find((f) => f.key === k || f.key === key)?.name ?? k;
}

async function save() {
  if (!props.installation) return;
  saving.value = true;
  try {
    const r = await operateMarketInstallation(props.installation.installation_id, 'bindings', { bindings: toInstallerBindings(model.value) });
    ElMessage.success('已保存到这个安装实例；已装好的审批人、部门设置不会自动改，需要的话到设计里调整');
    emit('close');
  } catch (e) {
    handleMarketError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="open" title="角色与部门绑定" width="760px" append-to-body>
    <ElSkeleton v-if="loading" :rows="5" animated />
    <MarketBindingsEditor v-else v-model="model" :roles="inv?.roles ?? []" :departments="inv?.departments ?? []" :object-name="formName" />
    <template #footer>
      <ElButton @click="open = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
    </template>
  </ElDialog>
</template>
