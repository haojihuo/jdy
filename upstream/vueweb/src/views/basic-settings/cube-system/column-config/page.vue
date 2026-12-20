<script setup lang="ts">
import { ref } from 'vue';
import type { TreeNode } from '@/service/api/system-column';
import ColumnPreview from './preview.vue';
import ColumnTree from './tree.vue';

defineOptions({ name: 'CubeSystemColumnPage' });

const props = withDefaults(
  defineProps<{
    systemAppId?: number;
    systemName?: string;
    /** 首次加载后要选中的栏目节点 id */
    initialNodeId?: string;
  }>(),
  {
    systemAppId: 0,
    systemName: '',
    initialNodeId: '',
  },
);

const emit = defineEmits<{
  openFormDesigner: [
    payload: { mode: 'create' | 'edit'; formId: string; formName: string; columnId: number },
  ];
  openFormPrint: [
    payload: { mode: 'create' | 'edit'; formId: string; formName: string; columnId: number },
  ];
  back: [];
}>();

const activeLeaf = ref<TreeNode | null>(null);
const treeRef = ref<InstanceType<typeof ColumnTree> | null>(null);
const previewRef = ref<InstanceType<typeof ColumnPreview> | null>(null);

function renameFormById(formId: string, name: string, version?: number) {
  treeRef.value?.renameFormById(formId, name, version);
}

async function reloadFormPreview(): Promise<void> {
  await previewRef.value?.reloadFormPreview();
}

defineExpose({ renameFormById, reloadFormPreview });
</script>

<template>
  <div
    class="column-page cube-column-layout h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden sm:flex-row"
    :data-ai-system="props.systemAppId"
  >
    <ColumnTree
      ref="treeRef"
      :system-app-id="props.systemAppId"
      :system-name="props.systemName"
      :initial-node-id="props.initialNodeId"
      @active-change="activeLeaf = $event"
      @open-form-designer="emit('openFormDesigner', $event)"
    />
    <ColumnPreview
      ref="previewRef"
      :system-app-id="props.systemAppId"
      :active-leaf="activeLeaf"
      @back="emit('back')"
      @open-form-designer="emit('openFormDesigner', $event)"
      @open-form-print="emit('openFormPrint', $event)"
    />
  </div>
</template>

<style scoped lang="scss">
.cube-column-layout {
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: stretch;
  min-height: 0;
  overflow: hidden;

  @media (width >= 640px) {
    flex-direction: row;
  }

  > .column-page__main.cube-form-preview-chrome {
    flex: 1;
    min-width: 0;
    margin-left: -1px;
  }
}
</style>
