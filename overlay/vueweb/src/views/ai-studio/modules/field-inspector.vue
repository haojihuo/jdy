<script setup lang="ts">
import { computed } from 'vue';
import { ElEmpty, ElSwitch, ElTag } from 'element-plus';
import type { AiField } from '@/service/api/ai-generator';
import { useTechDetails } from '../composables/use-tech-details';

defineOptions({ name: 'AiStudioFieldInspector' });

const props = defineProps<{
  fields: AiField[];
  selectedIds: string[];
  fieldTypeLabels: Record<string, string>;
  /** 栏目 key → 栏目名，关联字段要把 __targetFormKey 说成表单名 */
  formNames: Record<string, string>;
}>();

const emit = defineEmits<{
  (e: 'select', fieldIds: string[]): void;
}>();

/** 蓝图里跨表单关联的目标表单 key，导入时才换成真实的表单 id */
const TARGET_FORM_KEY = '__targetFormKey';

interface Row {
  label: string;
  value: string;
}

interface OptionRow {
  label: string;
  color: string;
}

const SPAN_LABELS: Record<string, string> = {
  '1/4': '1/4',
  '1/3': '1/3',
  '1/2': '1/2',
  '2/3': '2/3',
  '3/4': '3/4',
  full: '整行',
};

const NUMBER_FORMAT_LABELS: Record<string, string> = {
  number: '数值',
  percent: '百分比',
  currency: '金额',
};

const MEMBER_SCOPE_LABELS: Record<string, string> = {
  all_members: '全部成员',
  all: '全部',
  related_department: '关联部门',
  custom: '指定范围',
};

const DIRECTION_LABELS: Record<string, string> = {
  vertical: '竖排',
  horizontal: '横排',
};

const byId = computed(() => new Map(props.fields.map((field) => [field.id, field])));

const selected = computed<AiField[]>(() =>
  props.selectedIds.map((id) => byId.value.get(id)).filter((f): f is AiField => Boolean(f)),
);

/** 只有恰好选中一个字段时才展开属性；多选给一个清单让用户知道选了什么 */
const field = computed<AiField | null>(() =>
  selected.value.length === 1 ? selected.value[0] : null,
);

const settings = computed<Record<string, unknown>>(
  () => (field.value?.specialSettings ?? {}) as Record<string, unknown>,
);

function typeLabel(type: string): string {
  return props.fieldTypeLabels[type] ?? type;
}

function text(value: unknown): string {
  if (value === null || value === undefined) return '';
  if (Array.isArray(value))
    return value
      .map((v) => text(v))
      .filter(Boolean)
      .join('、');
  if (typeof value === 'object') {
    const obj = value as Record<string, unknown>;
    return String(obj.label ?? obj.name ?? obj.text ?? '');
  }
  return String(value);
}

function push(rows: Row[], label: string, value: unknown): void {
  const str = text(value);
  if (str !== '') rows.push({ label, value: str });
}

/** 基本属性：任何类型都有的那几项 */
const baseRows = computed<Row[]>(() => {
  const f = field.value;
  if (!f) return [];

  const rows: Row[] = [];
  push(rows, '字段标题', f.label);
  push(rows, '字段编码', f.code);
  rows.push({ label: '控件类型', value: typeLabel(f.type) });

  const span = String(f.layoutSpan ?? f.effectiveSpan ?? '');
  if (span) rows.push({ label: '布局宽度', value: SPAN_LABELS[span] ?? span });

  if (f.parentId) {
    const parent = byId.value.get(f.parentId);
    rows.push({ label: '所属子表', value: parent?.label ?? f.parentId });
  }

  rows.push({ label: '填写要求', value: f.required ? '必填' : '选填' });
  rows.push({
    label: '录入方式',
    value: f.readonly ? '只读（不允许手填）' : '用户手填',
  });
  rows.push({ label: '是否显示', value: f.visible === false ? '默认隐藏' : '显示' });
  rows.push({ label: '描述信息', value: text(f.description) || '无' });

  return rows;
});

/**
 * 「取值方式」这一段永远都在，没配也写「无」。
 *
 * 用户最常问的恰恰是这种「有没有」的问题 —— 一个单行文本到底是自己填的、还是
 * 公式算出来的。把这一段藏起来（没配就不显示）的结果是他看不出区别，只能猜。
 */
const valueRows = computed<Row[]>(() => {
  const f = field.value;
  if (!f) return [];

  const s = settings.value;
  const rows: Row[] = [];

  const mode = String(s.defaultMode ?? '');
  let initial = '空白';
  if (mode === 'custom') initial = text(s.defaultValue) || '固定值（未填）';
  else if (mode === 'formula') initial = `公式：${text(s.defaultFormulaText) || '未写'}`;
  else if (mode === 'linkage') initial = '从关联表单联动带出';
  rows.push({ label: '初始值', value: initial });

  const formula = text(s.formulaText);
  rows.push({ label: '计算公式', value: formula || '无，由人工填写' });

  return rows;
});

/** 选项类控件的全部选项，颜色一并带上 */
const optionRows = computed<OptionRow[]>(() => {
  const raw = settings.value.options;
  if (!Array.isArray(raw)) return [];

  return raw.map((item, index) => {
    if (typeof item === 'string') return { label: item, color: '' };
    const obj = (item ?? {}) as Record<string, unknown>;
    return {
      label: String(obj.label ?? obj.value ?? `选项${index + 1}`),
      color: settings.value.enableOptionColor === true ? String(obj.color ?? '') : '',
    };
  });
});

/** 子表的列，点一列就跳到那一列 */
const children = computed<AiField[]>(() => {
  const f = field.value;
  if (!f || f.type !== 'subform') return [];
  return props.fields.filter((item) => item.parentId === f.id).sort((a, b) => a.order - b.order);
});

type Settings = Record<string, unknown>;
type Describer = (rows: Row[], s: Settings) => void;

// 开关型属性只在跟默认值不一样时才占一行：push 会跳过空串，所以条件不成立就传 ''

function describeMember(rows: Row[], s: Settings): void {
  push(rows, '按钮文字', s.buttonText);
  push(rows, '选择范围', MEMBER_SCOPE_LABELS[String(s.scope ?? '')] ?? s.scope);
  push(rows, '可选自己', s.allowSelf === false ? '否' : '');
  push(rows, '默认当前用户', s.defaultCurrentAccount === true ? '是' : '');
}

function describeDepartment(rows: Row[], s: Settings): void {
  push(rows, '按钮文字', s.buttonText);
  push(rows, '选择范围', MEMBER_SCOPE_LABELS[String(s.scope ?? '')] ?? s.scope);
  push(rows, '可选上级部门', s.allowSelectParent === false ? '否' : '');
  push(rows, '默认当前部门', s.defaultCurrentDepartment === true ? '是' : '');
  push(rows, '最多选择', s.maxCount);
}

function describeUpload(rows: Row[], s: Settings): void {
  push(rows, '按钮文字', s.buttonText);
  push(rows, '允许类型', s.allowedTypes);
  push(rows, '最多数量', s.maxCount);
  if (s.maxSizeMB !== undefined && s.maxSizeMB !== '') {
    rows.push({ label: '单个大小', value: `${text(s.maxSizeMB)} MB` });
  }
}

/** 跨表单关联的目标：蓝图里存的是表单 key，要换成用户认得的名字 */
function targetFormName(s: Settings): unknown {
  const target = String(s[TARGET_FORM_KEY] ?? '');
  return target ? (props.formNames[target] ?? target) : s.sourceFormName;
}

function describeSerialRule(rule: unknown): string {
  const r = (rule ?? {}) as Settings;
  if (r.type === 'counter') return `流水 ${text(r.digits)} 位`;
  if (r.type === 'date') return `日期 ${text(r.format)}`;
  if (r.type === 'text') return `固定「${text(r.value ?? r.text)}」`;
  return text(r.type);
}

/** 类型专有属性。键名跟设计器 FieldDefaults 一致，不认识的键不显示 */
const DESCRIBERS: Record<string, Describer> = {
  input_text(rows, s) {
    push(rows, '占位提示', s.placeholder);
    push(rows, '最大长度', s.maxLength);
  },
  textarea(rows, s) {
    push(rows, '占位提示', s.placeholder);
    push(rows, '行数', s.rows);
  },
  number(rows, s) {
    push(rows, '占位提示', s.placeholder);
    push(rows, '格式', NUMBER_FORMAT_LABELS[String(s.numberFormat ?? '')] ?? s.numberFormat);
    push(rows, '小数位', s.precision);
    push(rows, '单位', s.unit);
    push(rows, '千分位', s.showThousandsSeparator === true ? '显示' : '');
  },
  date_time(rows, s) {
    push(rows, '日期格式', s.format);
    push(rows, '占位提示', s.placeholder);
    push(rows, '默认当前时间', s.defaultCurrentTime === true ? '是' : '');
    push(rows, '仅工作日', s.allowWeekdaysOnly === true ? '是' : '');
  },
  date_range(rows, s) {
    push(rows, '日期格式', s.format);
    push(rows, '开始占位', s.startPlaceholder);
    push(rows, '结束占位', s.endPlaceholder);
  },
  select(rows, s) {
    push(rows, '占位提示', s.placeholder);
  },
  multi_select(rows, s) {
    push(rows, '占位提示', s.placeholder);
  },
  radio(rows, s) {
    push(rows, '排列方向', DIRECTION_LABELS[String(s.direction ?? '')] ?? s.direction);
  },
  checkbox(rows, s) {
    push(rows, '排列方向', DIRECTION_LABELS[String(s.direction ?? '')] ?? s.direction);
  },
  member_picker: describeMember,
  member_multi: describeMember,
  department_picker: describeDepartment,
  department_multi: describeDepartment,
  attachment: describeUpload,
  image_upload(rows, s) {
    describeUpload(rows, s);
    push(rows, '展示方式', s.displayMode === 'list' ? '列表' : '卡片');
  },
  rich_text(rows, s) {
    push(rows, '最小高度', s.minHeight);
  },
  divider(rows, s) {
    push(rows, '样式', s.styleType);
    push(rows, '对齐', s.align);
  },
  subform(rows, s) {
    rows.push({ label: '允许新增行', value: s.addable === false ? '否' : '是' });
    rows.push({ label: '允许删除行', value: s.deletable === false ? '否' : '是' });
    push(rows, '新增按钮', s.addButtonText);
  },
  select_data(rows, s) {
    push(rows, '关联表单', targetFormName(s));
    push(rows, '显示字段', s.selectedDisplayFields);
    const mappings = Array.isArray(s.mappingRules) ? s.mappingRules.length : 0;
    push(rows, '字段回填', mappings > 0 ? `${mappings} 条` : '');
    push(rows, '可新建源数据', s.allowCreateSourceData === true ? '是' : '');
  },
  query(rows, s) {
    push(rows, '数据来源', targetFormName(s));
    push(rows, '显示字段', s.selectedDisplayFields);
    rows.push({ label: '显示标题', value: s.showTitle === false ? '否' : '是' });
  },
  tabs(rows, s) {
    const tabs = Array.isArray(s.tabs) ? s.tabs : [];
    push(
      rows,
      '标签页',
      tabs.map((tab) => String((tab as Settings)?.label ?? '')),
    );
  },
  serial_number(rows, s) {
    const rules = Array.isArray(s.rules) ? s.rules : [];
    push(rows, '编号规则', rules.map(describeSerialRule));
  },
};

// 初始值与计算公式已经在「取值方式」那一段里说过了，这里不再重复

const specialRows = computed<Row[]>(() => {
  const f = field.value;
  if (!f) return [];

  const rows: Row[] = [];
  DESCRIBERS[f.type]?.(rows, settings.value);
  return rows;
});

/**
 * 普通用户看的三行（product/41 第 6 节）：这一项记什么、谁来填、必不必填。
 * 字段编码、控件类型、布局宽度、公式这些收进「看技术细节」。
 */
const { on: tech } = useTechDetails();

const plainRows = computed<Row[]>(() => {
  const f = field.value;
  if (!f) return [];
  const s = settings.value;
  const what = text(f.description);
  let who = '填单的人自己填';
  if (text(s.formulaText) || s.defaultMode === 'formula') who = '不用填，系统按规则自动算出来';
  else if (s.defaultMode === 'linkage') who = '不用填，选了前面那一项后自动带出来';
  else if (f.readonly) who = '不用填，由系统带出';
  else if (f.type === 'serial_number') who = '不用填，系统自动编号';
  return [
    { label: '记什么', value: what ? `${f.label}：${what}` : f.label },
    { label: '谁来填', value: who },
    { label: '必不必填', value: f.required ? '必须填' : '可以不填' },
  ];
});

const relation = computed(() => {
  const config = field.value?.relationConfig as Record<string, unknown> | undefined;
  if (!config || config.enabled !== true) return '';
  const source = byId.value.get(String(config.sourceFieldId ?? ''));
  return `当「${source?.label ?? config.sourceFieldId}」= ${text(config.value)} 时显示`;
});
</script>

<template>
  <div class="ai-inspector h-full flex flex-col overflow-hidden">
    <div class="ai-inspector__head shrink-0 flex items-center justify-between gap-2 px-3 py-2.5 text-13px font-600">
      <span>{{ tech ? '控件属性' : '这一项怎么填' }}</span>
      <ElSwitch v-model="tech" size="small" inline-prompt active-text="技术细节" inactive-text="技术细节" aria-label="看技术细节" />
    </div>

    <div class="min-h-0 flex-1 overflow-y-auto p-3 text-13px">
      <ElEmpty
        v-if="!selected.length"
        :image-size="60"
        :description="tech ? '点击表单上的控件查看它的属性' : '点单据上的一项，看它记什么、谁来填'"
      />

      <!-- 多选：列出来就行，属性没法同时看 -->
      <template v-else-if="!field">
        <p class="m-0 mb-2 text-12px text-[var(--el-text-color-secondary)]">
          已选中 {{ selected.length }} {{ tech ? '个字段' : '项' }}，在左侧说出要怎么改：
        </p>
        <div class="flex flex-col gap-1">
          <div
            v-for="item in selected"
            :key="item.id"
            class="flex items-center gap-2 rd-4px bg-[var(--el-fill-color-light)] px-2 py-1.5"
          >
            <span class="min-w-0 flex-1 truncate">{{ item.label }}</span>
            <ElTag v-if="tech" size="small" effect="plain">{{ typeLabel(item.type) }}</ElTag>
          </div>
        </div>
      </template>

      <template v-else>
        <div class="ai-inspector__title mb-3">
          <span class="truncate text-14px font-600">{{ field.label }}</span>
          <ElTag v-if="tech" size="small" effect="plain" round>{{ typeLabel(field.type) }}</ElTag>
          <ElTag v-if="field.required" size="small" effect="plain" round type="danger">必填</ElTag>
        </div>

        <dl v-if="!tech" class="ai-inspector__list m-0">
          <template v-for="row in plainRows" :key="row.label">
            <dt>{{ row.label }}</dt>
            <dd>{{ row.value }}</dd>
          </template>
        </dl>

        <template v-if="tech">
          <div class="ai-inspector__section is-first">基本</div>
          <dl class="ai-inspector__list m-0">
            <template v-for="row in baseRows" :key="row.label">
              <dt>{{ row.label }}</dt>
              <dd>{{ row.value }}</dd>
            </template>
          </dl>

          <div class="ai-inspector__section">取值方式</div>
          <dl class="ai-inspector__list m-0">
            <template v-for="row in valueRows" :key="row.label">
              <dt>{{ row.label }}</dt>
              <dd :class="{ 'is-muted': row.value.startsWith('无') || row.value === '空白' }">
                {{ row.value }}
              </dd>
            </template>
          </dl>
        </template>

        <template v-if="optionRows.length">
          <div class="ai-inspector__section">{{ tech ? '选项' : '可以选' }}（{{ optionRows.length }} 个）</div>
          <ul class="m-0 flex flex-col gap-1 pl-0">
            <li
              v-for="(option, index) in optionRows"
              :key="index"
              class="flex items-center gap-2 rd-4px bg-[var(--el-fill-color-light)] px-2 py-1"
            >
              <span
                v-if="option.color"
                class="h-8px w-8px shrink-0 rd-full"
                :style="{ background: option.color }"
              />
              <span class="min-w-0 flex-1 truncate">{{ option.label }}</span>
            </li>
          </ul>
        </template>

        <template v-if="children.length">
          <div class="ai-inspector__section">{{ tech ? `子表字段（${children.length} 列）` : `每行要填（${children.length} 项）` }}</div>
          <div class="flex flex-col gap-1">
            <button
              v-for="child in children"
              :key="child.id"
              type="button"
              class="ai-inspector__child w-full flex cursor-pointer items-center gap-2 rd-4px border-none bg-[var(--el-fill-color-light)] px-2 py-1.5 text-left text-13px"
              @click="emit('select', [child.id])"
            >
              <span class="min-w-0 flex-1 truncate">
                {{ child.label }}
                <span v-if="child.required" class="text-[var(--el-color-danger)]">*</span>
              </span>
              <ElTag v-if="tech" size="small" effect="plain">{{ typeLabel(child.type) }}</ElTag>
            </button>
          </div>
        </template>

        <template v-if="tech && specialRows.length">
          <div class="ai-inspector__section">{{ typeLabel(field.type) }}设置</div>
          <dl class="ai-inspector__list m-0">
            <template v-for="row in specialRows" :key="row.label">
              <dt>{{ row.label }}</dt>
              <dd>{{ row.value }}</dd>
            </template>
          </dl>
        </template>

        <template v-if="tech || relation">
          <div class="ai-inspector__section">{{ tech ? '显示条件' : '什么时候出现' }}</div>
          <p class="m-0" :class="relation ? '' : 'ai-inspector__muted'">
            {{ relation || '始终显示，不受其它字段影响' }}
          </p>
        </template>

        <p class="ai-inspector__foot mb-0 mt-4 rd-6px px-2 py-1.5 text-12px leading-relaxed">
          {{ tech ? '这里只能看。要改属性、加选项或换控件类型，直接在左侧对话里说，AI 会替你改。' : '这里只能看。想改，直接在左侧对话里说，比如「这一项必须填」，AI 会替你改。' }}
        </p>
      </template>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-inspector {
  background: var(--el-bg-color);
}

.ai-inspector__head {
  border-bottom: 1px solid var(--ai-line);
  background: var(--el-bg-color);
}

.ai-inspector__title {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 6px;
}

.ai-inspector__list {
  display: grid;
  grid-template-columns: 68px minmax(0, 1fr);
  gap: 7px 10px;

  dt {
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
    min-width: 0;
    overflow-wrap: anywhere;
    color: var(--el-text-color-primary);

    /* 「无」「空白」这类兜底答案压一档，扫一眼就能跳过 */
    &.is-muted {
      color: var(--el-text-color-placeholder);
    }
  }
}

/* 小标题左边一道竖线，替代纯加粗 —— 属性一多，纯加粗分不出层级 */
.ai-inspector__section {
  position: relative;
  margin: 16px 0 8px;
  padding-left: 8px;
  font-weight: 600;
  color: var(--el-text-color-primary);

  &::before {
    position: absolute;
    top: 3px;
    bottom: 3px;
    left: 0;
    width: 2px;
    border-radius: 1px;
    background: var(--el-color-primary);
    content: '';
  }

  &.is-first {
    margin-top: 0;
  }
}

.ai-inspector__muted {
  color: var(--el-text-color-placeholder);
}

.ai-inspector__foot {
  background: var(--el-fill-color-lighter);
  color: var(--el-text-color-secondary);
}

.ai-inspector__child:hover {
  background: var(--el-color-primary-light-9);
}
</style>
