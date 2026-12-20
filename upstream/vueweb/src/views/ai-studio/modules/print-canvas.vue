<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElEmpty,
  ElIcon,
  ElRadioButton,
  ElRadioGroup,
  ElTag,
} from 'element-plus';
import { Printer } from '@element-plus/icons-vue';
import type { AiField, AiPrintTemplateSummary } from '@/service/api/ai-generator';
import { fetchStudioPrintTemplate } from '@/service/api/ai-studio';
import { resolveAiError } from '@/service/api/ai-generator';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import PrintPreviewDialog from '@/views/form-print/editor/components/print-preview-dialog.vue';
import type { TemplateData } from '@/views/form-print/editor/types';
import { makeDefaultPaper, makeDefaultPrintOptions } from '@/views/form-print/editor/types';
import {
  type PreviewDemoTier,
  buildFormDemoInstance,
} from '@/views/form-print/service/preview-demo-instance';
import PrintSheet from './print-sheet.vue';

defineOptions({ name: 'AiStudioPrintCanvas' });

const props = defineProps<{
  template: AiPrintTemplateSummary | null;
  /** 在 print_templates 里的下标，拉全量网格要用 */
  index: number;
  sessionId: number;
  fields: AiField[];
  formName: string;
  /** 这份模板当前是不是选区 */
  selected: boolean;
}>();

const emit = defineEmits<{
  (e: 'select', on: boolean): void;
}>();

const data = ref<TemplateData | null>(null);
const loading = ref(false);
const loadError = ref('');
let loadSeq = 0;

/**
 * 摘要里没有网格，点开这一页才拉。
 *
 * 每次蓝图刷新 template 对象都会换一个，所以改完模板回来看到的一定是新版；
 * 用 seq 挡掉切表单太快时晚到的旧响应。
 */
async function load(): Promise<void> {
  loadSeq += 1;
  const seq = loadSeq;
  data.value = null;
  loadError.value = '';

  if (!props.template || props.index < 0) return;

  loading.value = true;
  try {
    const result = await fetchStudioPrintTemplate(props.sessionId, props.index);
    if (seq !== loadSeq) return;
    data.value = normalize(result.data);
  } catch (error) {
    if (seq !== loadSeq) return;
    loadError.value = resolveAiError(error, '打印模板载入失败');
  } finally {
    if (seq === loadSeq) loading.value = false;
  }
}

/** 后端造的 TemplateData 可能少几个可选块，预览组件对这些是硬依赖 */
function normalize(raw: Record<string, unknown>): TemplateData {
  const source = raw as Partial<TemplateData>;
  return {
    ...source,
    cells: Array.isArray(source.cells) ? source.cells : [],
    rowHeights: Array.isArray(source.rowHeights) ? source.rowHeights : [],
    colWidths: Array.isArray(source.colWidths) ? source.colWidths : [],
    merges: Array.isArray(source.merges) ? source.merges : [],
    printOptions: { ...makeDefaultPrintOptions(), ...(source.printOptions ?? {}) },
    paper: { ...makeDefaultPaper(), ...(source.paper ?? {}) },
  };
}

watch(() => [props.template, props.index] as const, load, { immediate: true });

const view = ref<'design' | 'preview'>('design');
const previewOpen = ref(false);
const demoTier = ref<PreviewDemoTier>('medium');

/** 预览弹窗要的是设计器的字段结构；蓝图里存的就是那份，类型对得上 */
const runtimeFields = computed(() => props.fields as unknown as PersistedFieldSchema[]);

/** 系统还没发布，没有真实单据，一律用按字段造的演示数据对版 */
const demoInstance = computed(() => buildFormDemoInstance(runtimeFields.value, demoTier.value));

/** 「打印预览」是个全屏弹窗；关掉就退回设计视图，页签才不会停在一个空白态上 */
watch(view, (next) => {
  if (next === 'preview') previewOpen.value = true;
});

watch(previewOpen, (open) => {
  if (!open) view.value = 'design';
});

const paperText = computed(() => {
  const paper = data.value?.paper ?? (props.template?.paper as TemplateData['paper'] | null);
  if (!paper) return '';
  const orient = paper.orientation === 'landscape' ? '横向' : '纵向';
  return paper.type === 'custom'
    ? `自定义 ${paper.customWidth ?? '?'}×${paper.customHeight ?? '?'}mm`
    : `${paper.type || 'A4'} ${orient}`;
});

const marginText = computed(() => {
  const m = data.value?.paper?.margins;
  return m ? `上${m.top} / 下${m.bottom} / 左${m.left} / 右${m.right} mm` : '';
});

/** 模板里绑了哪些字段，缺了哪些：改模板时用户最常问的就是「XX 怎么没打出来」 */
const boundFieldLabels = computed(() => {
  const labels = new Set<string>();
  const walk = (cells: TemplateData['cells'] | undefined) => {
    for (const row of cells ?? []) {
      for (const cell of row) {
        if (cell?.binding?.type === 'field')
          labels.add(cell.binding.fieldLabel || cell.binding.fieldCode);
      }
    }
  };
  walk(data.value?.cells);
  for (const region of data.value?.subformRegions ?? []) walk(region.cells);
  return [...labels];
});

const unboundFieldLabels = computed(() => {
  if (!data.value) return [];
  const bound = new Set(boundFieldLabels.value);
  return props.fields
    .filter((f) => !f.parentId && f.type !== 'divider' && f.type !== 'tabs' && f.type !== 'query')
    .map((f) => f.label)
    .filter((label) => !bound.has(label));
});

const subformLabels = computed(() =>
  (data.value?.subformRegions ?? []).flatMap(
    (region) => region.tables?.map((t) => t.subformLabel) ?? [],
  ),
);
</script>

<template>
  <div class="ai-print h-full min-h-0 flex overflow-hidden">
    <div class="min-w-0 flex flex-col flex-1 overflow-hidden">
      <ElEmpty
        v-if="!template"
        class="m-auto"
        description="这张表单没有打印模板"
        :image-size="70"
      />

      <template v-else>
        <div
          class="flex shrink-0 flex-wrap items-center gap-2 border-b border-[var(--el-border-color-lighter)] border-solid bg-[var(--el-bg-color)] px-3 py-2"
        >
          <ElRadioGroup v-model="view" size="small">
            <ElRadioButton value="design">设计视图</ElRadioButton>
            <ElRadioButton value="preview" :disabled="!data">打印预览</ElRadioButton>
          </ElRadioGroup>

          <span class="min-w-0 truncate text-13px font-600">{{ template.name }}</span>
          <ElTag v-if="template.is_default" size="small" effect="plain" type="success">默认</ElTag>
          <ElTag v-if="paperText" size="small" effect="plain">{{ paperText }}</ElTag>

          <ElButton
            class="ml-auto"
            size="small"
            :type="selected ? 'primary' : 'default'"
            :plain="!selected"
            @click="emit('select', !selected)"
          >
            {{ selected ? '已选中这份模板' : '选中这份模板去修改' }}
          </ElButton>
        </div>

        <ElAlert
          v-if="loadError"
          type="error"
          :closable="false"
          show-icon
          class="m-3 mb-0 shrink-0"
        >
          {{ loadError }}
        </ElAlert>

        <div
          v-loading="loading"
          class="ai-print__stage min-h-0 flex-1 overflow-auto p-3"
          :class="{ 'ai-print__stage--selected': selected }"
          @click="emit('select', true)"
        >
          <p class="m-0 mb-2 text-12px text-[var(--el-text-color-secondary)]">
            这是发布后「打印模板设置」里的网格。蓝色芯片是要填表单数据的格子，斜纹区是明细表。
            版式要改的话选中它，在左侧对话里说。
          </p>
          <PrintSheet v-if="data" :data="data" />
        </div>
      </template>
    </div>

    <aside
      class="ai-inspector w-300px shrink-0 border-l border-[var(--el-border-color-lighter)] border-solid"
    >
      <div
        class="shrink-0 border-b border-[var(--el-border-color-lighter)] border-solid px-3 py-2.5 text-13px font-600"
      >
        模板信息
      </div>

      <div v-if="template" class="min-h-0 flex-1 overflow-y-auto p-3 text-13px">
        <dl class="ai-inspector__list m-0">
          <dt>模板名</dt>
          <dd>{{ template.name }}</dd>
          <dt>所属表单</dt>
          <dd>{{ formName }}</dd>
          <dt>版式</dt>
          <dd>{{ template.pattern_code }}</dd>
          <dt>纸张</dt>
          <dd>{{ paperText || '—' }}</dd>
          <template v-if="marginText">
            <dt>页边距</dt>
            <dd>{{ marginText }}</dd>
          </template>
          <dt>网格</dt>
          <dd>{{ template.row_count }} 行 × {{ template.col_count }} 列</dd>
          <template v-if="data">
            <dt>行高模式</dt>
            <dd>{{ data.printOptions.heightMode === 'dynamic' ? '随内容撑高' : '固定行高' }}</dd>
            <dt>水印</dt>
            <dd>
              {{ data.printOptions.watermarkEnabled ? data.printOptions.watermarkText : '无' }}
            </dd>
          </template>
        </dl>

        <template v-if="subformLabels.length">
          <div class="ai-inspector__section">明细表</div>
          <div class="flex flex-wrap gap-1">
            <ElTag v-for="label in subformLabels" :key="label" size="small" effect="plain">
              {{ label }}
            </ElTag>
          </div>
        </template>

        <template v-if="data">
          <div class="ai-inspector__section">已排入的字段（{{ boundFieldLabels.length }}）</div>
          <div class="flex flex-wrap gap-1">
            <ElTag
              v-for="label in boundFieldLabels"
              :key="label"
              size="small"
              type="primary"
              effect="plain"
            >
              {{ label }}
            </ElTag>
            <span v-if="!boundFieldLabels.length" class="text-[var(--el-text-color-secondary)]">
              没有绑定字段，打印出来只有固定文字
            </span>
          </div>

          <template v-if="unboundFieldLabels.length">
            <div class="ai-inspector__section">未排入的字段（{{ unboundFieldLabels.length }}）</div>
            <div class="flex flex-wrap gap-1">
              <ElTag
                v-for="label in unboundFieldLabels"
                :key="label"
                size="small"
                type="info"
                effect="plain"
              >
                {{ label }}
              </ElTag>
            </div>
            <p class="m-0 mt-1 text-12px text-[var(--el-text-color-secondary)]">
              要打出来的话，选中模板后在左侧说「把 XX 排进去」
            </p>
          </template>
        </template>

        <ElButton class="mt-4 w-full" :disabled="!data" @click="view = 'preview'">
          <ElIcon class="mr-1"><Printer /></ElIcon>
          打开打印预览
        </ElButton>

        <p class="mb-0 mt-3 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
          预览用的是按字段造的演示数据。发布后在表单里打印时会换成真实单据。
        </p>
      </div>
    </aside>

    <PrintPreviewDialog
      v-if="data && template"
      v-model="previewOpen"
      dialog-title="打印预览"
      :template-data="data"
      :template-name="template.name"
      :template-id="null"
      :fields="runtimeFields"
      :instance-data="demoInstance"
      :using-built-in-demo="true"
      :has-real-preview-data="false"
      preview-data-source="demo"
      :empty-as-placeholder="true"
      :demo-tier="demoTier"
      @update:demo-tier="demoTier = $event"
    />
  </div>
</template>

<style scoped lang="scss">
.ai-print__stage {
  background: #f1f3f4;
  cursor: pointer;
  transition: box-shadow 0.15s;
}

.ai-print__stage--selected {
  box-shadow: inset 0 0 0 2px var(--el-color-primary);
}

.ai-inspector {
  display: flex;
  flex-direction: column;
  overflow: hidden;
  background: var(--el-bg-color);
}

.ai-inspector__list {
  display: grid;
  grid-template-columns: 76px minmax(0, 1fr);
  gap: 6px 10px;

  dt {
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
    min-width: 0;
    overflow-wrap: anywhere;
    color: var(--el-text-color-primary);
  }
}

.ai-inspector__section {
  margin: 14px 0 6px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}
</style>
