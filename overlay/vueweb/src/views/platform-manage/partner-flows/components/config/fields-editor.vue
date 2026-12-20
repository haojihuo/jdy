<script setup lang="ts">
import { reactive, ref } from 'vue';
import { ElButton, ElCheckbox, ElDialog, ElInput, ElInputNumber, ElOption, ElSelect, ElTag } from 'element-plus';
import { Bottom, Delete, Plus, Top, View } from '@element-plus/icons-vue';
import FormFields from '@/views/partner-join/components/form-fields.vue';

/**
 * 轻量字段行编辑器（P2 §3.4 一期方案）：增删改字段、上下移动、必填、选项、预填来源；「预览」用企业端同一个渲染组件。
 * 字段 key 只允许字母数字下划线，条件判断里引用为 form.<节点>.<key>，发布后改 key 会让条件失效，所以改 key 时给提示。
 */
defineOptions({ name: 'PartnerFieldsEditor' });

const props = defineProps<{ fields: Api.PartnerFlow.FormField[]; readonly?: boolean; title?: string }>();

const TYPES: { value: Api.PartnerFlow.FieldType; label: string }[] = [
  { value: 'input', label: '单行文本' },
  { value: 'textarea', label: '多行文本' },
  { value: 'number', label: '数字' },
  { value: 'money', label: '金额' },
  { value: 'date', label: '日期' },
  { value: 'radio', label: '单选' },
  { value: 'checkbox', label: '多选' },
  { value: 'select', label: '下拉' },
  { value: 'mobile', label: '手机号' },
  { value: 'email', label: '邮箱' },
  { value: 'region', label: '地址 / 地区' },
  { value: 'attachment', label: '附件' },
  { value: 'image', label: '图片' },
  { value: 'divider', label: '分割线 / 说明' },
];

const PREFILL = [
  { value: '', label: '不预填' },
  { value: 'cert', label: '企业认证资料' },
  { value: 'profile', label: '伙伴档案' },
  { value: 'last', label: '上一次申请' },
];

const hasOptions = (t: string) => t === 'radio' || t === 'checkbox' || t === 'select';

function add() {
  let i = props.fields.length + 1;
  while (props.fields.some((f) => f.field === `f${i}`)) i += 1;
  props.fields.push({ field: `f${i}`, label: `字段 ${i}`, type: 'input', required: false });
}

function move(i: number, d: -1 | 1) {
  const j = i + d;
  if (j < 0 || j >= props.fields.length) return;
  const [x] = props.fields.splice(i, 1);
  props.fields.splice(j, 0, x);
}

function remove(i: number) {
  props.fields.splice(i, 1);
}

function optionsText(f: Api.PartnerFlow.FormField) {
  return (f.options ?? []).map((o) => (o.value === o.label ? o.label : `${o.value}=${o.label}`)).join('\n');
}

function setOptions(f: Api.PartnerFlow.FormField, text: string) {
  f.options = text
    .split('\n')
    .map((l) => l.trim())
    .filter(Boolean)
    .map((l) => {
      const [v, ...rest] = l.split('=');
      return { value: v.trim(), label: (rest.join('=') || v).trim() };
    });
}

function fixKey(f: Api.PartnerFlow.FormField) {
  f.field = f.field.replace(/[^\w]/g, '_');
}

const preview = reactive({ visible: false, model: {} as Record<string, any> });
const expanded = ref<number | null>(null);
function openPreview() {
  preview.model = {};
  props.fields.forEach((f) => {
    if (f.type === 'checkbox' || f.type === 'attachment' || f.type === 'image') preview.model[f.field] = [];
  });
  preview.visible = true;
}
</script>

<template>
  <div class="pfe">
    <div class="pfe-head">
      <span class="pfe-title">{{ title ?? '字段' }}（{{ fields.length }}）</span>
      <ElButton size="small" :icon="View" @click="openPreview">预览</ElButton>
    </div>
    <div v-for="(f, i) in fields" :key="i" class="pfe-row">
      <div class="pfe-line">
        <ElInput v-model="f.label" size="small" placeholder="名称" class="pfe-label" :disabled="readonly" />
        <ElSelect v-model="f.type" size="small" class="pfe-type" :disabled="readonly">
          <ElOption v-for="t in TYPES" :key="t.value" :value="t.value" :label="t.label" />
        </ElSelect>
        <ElCheckbox v-if="f.type !== 'divider'" v-model="f.required" size="small" :disabled="readonly">必填</ElCheckbox>
        <span class="pfe-ops">
          <ElButton link size="small" @click="expanded = expanded === i ? null : i">{{ expanded === i ? '收起' : '更多' }}</ElButton>
          <template v-if="!readonly">
            <ElButton link size="small" :icon="Top" :disabled="i === 0" @click="move(i, -1)" />
            <ElButton link size="small" :icon="Bottom" :disabled="i === fields.length - 1" @click="move(i, 1)" />
            <ElButton link size="small" type="danger" :icon="Delete" @click="remove(i)" />
          </template>
        </span>
      </div>
      <div v-if="expanded === i" class="pfe-more">
        <label>
          <span>字段 key</span>
          <ElInput v-model="f.field" size="small" :disabled="readonly" @blur="fixKey(f)" />
        </label>
        <label v-if="f.type !== 'divider'">
          <span>提示文字</span>
          <ElInput v-model="f.placeholder" size="small" :disabled="readonly" />
        </label>
        <label v-if="f.type !== 'divider'">
          <span>说明</span>
          <ElInput v-model="f.help" size="small" :disabled="readonly" />
        </label>
        <label v-if="hasOptions(f.type)">
          <span>选项（每行一个，可写 值=显示名）</span>
          <ElInput :model-value="optionsText(f)" type="textarea" :rows="3" size="small" :disabled="readonly" @update:model-value="(v: string) => setOptions(f, v)" />
        </label>
        <template v-if="f.type === 'number' || f.type === 'money'">
          <label>
            <span>最小值</span>
            <ElInputNumber v-model="f.min" size="small" controls-position="right" :disabled="readonly" />
          </label>
          <label>
            <span>最大值</span>
            <ElInputNumber v-model="f.max" size="small" controls-position="right" :disabled="readonly" />
          </label>
        </template>
        <label v-if="f.type === 'input' || f.type === 'textarea'">
          <span>最多字数</span>
          <ElInputNumber v-model="f.max_length" size="small" :min="1" controls-position="right" :disabled="readonly" />
        </label>
        <label v-if="f.type === 'attachment' || f.type === 'image'">
          <span>最多个数</span>
          <ElInputNumber v-model="f.max_count" size="small" :min="1" :max="20" controls-position="right" :disabled="readonly" />
        </label>
        <label v-if="f.type !== 'divider'">
          <span>预填来源</span>
          <ElSelect v-model="f.prefill" size="small" :disabled="readonly">
            <ElOption v-for="p in PREFILL" :key="p.value" :value="p.value" :label="p.label" />
          </ElSelect>
        </label>
      </div>
    </div>
    <div v-if="!fields.length" class="pfe-empty">还没有字段</div>
    <ElButton v-if="!readonly" size="small" :icon="Plus" class="pfe-add" @click="add">添加字段</ElButton>
    <p class="pfe-tip">
      <ElTag size="small" effect="plain">提示</ElTag>
      不支持子表、关联表单、成员 / 部门、公式、联动（依赖租户上下文）。
    </p>

    <ElDialog v-model="preview.visible" title="表单预览（企业端看到的样子）" width="640px" append-to-body>
      <FormFields :fields="fields" :model="preview.model" />
    </ElDialog>
  </div>
</template>

<style scoped>
.pfe-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 6px;
}

.pfe-title {
  font-weight: 600;
}

.pfe-row {
  padding: 6px;
  margin-bottom: 6px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.pfe-line {
  display: flex;
  align-items: center;
  gap: 6px;
}

.pfe-label {
  flex: 1;
}

.pfe-type {
  width: 110px;
}

.pfe-ops {
  display: inline-flex;
  margin-left: auto;
}

.pfe-ops :deep(.el-button + .el-button) {
  margin-left: 2px;
}

.pfe-more {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 6px 10px;
  padding-top: 6px;
}

.pfe-more label {
  display: flex;
  flex-direction: column;
  gap: 2px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pfe-empty {
  padding: 10px;
  font-size: 12px;
  text-align: center;
  color: var(--el-text-color-secondary);
}

.pfe-add {
  width: 100%;
}

.pfe-tip {
  display: flex;
  gap: 6px;
  align-items: center;
  margin: 6px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
