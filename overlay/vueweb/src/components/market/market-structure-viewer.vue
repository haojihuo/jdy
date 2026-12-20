<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElEmpty, ElInput, ElPopover, ElTable, ElTableColumn, ElTag, ElTree } from 'element-plus';
import { FLOW_NODE_TYPE, fieldTypeText } from './market-dict';

/**
 * 结构查看器（详情页「系统结构 / 流程 / 打印与看板 / 工具说明」四个标签共用；MF2 审核工作台只读复用）。
 *
 * 只读 inventory.json（MK InventoryBuilder，M3 §9.3：详情页不加载包正文）：
 *   左：栏目树（inventory.columns 有就按父子还原，没有就平铺表单）+ 数据工厂 / AI 小工具 / 消息 / 单据转换 / 二维码 / 看板；
 *   右：选中表单 → 字段表（标题、类型、必填、选项）+ 审批节点链 + 打印模板；选中其它对象 → 输入输出与说明。
 * section：all（树 + 详情）、flow（逐表单的审批节点链）、prints（打印模板与看板）、tools（AI 小工具）。
 * 打印缩略图要等审核沙箱渲染的资产（M3 §9.3 ④，MB 未提供前只列名称）。
 */
defineOptions({ name: 'MarketStructureViewer' });

const props = withDefaults(defineProps<{ inventory: Api.Market.Inventory | null | undefined; section?: 'all' | 'flow' | 'prints' | 'tools' }>(), {
  section: 'all',
});

interface TreeNode {
  id: string;
  label: string;
  kind: 'group' | 'form' | 'flow_form' | 'dataflow' | 'ai_tool' | 'message' | 'docgen' | 'qrcode' | 'page' | 'folder';
  children?: TreeNode[];
  count?: number;
}

const inv = computed<Api.Market.Inventory>(() => props.inventory ?? {});
const forms = computed(() => inv.value.forms ?? []);
const formByKey = computed(() => new Map(forms.value.map((f) => [f.key, f])));

const COUNT_LABEL: Record<string, string> = {
  column: '栏目',
  form: '表单',
  flow: '审批流程',
  print: '打印模板',
  page: '看板 / 页面',
  dataflow: '数据工厂',
  ai_tool: 'AI 小工具',
  message: '消息推送',
  docgen: '单据转换',
  qrcode: '二维码',
  demo: '示例数据',
  role: '角色',
};

const summary = computed(() => {
  const c = inv.value.counts ?? {};
  const fieldTotal = forms.value.reduce((s, f) => s + (f.field_count ?? f.fields?.length ?? 0), 0);
  const nodes = forms.value.reduce((s, f) => s + (f.flow?.nodes?.length ?? 0), 0);
  const out = Object.entries(c)
    .filter(([k, v]) => COUNT_LABEL[k] && v > 0)
    .map(([k, v]) => ({ label: COUNT_LABEL[k], value: v }));
  if (fieldTotal) out.splice(Math.min(2, out.length), 0, { label: '字段', value: fieldTotal });
  if (nodes) out.push({ label: '审批节点', value: nodes });
  return out;
});

function formNode(f: Api.Market.InvForm): TreeNode {
  return { id: f.key, label: f.name, kind: f.flow ? 'flow_form' : 'form', count: f.field_count };
}

const tree = computed<TreeNode[]>(() => {
  const out: TreeNode[] = [];
  const cols = inv.value.columns ?? [];
  if (cols.length) {
    // 有栏目清单：按 parent 还原树，表单挂到自己的栏目（表单的 column = 它所在的栏目节点）
    const byKey = new Map<string, TreeNode>();
    cols.forEach((c) => {
      const f = forms.value.find((x) => x.column === c.key);
      byKey.set(c.key, f ? { ...formNode(f), id: f.key } : { id: c.key, label: c.name, kind: 'group', children: [] });
    });
    cols.forEach((c) => {
      const node = byKey.get(c.key)!;
      const parent = c.parent ? byKey.get(c.parent) : null;
      if (parent) (parent.children ??= []).push(node);
      else out.push(node);
    });
    // 清单里漏掉的表单
    forms.value.filter((f) => !cols.some((c) => c.key === f.column)).forEach((f) => out.push(formNode(f)));
  } else if (forms.value.length) {
    out.push({ id: '__forms', label: '表单与流程', kind: 'folder', children: forms.value.map(formNode) });
  }
  const extra: [keyof Api.Market.Inventory, string, TreeNode['kind']][] = [
    ['pages', '看板与页面', 'page'],
    ['dataflows', '数据工厂', 'dataflow'],
    ['ai_tools', 'AI 小工具', 'ai_tool'],
    ['messages', '消息推送', 'message'],
    ['docgen', '单据转换', 'docgen'],
    ['qrcodes', '二维码', 'qrcode'],
  ];
  extra.forEach(([key, label, kind]) => {
    const list = (inv.value[key] as { key: string; name: string }[] | undefined) ?? [];
    if (list.length) out.push({ id: `__${String(key)}`, label, kind: 'folder', children: list.map((o) => ({ id: o.key, label: o.name, kind })) });
  });
  return out;
});

const selectedKey = ref<string>('');
const keyword = ref('');

watch(
  forms,
  (list) => {
    if (!selectedKey.value || !formByKey.value.has(selectedKey.value)) selectedKey.value = list[0]?.key ?? '';
  },
  { immediate: true },
);

function onNodeClick(n: TreeNode) {
  if (n.kind !== 'folder' && n.kind !== 'group') selectedKey.value = n.id;
}

const selectedForm = computed(() => formByKey.value.get(selectedKey.value) ?? null);

const selectedOther = computed(() => {
  const k = selectedKey.value;
  if (!k || selectedForm.value) return null;
  const lists: [string, { key: string; name: string; [x: string]: unknown }[] | undefined][] = [
    ['看板 / 页面', inv.value.pages],
    ['数据工厂', inv.value.dataflows],
    ['AI 小工具', inv.value.ai_tools],
    ['消息推送', inv.value.messages],
    ['单据转换', inv.value.docgen],
    ['二维码', inv.value.qrcodes],
  ];
  for (const [label, list] of lists) {
    const hit = (list ?? []).find((o) => o.key === k);
    if (hit) return { label, obj: hit };
  }
  return null;
});

const fields = computed(() => {
  const list = selectedForm.value?.fields ?? [];
  const kw = keyword.value.trim();
  return kw ? list.filter((f) => f.label.includes(kw)) : list;
});

const formByName = computed(() => new Map(forms.value.map((f) => [f.key, f.name])));

/** 数据工厂输入里的 col:xxx 引用 → 表单名 */
function refName(r: string): string {
  const form = forms.value.find((f) => f.column === r || f.key === r);
  return form?.name ?? formByName.value.get(r) ?? r.replace(/^(col|ds|df):/, '');
}

function nodeTypeText(t: string): string {
  return FLOW_NODE_TYPE[t] ?? t;
}

function textOf(v: unknown): string {
  if (v === null || v === undefined || v === '') return '—';
  if (Array.isArray(v)) {
    return (
      v
        .map((x) => (typeof x === 'object' && x ? String((x as Record<string, unknown>).label ?? (x as Record<string, unknown>).key ?? JSON.stringify(x)) : String(x)))
        .join('、') || '—'
    );
  }
  if (typeof v === 'object') return JSON.stringify(v);
  return String(v);
}

const flowForms = computed(() => forms.value.filter((f) => f.flow && f.flow.nodes.length));
const printRows = computed(() => forms.value.flatMap((f) => f.prints.map((p) => ({ form: f.name, name: p.name, key: p.key }))));
</script>

<template>
  <div class="msv">
    <ElEmpty v-if="!inventory" description="这个商品还没有可展示的结构清单" :image-size="80" />

    <!-- ========== 全部：树 + 详情 ========== -->
    <template v-else-if="section === 'all'">
      <div v-if="summary.length" class="msv__summary">
        <div v-for="s in summary" :key="s.label" class="msv__stat">
          <b>{{ s.value }}</b>
          <span>{{ s.label }}</span>
        </div>
      </div>
      <div class="msv__body">
        <aside class="msv__tree">
          <ElTree
            :data="tree"
            node-key="id"
            :current-node-key="selectedKey"
            :props="{ label: 'label', children: 'children' }"
            default-expand-all
            highlight-current
            :expand-on-click-node="false"
            @node-click="onNodeClick"
          >
            <template #default="{ data }">
              <span class="msv__node" :class="`is-${data.kind}`">
                <i class="msv__dot" />
                <span class="msv__node-label">{{ data.label }}</span>
                <small v-if="data.count">{{ data.count }} 字段</small>
                <ElTag v-if="data.kind === 'flow_form'" size="small" effect="plain" type="warning" disable-transitions>审批</ElTag>
              </span>
            </template>
          </ElTree>
        </aside>

        <section class="msv__detail">
          <template v-if="selectedForm">
            <header class="msv__detail-head">
              <h4>{{ selectedForm.name }}</h4>
              <span class="mk-muted">{{ selectedForm.field_count }} 个字段</span>
              <span class="msv__spacer" />
              <ElInput v-model="keyword" size="small" clearable placeholder="找字段" style="width: 160px" />
            </header>
            <ElTable :data="fields" size="small" max-height="360" border>
              <ElTableColumn label="字段" min-width="160">
                <template #default="{ row }">
                  <span :class="{ 'msv__hidden': !row.visible }">{{ row.label || row.code }}</span>
                  <ElTag v-if="!row.visible" size="small" type="info" effect="plain" class="ml-4px">隐藏</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="类型" width="120">
                <template #default="{ row }">{{ fieldTypeText(row.type) }}</template>
              </ElTableColumn>
              <ElTableColumn label="必填" width="64" align="center">
                <template #default="{ row }">
                  <span v-if="row.required" class="msv__req">必填</span>
                  <span v-else class="mk-muted">—</span>
                </template>
              </ElTableColumn>
              <ElTableColumn label="选项" width="110">
                <template #default="{ row }">
                  <ElPopover v-if="row.options" trigger="hover" :width="240" placement="left">
                    <template #reference>
                      <span class="msv__opts">{{ row.options }} 个选项</span>
                    </template>
                    <div class="msv__opt-list">
                      <ElTag v-for="o in row.option_labels" :key="o" size="small" effect="plain" disable-transitions>{{ o }}</ElTag>
                    </div>
                  </ElPopover>
                  <span v-else class="mk-muted">—</span>
                </template>
              </ElTableColumn>
            </ElTable>

            <div v-if="selectedForm.flow?.nodes.length" class="msv__block">
              <h5>审批流程</h5>
              <div class="msv__flow">
                <template v-for="(n, i) in selectedForm.flow.nodes" :key="n.id || i">
                  <span class="msv__flow-node" :class="`is-${n.type}`">
                    <small>{{ nodeTypeText(n.type) }}</small>
                    <b>{{ n.name || nodeTypeText(n.type) }}</b>
                  </span>
                  <span v-if="i < selectedForm.flow.nodes.length - 1" class="msv__arrow">→</span>
                </template>
              </div>
            </div>
            <div v-if="selectedForm.prints.length" class="msv__block">
              <h5>打印模板</h5>
              <div class="msv__chips">
                <ElTag v-for="p in selectedForm.prints" :key="p.key" effect="plain" disable-transitions>{{ p.name }}</ElTag>
              </div>
            </div>
          </template>

          <template v-else-if="selectedOther">
            <header class="msv__detail-head">
              <h4>{{ selectedOther.obj.name }}</h4>
              <ElTag size="small" effect="plain" disable-transitions>{{ selectedOther.label }}</ElTag>
            </header>
            <dl class="msv__kv">
              <template v-if="'inputs' in selectedOther.obj">
                <dt>读取</dt>
                <dd>{{ (selectedOther.obj.inputs as string[]).map(refName).join('、') || '—' }}</dd>
                <dt>输出字段</dt>
                <dd>{{ textOf(selectedOther.obj.outputs) }}</dd>
                <dt>定时</dt>
                <dd>{{ textOf(selectedOther.obj.schedule) }}</dd>
              </template>
              <template v-else-if="'description' in selectedOther.obj">
                <dt>做什么</dt>
                <dd>{{ textOf(selectedOther.obj.description) }}</dd>
                <dt>读取字段</dt>
                <dd>{{ textOf(selectedOther.obj.reads) }}</dd>
                <dt>写回字段</dt>
                <dd>{{ textOf(selectedOther.obj.writes) }}</dd>
              </template>
              <template v-else>
                <template v-for="(v, k) in selectedOther.obj" :key="k">
                  <template v-if="k !== 'key' && k !== 'name'">
                    <dt>{{ k }}</dt>
                    <dd>{{ textOf(v) }}</dd>
                  </template>
                </template>
              </template>
            </dl>
          </template>
          <ElEmpty v-else description="在左边选一个表单或对象查看" :image-size="64" />
        </section>
      </div>
      <p v-if="inv.departments?.length" class="msv__note">
        安装时需要绑定 {{ inv.departments.length }} 个部门：{{ inv.departments.map((d) => d.name).join('、') }}
      </p>
    </template>

    <!-- ========== 流程 ========== -->
    <template v-else-if="section === 'flow'">
      <ElEmpty v-if="!flowForms.length" description="这个商品不含审批流程" :image-size="64" />
      <div v-for="f in flowForms" :key="f.key" class="msv__block">
        <h5>{{ f.name }}</h5>
        <div class="msv__flow">
          <template v-for="(n, i) in f.flow!.nodes" :key="n.id || i">
            <span class="msv__flow-node" :class="`is-${n.type}`">
              <small>{{ nodeTypeText(n.type) }}</small>
              <b>{{ n.name || nodeTypeText(n.type) }}</b>
            </span>
            <span v-if="i < f.flow!.nodes.length - 1" class="msv__arrow">→</span>
          </template>
        </div>
      </div>
    </template>

    <!-- ========== 打印与看板 ========== -->
    <template v-else-if="section === 'prints'">
      <ElEmpty v-if="!printRows.length && !(inv.pages ?? []).length" description="这个商品不含打印模板和看板" :image-size="64" />
      <div v-if="printRows.length" class="msv__block">
        <h5>打印模板（{{ printRows.length }}）</h5>
        <div class="msv__cards">
          <div v-for="p in printRows" :key="p.key" class="msv__paper">
            <div class="msv__paper-sheet"><i /><i /><i /><i /></div>
            <b>{{ p.name }}</b>
            <small>{{ p.form }}</small>
          </div>
        </div>
      </div>
      <div v-if="(inv.pages ?? []).length" class="msv__block">
        <h5>看板与页面（{{ inv.pages!.length }}）</h5>
        <div class="msv__cards">
          <div v-for="p in inv.pages" :key="p.key" class="msv__paper is-board">
            <div class="msv__paper-sheet"><i /><i /><i /><i /></div>
            <b>{{ p.name }}</b>
            <small>{{ p.widgets }} 个组件</small>
          </div>
        </div>
      </div>
    </template>

    <!-- ========== AI 小工具 ========== -->
    <template v-else>
      <ElEmpty v-if="!(inv.ai_tools ?? []).length" description="这个商品不含 AI 小工具" :image-size="64" />
      <div v-for="t in inv.ai_tools ?? []" :key="t.key" class="msv__tool">
        <h5>{{ t.name }}</h5>
        <p>{{ textOf(t.description) }}</p>
        <dl class="msv__kv">
          <dt>读取字段</dt>
          <dd>{{ textOf(t.reads) }}</dd>
          <dt>写回字段</dt>
          <dd>{{ textOf(t.writes) }}</dd>
          <template v-if="t.est_points !== undefined">
            <dt>预计消耗</dt>
            <dd>每次约 {{ t.est_points }} 点（审核试运行统计）</dd>
          </template>
        </dl>
      </div>
    </template>
  </div>
</template>

<style scoped lang="scss">
.msv {
  &__summary {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(96px, 1fr));
    gap: 10px;
    margin-bottom: 14px;
  }

  &__stat {
    display: flex;
    flex-direction: column;
    gap: 2px;
    padding: 10px 12px;
    border-radius: 10px;
    background: linear-gradient(135deg, var(--el-color-primary-light-9), #f5f3ff);

    b {
      font-size: 20px;
      color: var(--el-color-primary);
    }

    span {
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }
  }

  &__body {
    display: grid;
    grid-template-columns: 260px 1fr;
    gap: 14px;
    min-height: 320px;

    @media (max-width: 900px) {
      grid-template-columns: 1fr;
    }
  }

  &__tree {
    max-height: 520px;
    overflow: auto;
    padding: 8px;
    border-radius: 10px;
    border: 1px solid var(--el-border-color-lighter);
  }

  &__node {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;

    small {
      color: var(--el-text-color-placeholder);
    }
  }

  &__node-label {
    max-width: 140px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__dot {
    width: 6px;
    height: 6px;
    border-radius: 2px;
    background: var(--el-color-primary);
  }

  .is-folder &__dot,
  .is-group &__dot {
    background: var(--el-text-color-placeholder);
  }

  .is-flow_form &__dot {
    background: var(--el-color-warning);
  }

  .is-ai_tool &__dot {
    background: #8b5cf6;
  }

  .is-dataflow &__dot {
    background: var(--el-color-success);
  }

  &__detail {
    min-width: 0;
  }

  &__detail-head {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 10px;

    h4 {
      margin: 0;
      font-size: 15px;
    }
  }

  &__spacer {
    flex: 1;
  }

  &__hidden {
    color: var(--el-text-color-placeholder);
  }

  &__req {
    font-size: 12px;
    color: var(--el-color-danger);
  }

  &__opts {
    font-size: 12px;
    color: var(--el-color-primary);
    cursor: default;
  }

  &__opt-list {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
  }

  &__block {
    margin-top: 16px;

    h5 {
      margin: 0 0 8px;
      font-size: 13px;
      color: var(--el-text-color-regular);
    }
  }

  &__flow {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }

  &__flow-node {
    display: inline-flex;
    flex-direction: column;
    min-width: 76px;
    padding: 6px 10px;
    border-radius: 8px;
    border: 1px solid var(--el-color-primary-light-7);
    background: var(--el-color-primary-light-9);

    small {
      font-size: 11px;
      color: var(--el-text-color-secondary);
    }

    b {
      font-size: 13px;
      font-weight: 600;
      color: var(--el-text-color-primary);
    }

    &.is-start {
      border-color: var(--el-color-success-light-5);
      background: var(--el-color-success-light-9);
    }

    &.is-cc {
      border-color: var(--el-border-color);
      background: var(--el-fill-color-light);
    }

    &.is-condition,
    &.is-branch {
      border-style: dashed;
    }
  }

  &__arrow {
    color: var(--el-text-color-placeholder);
  }

  &__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }

  &__kv {
    display: grid;
    grid-template-columns: 80px 1fr;
    gap: 8px 12px;
    margin: 0;
    font-size: 13px;

    dt {
      color: var(--el-text-color-secondary);
    }

    dd {
      margin: 0;
      word-break: break-all;
    }
  }

  &__cards {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
    gap: 12px;
  }

  &__paper {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 10px;
    border-radius: 10px;
    border: 1px solid var(--el-border-color-lighter);

    b {
      font-size: 13px;
    }

    small {
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }
  }

  &__paper-sheet {
    display: flex;
    flex-direction: column;
    gap: 6px;
    height: 86px;
    padding: 10px;
    border-radius: 6px;
    background: var(--el-fill-color-lighter);

    i {
      height: 6px;
      border-radius: 3px;
      background: var(--el-border-color);

      &:nth-child(2) {
        width: 70%;
      }

      &:nth-child(3) {
        width: 85%;
      }

      &:nth-child(4) {
        width: 50%;
      }
    }
  }

  &__paper.is-board &__paper-sheet {
    display: grid;
    grid-template-columns: 1fr 1fr;
    background: linear-gradient(135deg, var(--el-color-primary-light-9), #f5f3ff);

    i {
      width: auto !important;
      height: 26px;
      background: #fff;
    }
  }

  &__tool {
    padding: 12px 14px;
    margin-bottom: 10px;
    border-radius: 10px;
    border: 1px solid var(--el-border-color-lighter);

    h5 {
      margin: 0 0 6px;
      font-size: 14px;
    }

    p {
      margin: 0 0 8px;
      font-size: 13px;
      color: var(--el-text-color-regular);
    }
  }

  &__note {
    margin: 12px 0 0;
    font-size: 12px;
    color: var(--el-color-warning-dark-2);
  }

  .mk-muted {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
}
</style>
