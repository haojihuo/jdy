<script setup lang="ts">
import { computed, onErrorCaptured, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDrawer, ElEmpty, ElTable, ElTableColumn, ElTag, ElTree } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { type CustomerDefinition, fetchDefinition } from '@/service/api/customer-center';
import { hasPrintLayout, isDesignerFlow, jsonToTree, normalizeFormSchema } from '../definition-normalize';
import { formatTime } from '../customer-center-utils';
import ReadonlyFormView from './readonly-form-view.vue';
import ReadonlyFlowView from './readonly-flow-view.vue';
import ReadonlyPrintView from './readonly-print-view.vue';

/**
 * 只读定义查看器（抽屉）。表单 → FormRuntime 只读；流程 → FlowChain 只读；打印 → 打印预览（空数据）；
 * 页面结构 / 仪表盘 / 聚合页 / 数据工厂画布 → 结构化只读树（敏感键值打码）。
 * 本组件及子组件**没有任何保存 / 发布 / 编辑入口**；渲染出错时降级成结构树，不影响详情页其他部分。
 */
defineOptions({ name: 'CustomerCenterDefinitionViewer' });

const props = defineProps<{ companyId: number; target: Api.CustomerCenter.DefinitionRef | null }>();
const visible = defineModel<boolean>({ required: true });

const KIND_LABEL: Record<Api.CustomerCenter.DefinitionKind, string> = {
  form: '表单设计',
  flow: '流程图',
  print: '打印模板',
  page: '页面结构',
  dashboard: '仪表盘定义',
  aggregate: '聚合页定义',
  df: '数据工厂画布',
};

const loading = ref(false);
const def = ref<CustomerDefinition | null>(null);
const reason = ref<string | null>(null);
const renderError = ref(false);
let seq = 0;

const title = computed(() => {
  const k = props.target?.kind;
  return `${k ? KIND_LABEL[k] : '定义'}：${def.value?.name ?? props.target?.name ?? ''}`;
});

const payload = computed(() => def.value?.definition ?? null);
const tree = computed(() => (def.value ? jsonToTree(payload.value) : []));

/** 选哪种只读渲染；设计器组件吃不下的形状一律退回结构树（不报错） */
const mode = computed<'form' | 'flow' | 'print' | 'page' | 'tree'>(() => {
  const k = props.target?.kind;
  if (!def.value) return 'tree';
  if (k === 'form') return normalizeFormSchema(payload.value).fieldSchema.length ? 'form' : 'tree';
  if (k === 'flow') return isDesignerFlow(payload.value) ? 'flow' : 'tree';
  if (k === 'print') return hasPrintLayout(payload.value) ? 'print' : 'tree';
  if (k === 'page') return 'page';
  return 'tree';
});

const pageDef = computed(() => {
  const p = (payload.value ?? {}) as { version?: unknown; components_summary?: { type: string; count: number }[]; source_digest?: string };
  return { version: p.version ?? null, components: Array.isArray(p.components_summary) ? p.components_summary : [], digest: typeof p.source_digest === 'string' ? p.source_digest : '' };
});

async function load() {
  if (!props.target) return;
  seq += 1;
  const my = seq;
  loading.value = true;
  renderError.value = false;
  def.value = null;
  reason.value = null;
  const res = await fetchDefinition(props.companyId, props.target.kind, props.target.id, props.target.systemId);
  if (my !== seq) return;
  loading.value = false;
  if (!res.available || !res.data) {
    reason.value = res.reason && /[一-鿿]/.test(res.reason) ? res.reason : '定义暂不可用';
    return;
  }
  def.value = res.data;
}

watch(
  () => [visible.value, props.target?.kind, props.target?.id, props.target?.systemId] as const,
  ([open]) => {
    if (open) void load();
  },
  { immediate: true },
);

onErrorCaptured((err) => {
  // 上游组件对异常定义可能抛错：降级显示结构树，不冒泡到整页
  console.error('[customer-center] definition render failed', err);
  renderError.value = true;
  return false;
});
</script>

<template>
  <ElDrawer v-model="visible" :title="title" size="82%" destroy-on-close class="cc-definition-drawer cc-page" append-to-body>
    <div v-loading="loading" class="cc-def-body">
      <ElEmpty v-if="reason" :image-size="80">
        <template #description>
          <div class="font-600">暂不可用</div>
          <div class="cc-muted mt-4px">{{ reason }}</div>
        </template>
        <ElButton :icon="Refresh" @click="load">重试</ElButton>
      </ElEmpty>
      <template v-else-if="def">
        <div class="cc-def-meta">
          <ElTag type="info">只读</ElTag>
          <span class="cc-muted">{{ def.service }} / {{ def.kind }} / {{ def.id }}</span>
          <span v-if="def.updated_at" class="cc-muted">最近修改 {{ formatTime(def.updated_at) }}</span>
        </div>
        <ElAlert
          type="info"
          show-icon
          :closable="false"
          class="mb-12px"
          title="只读查看：只看定义（字段、流程、版式、结构），不含任何业务记录数据；这里没有保存、发布或编辑入口。本次查看已记入平台审计。"
        />
        <template v-if="!renderError">
          <ReadonlyFormView v-if="mode === 'form'" :payload="payload" />
          <ReadonlyFlowView v-else-if="mode === 'flow'" :payload="payload" :name="def.name" />
          <ReadonlyPrintView v-else-if="mode === 'print'" :payload="payload" :name="def.name" />
          <div v-else-if="mode === 'page'" data-readonly-viewer="page">
            <div class="cc-section-title">组件构成（版本 {{ pageDef.version ?? '—' }}）</div>
            <ElTable :data="pageDef.components" border size="small" empty-text="暂无" class="max-w-480px">
              <ElTableColumn label="组件类型" prop="type" />
              <ElTableColumn label="数量" prop="count" width="100" align="right" />
            </ElTable>
            <div class="cc-section-title">源码摘要（前 2000 字符，只读）</div>
            <pre class="cc-source-digest">{{ pageDef.digest || '—' }}</pre>
          </div>
          <ElTree v-else :data="tree" node-key="id" default-expand-all :expand-on-click-node="false" class="cc-json-tree" data-readonly-viewer="tree" />
        </template>
        <template v-else>
          <ElAlert type="warning" show-icon :closable="false" class="mb-12px" title="该定义无法用设计器组件渲染，改为显示结构。" />
          <ElTree :data="tree" node-key="id" :expand-on-click-node="false" class="cc-json-tree" data-readonly-viewer="tree" />
        </template>
      </template>
    </div>
  </ElDrawer>
</template>

<style scoped lang="scss">
.cc-def-body {
  min-height: 300px;
}

.cc-def-meta {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 10px;
  font-size: 13px;
}

.cc-source-digest {
  max-height: 360px;
  overflow: auto;
  padding: 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
  font-size: 12px;
  white-space: pre-wrap;
  user-select: text;
}

.cc-json-tree {
  padding: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 12px;
}
</style>
