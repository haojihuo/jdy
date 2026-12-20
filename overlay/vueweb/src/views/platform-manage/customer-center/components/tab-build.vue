<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElInput, ElTable, ElTableColumn, ElTag, ElTree } from 'element-plus';
import { Search } from '@element-plus/icons-vue';
import { fetchTab } from '@/service/api/customer-center';
import { DASH, buildColumnTree, definitionsForNodeType, formatNum, formatTime } from '../customer-center-utils';
import DefinitionViewer from './definition-viewer.vue';
import SectionBlock from './section-block.vue';
import TabState from './tab-state.vue';
import { useTabEnvelope } from './use-tab-data';

/**
 * 搭建内容（C0 §4.5 build：company / forms / workflow / print / datafactory / page / ai / survey / docgen 区块）。
 * 系统 → 栏目树来自 company inventory（parent_id 平铺，前端组树），每个栏目合并 forms / workflow 的计数；
 * 另列打印模板、数据工厂、自定义页面、AI 小工具、问卷、单据规则。可下钻「只读查看定义」，不看记录正文。写死系统本波不展示（C0 §2）。
 */
defineOptions({ name: 'CustomerCenterTabBuild' });

const props = defineProps<{ companyId: number }>();
const t = useTabEnvelope(() => fetchTab(props.companyId, 'build'));
const env = computed(() => t.data.value);

const company = computed(() => t.section<Api.CustomerCenter.CompanyInventory>('company'));
const forms = computed(() => t.section<Api.CustomerCenter.FormsInventory>('forms'));
const workflow = computed(() => t.section<Api.CustomerCenter.WorkflowInventory>('workflow'));
const print = computed(() => t.section<Api.CustomerCenter.PrintInventory>('print'));
const df = computed(() => t.section<Api.CustomerCenter.DfInventory>('datafactory'));
const page = computed(() => t.section<Api.CustomerCenter.PageInventory>('page'));
const ai = computed(() => t.section<Partial<Api.CustomerCenter.AiInventory>>('ai'));
const survey = computed(() => t.section<Api.CustomerCenter.SurveyInventory>('survey'));
const docgen = computed(() => t.section<Api.CustomerCenter.DocgenInventory>('docgen'));

const KIND: Record<string, { text: string; type: 'primary' | 'success' | 'warning' | 'info' | 'danger' }> = {
  system: { text: '系统', type: 'primary' },
  group: { text: '分组', type: 'info' },
  form: { text: '表单', type: 'success' },
  flow_form: { text: '流程表单', type: 'warning' },
  dashboard: { text: '仪表盘', type: 'primary' },
  aggregate: { text: '聚合页', type: 'primary' },
  custom_page: { text: '自定义页面', type: 'danger' },
};

interface TreeRow {
  key: string;
  id: number;
  name: string;
  kind: string;
  records: number | null;
  records_30d: number | null;
  versions: number | null;
  instances: number | null;
  updated_at: string | null;
  defs: Api.CustomerCenter.DefinitionKind[];
  children: TreeRow[];
}

const tree = computed<TreeRow[]>(() =>
  (company.value?.systems ?? []).map((s) => {
    const conv = (n: ReturnType<typeof buildColumnTree>[number]): TreeRow => {
      const f = forms.value?.columns?.[String(n.id)];
      const w = workflow.value?.columns?.[String(n.id)];
      return {
        key: `c${n.id}`,
        id: n.id,
        name: n.name,
        kind: n.node_type,
        records: f?.records ?? null,
        records_30d: f?.records_30d ?? null,
        versions: f?.versions ?? null,
        instances: w?.instances ?? null,
        updated_at: f?.updated_at ?? w?.flow_updated_at ?? n.updated_at,
        defs: definitionsForNodeType(n.node_type),
        children: n.children.map(conv),
      };
    };
    return {
      key: `s${s.id}`,
      id: s.id,
      name: s.name,
      kind: 'system',
      records: null,
      records_30d: null,
      versions: null,
      instances: null,
      updated_at: s.updated_at ?? null,
      defs: [],
      children: buildColumnTree(s.columns ?? []).map(conv),
    };
  }),
);

const totals = computed(() => {
  const by = company.value?.summary?.columns_by_type ?? {};
  return [
    { label: '系统', value: company.value?.summary?.systems ?? company.value?.systems.length },
    { label: '表单', value: by.form },
    { label: '流程表单', value: by.flow_form },
    { label: '仪表盘', value: by.dashboard },
    { label: '聚合页', value: by.aggregate },
    { label: '记录（30天新增）', value: forms.value?.summary ? `${formatNum(forms.value.summary.records_total)}（${formatNum(forms.value.summary.records_30d)}）` : null },
    { label: '审批实例 / 待办', value: workflow.value?.summary ? `${formatNum(workflow.value.summary.instances_total)} / ${formatNum(workflow.value.summary.todo_open)}` : null },
    { label: '打印模板', value: print.value?.summary?.templates ?? print.value?.templates.length },
    { label: '数据工厂', value: df.value?.flows.length },
    { label: '自定义页面', value: page.value?.summary?.pages ?? page.value?.pages.length },
    { label: '问卷', value: survey.value?.summary?.surveys ?? survey.value?.surveys.length },
    { label: '单据规则', value: docgen.value?.summary?.rules ?? docgen.value?.rules.length },
    { label: '二维码', value: company.value?.counts?.qr_codes },
    { label: '消息任务', value: company.value?.counts?.msg_tasks },
  ];
});

const keyword = ref('');
const treeRef = ref<InstanceType<typeof ElTree>>();

function filterNode(value: string, data: Record<string, unknown>) {
  return !value || String(data.name ?? '').includes(value);
}

// ---------------- 只读定义查看器 ----------------
const viewer = ref(false);
const target = ref<Api.CustomerCenter.DefinitionRef | null>(null);

function view(kind: Api.CustomerCenter.DefinitionKind, id: string | number, name?: string, systemId?: number | null) {
  target.value = { kind, id, name, systemId };
  viewer.value = true;
}

const DEF_LABEL: Record<Api.CustomerCenter.DefinitionKind, string> = {
  form: '表单设计',
  flow: '流程图',
  print: '打印预览',
  page: '页面结构',
  dashboard: '仪表盘定义',
  aggregate: '聚合页定义',
  df: '画布',
};

function reload() {
  void t.load();
}

onMounted(reload);
defineExpose({ reload });
</script>

<template>
  <TabState :loading="t.loading.value" :loaded="t.loaded.value" :reason="t.reason.value" :failed="t.failed.value" @retry="reload">
    <div class="cc-cards cc-build-totals">
      <div v-for="c in totals" :key="c.label" class="cc-card">
        <div class="cc-stat-label">{{ c.label }}</div>
        <div class="cc-stat-value text-16px">{{ typeof c.value === 'string' ? c.value : formatNum(c.value) }}</div>
      </div>
    </div>

    <SectionBlock title="系统 → 栏目" :env="env" section-key="company">
      <div class="flex items-center gap-10px mb-8px">
        <ElInput v-model="keyword" :prefix-icon="Search" clearable placeholder="按名称过滤" class="w-240px" @input="(v: string) => treeRef?.filter(v)" />
        <span v-if="company?.truncated" class="cc-muted">栏目过多，只显示了前一部分</span>
        <span v-if="!forms" class="cc-muted">表单计数暂不可用</span>
        <span v-if="!workflow" class="cc-muted">流程计数暂不可用</span>
      </div>
      <ElTree
        ref="treeRef"
        :data="tree"
        node-key="key"
        :props="{ label: 'name', children: 'children' }"
        default-expand-all
        :expand-on-click-node="false"
        :filter-node-method="filterNode"
        class="cc-build-tree"
        empty-text="还没有搭建任何系统"
      >
        <template #default="{ data }">
          <div class="cc-build-node">
            <ElTag size="small" :type="KIND[data.kind]?.type ?? 'info'" effect="plain">{{ KIND[data.kind]?.text ?? data.kind }}</ElTag>
            <span class="cc-build-name">{{ data.name }}</span>
            <span v-if="data.records !== null" class="cc-muted">记录 {{ formatNum(data.records) }}（30天 +{{ formatNum(data.records_30d) }}）</span>
            <span v-if="data.instances !== null" class="cc-muted">审批 {{ formatNum(data.instances) }}</span>
            <span v-if="data.versions" class="cc-muted">版本 {{ data.versions }}</span>
            <span v-if="data.updated_at" class="cc-muted">修改 {{ formatTime(data.updated_at) }}</span>
            <span class="flex-1" />
            <ElButton
              v-for="d in data.defs"
              :key="d"
              link
              type="primary"
              size="small"
              class="cc-view-def"
              :data-def-kind="d"
              @click.stop="view(d, data.id, data.name)"
            >
              查看{{ DEF_LABEL[d as Api.CustomerCenter.DefinitionKind] }}
            </ElButton>
          </div>
        </template>
      </ElTree>
    </SectionBlock>

    <div class="cc-grid-2">
      <SectionBlock title="打印模板" :env="env" section-key="print">
        <ElTable :data="print?.templates ?? []" border size="small" empty-text="暂无">
          <ElTableColumn label="模板" prop="name" min-width="130" />
          <ElTableColumn label="栏目 ID" width="90"><template #default="{ row }">{{ row.column_id ?? DASH }}</template></ElTableColumn>
          <ElTableColumn label="修改" width="160"><template #default="{ row }">{{ formatTime(row.updated_at) }}</template></ElTableColumn>
          <ElTableColumn label="" width="90">
            <template #default="{ row }">
              <ElButton link type="primary" size="small" class="cc-view-def" data-def-kind="print" @click="view('print', row.id, row.name, row.system_id)">打印预览</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </SectionBlock>
      <SectionBlock title="数据工厂流程" :env="env" section-key="datafactory">
        <ElTable :data="df?.flows ?? []" border size="small" empty-text="暂无">
          <ElTableColumn label="流程" prop="name" min-width="120" />
          <ElTableColumn label="状态" width="120">
            <template #default="{ row }">
              <ElTag size="small" :type="row.published ? 'success' : 'info'">{{ row.published ? '已发布' : '草稿' }}</ElTag>
              <ElTag v-if="row.scheduled" size="small" class="ml-4px">定时</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="30天运行/失败" width="110" align="right">
            <template #default="{ row }">{{ formatNum(row.runs_30d) }} / {{ formatNum(row.runs_failed_30d) }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="70">
            <template #default="{ row }">
              <ElButton link type="primary" size="small" class="cc-view-def" data-def-kind="df" @click="view('df', row.id, row.name)">画布</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </SectionBlock>
      <SectionBlock title="自定义页面" :env="env" section-key="page">
        <ElTable :data="page?.pages ?? []" border size="small" empty-text="暂无">
          <ElTableColumn label="页面" prop="title" min-width="120" />
          <ElTableColumn label="状态" prop="status" width="90" />
          <ElTableColumn label="版本数" width="70" align="right"><template #default="{ row }">{{ formatNum(row.versions) }}</template></ElTableColumn>
          <ElTableColumn label="" width="90">
            <template #default="{ row }">
              <ElButton link type="primary" size="small" class="cc-view-def" data-def-kind="page" @click="view('page', row.id, row.title)">页面结构</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </SectionBlock>
      <SectionBlock title="AI 小工具" :env="env" section-key="ai">
        <ElTable :data="ai?.tools ?? []" border size="small" empty-text="暂无">
          <ElTableColumn label="名称" prop="name" min-width="120" />
          <ElTableColumn label="状态" width="90"><template #default="{ row }">{{ row.status || DASH }}</template></ElTableColumn>
          <ElTableColumn label="30天运行" width="90" align="right"><template #default="{ row }">{{ formatNum(row.runs_30d) }}</template></ElTableColumn>
        </ElTable>
      </SectionBlock>
      <SectionBlock title="问卷（不含答卷）" :env="env" section-key="survey">
        <ElTable :data="survey?.surveys ?? []" border size="small" empty-text="暂无">
          <ElTableColumn label="问卷" prop="title" min-width="120" />
          <ElTableColumn label="状态" prop="status" width="90" />
          <ElTableColumn label="答卷数" width="90" align="right"><template #default="{ row }">{{ formatNum(row.responses) }}</template></ElTableColumn>
        </ElTable>
      </SectionBlock>
      <SectionBlock title="单据转换规则" :env="env" section-key="docgen">
        <ElTable :data="docgen?.rules ?? []" border size="small" empty-text="暂无">
          <ElTableColumn label="规则" prop="name" min-width="140" />
          <ElTableColumn label="状态" width="80"><template #default="{ row }">{{ row.enabled ? '启用' : '停用' }}</template></ElTableColumn>
          <ElTableColumn label="修改" width="160"><template #default="{ row }">{{ formatTime(row.updated_at) }}</template></ElTableColumn>
        </ElTable>
      </SectionBlock>
    </div>

    <DefinitionViewer v-model="viewer" :company-id="companyId" :target="target" />
  </TabState>
</template>

<style scoped lang="scss">
.cc-build-totals {
  grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
  margin-bottom: 4px;
}

.cc-build-tree {
  padding: 6px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;

  :deep(.el-tree-node__content) {
    height: 32px;
  }
}

.cc-build-node {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 10px;
  padding-right: 8px;
  font-size: 13px;
}

.cc-build-name {
  font-weight: 500;
}
</style>
