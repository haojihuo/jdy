<script setup lang="ts">
import { defineAsyncComponent, ref, watch } from 'vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import ApprovalFormView from '@/views/approval-app/components/approval-form-view.vue';
import { loadApprovalFormSchema } from '@/views/approval-app/utils/form-display';
import type { FormSchema } from '@/views/form-designer/types/schema';
import './docgen.scss';

defineOptions({ name: 'DocgenRecordViewDialog' });

/**
 * 只读查看一张关联单据。表单结构和内容都走平台自己的接口取，看不看得到由表单的权限决定；
 * 下面再挂一块「关联单据」，可以接着往上、往下查。
 */
const props = withDefaults(
  defineProps<{
    systemId: number;
    columnId: number;
    definitionId: number;
    recordId: string;
    title: string;
    depth?: number;
  }>(),
  { depth: 1 },
);

const visible = defineModel<boolean>('visible', { required: true });

// 和 links-panel 互相引用，这一头用异步组件断开
const DocgenLinksPanel = defineAsyncComponent(() => import('./links-panel.vue'));

const schema = ref<FormSchema | null>(null);
const loading = ref(false);
const failed = ref(false);
/** 「按来源更新」改了这张单据以后加一，让下面的表单重新取一遍内容 */
const formKey = ref(0);
let seq = 0;

async function load() {
  seq += 1;
  const mine = seq;
  schema.value = null;
  failed.value = false;
  loading.value = true;
  try {
    // 先按生成时的表单版本取；那个版本取不到（表单重新发布过）就用栏目当前的版本
    let found = await loadApprovalFormSchema(props.systemId, props.columnId, props.definitionId).catch(() => null);
    if (!found) found = await loadApprovalFormSchema(props.systemId, props.columnId).catch(() => null);
    if (mine !== seq) return;
    schema.value = found;
    failed.value = !found;
  } finally {
    if (mine === seq) loading.value = false;
  }
}

watch(
  () => [visible.value, props.systemId, props.columnId, props.recordId] as const,
  ([open]) => {
    if (open) load();
  },
  { immediate: true },
);
</script>

<template>
  <StandardDialog v-model="visible" :title="title" width="1040px" top="7vh" class="dg-dialog dg-viewer">
    <div v-loading="loading" class="dg-viewer__body">
      <ElEmpty v-if="failed" :image-size="80" description="打不开这张单据：表单不存在，或者你没有查看权限" />
      <template v-else-if="schema">
        <DocgenLinksPanel :system-id="systemId" :column-id="columnId" :record-id="recordId" :depth="depth" @changed="formKey += 1" />
        <div class="cube-form-preview-shell dg-viewer__form">
          <ApprovalFormView
            :key="formKey"
            :schema="schema"
            :form-instance-id="recordId"
            :system-id="systemId"
            :column-id="columnId"
            :form-definition-id="definitionId"
          />
        </div>
      </template>
    </div>
  </StandardDialog>
</template>
