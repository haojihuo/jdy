<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { VueDraggable } from 'vue-draggable-plus';
import {
  type FormRule,
  type FormRuleField,
  type FormRuleType,
  type FormRuleViolation,
  deleteFormRule,
  dryRunFormRules,
  fetchFormRules,
  formRulesErrorMessage,
  reorderFormRules,
  updateFormRule,
} from '@/service/api/jdy2-form-rules';
import RuleEditor from './rule-editor.vue';
import { APPLY_ON_OPTIONS, RULE_TYPE_LABELS, RULE_TYPE_OPTIONS, describeRule } from './rule-text';

/**
 * 表单校验规则（Z2）：设计器「数据校验」抽屉——规则列表、新增 / 编辑、拖动排序、启停、试算。
 * 规则存在服务端（不进表单 schema），改动即时生效；字段取已保存的最新定义。
 */
defineOptions({ name: 'Jdy2RulesDrawer' });

const props = defineProps<{ systemId: number; columnId: number; dirty?: boolean }>();
const visible = defineModel<boolean>({ required: true });
const emit = defineEmits<{ changed: [count: number] }>();

const loading = ref(false);
const formSaved = ref(true);
const rules = ref<FormRule[]>([]);
const fields = ref<FormRuleField[]>([]);
const editorVisible = ref(false);
const editingRule = ref<FormRule | null>(null);
const editingType = ref<FormRuleType>('unique');
const scope = computed(() => ({ systemId: props.systemId, columnId: props.columnId }));
const fieldLabel = computed(() => new Map(fields.value.map(f => [f.code, f.label])));

async function load() {
  loading.value = true;
  try {
    const res = await fetchFormRules(scope.value);
    formSaved.value = res.form_saved;
    rules.value = res.rules ?? [];
    fields.value = res.fields ?? [];
    emit('changed', rules.value.filter(r => r.enabled).length);
  } catch (e) {
    ElMessage.error(formRulesErrorMessage(e, '读取校验规则失败'));
  } finally {
    loading.value = false;
  }
}

watch(
  () => visible.value,
  v => {
    if (v) {
      load();
      resetTrial();
    }
  },
);

function openCreate(type: FormRuleType) {
  editingRule.value = null;
  editingType.value = type;
  editorVisible.value = true;
}

function openEdit(rule: FormRule) {
  editingRule.value = rule;
  editingType.value = rule.type;
  editorVisible.value = true;
}

async function toggle(rule: FormRule, enabled: boolean) {
  try {
    await updateFormRule(scope.value, rule.id, { enabled });
    rule.enabled = enabled;
    ElMessage.success(enabled ? '已启用' : '已停用');
  } catch (e) {
    ElMessage.error(formRulesErrorMessage(e, '操作失败'));
  }
  await load();
}

async function remove(rule: FormRule) {
  try {
    await ElMessageBox.confirm(`删除规则「${rule.name || RULE_TYPE_LABELS[rule.type]}」？删除后立即不再校验。`, '删除规则', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  try {
    await deleteFormRule(scope.value, rule.id);
    ElMessage.success('已删除');
  } catch (e) {
    ElMessage.error(formRulesErrorMessage(e, '删除失败'));
  }
  await load();
}

async function onSortEnd() {
  try {
    const res = await reorderFormRules(scope.value, rules.value.map(r => r.id));
    rules.value = res.rules ?? rules.value;
  } catch (e) {
    ElMessage.error(formRulesErrorMessage(e, '排序保存失败'));
    await load();
  }
}

function applyOnText(rule: FormRule): string {
  return APPLY_ON_OPTIONS.filter(o => rule.apply_on.includes(o.value))
    .map(o => o.label)
    .join(' / ');
}

function brokenText(rule: FormRule): string {
  return (rule.broken_fields ?? []).join('、');
}

// ---------- 试算 ----------
const trial = reactive({
  mode: 'create' as 'create' | 'update',
  values: {} as Record<string, string>,
  before: {} as Record<string, string>,
  running: false,
  done: false,
  passed: false,
  errors: [] as FormRuleViolation[],
});

function resetTrial() {
  trial.values = {};
  trial.before = {};
  trial.done = false;
  trial.errors = [];
}

const MULTI_TYPES = ['checkbox', 'multi_select'];

function toValue(f: FormRuleField, raw: string | undefined): unknown {
  const s = (raw ?? '').trim();
  if (s === '') return null;
  if (MULTI_TYPES.includes(f.type)) return s.split(/[、,，;；]/).map(x => x.trim()).filter(Boolean);
  if (f.type === 'select_data') return { mongoInstanceId: s };
  return s;
}

function collect(src: Record<string, string>): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  for (const f of fields.value) {
    const v = toValue(f, src[f.code]);
    if (v !== null) out[f.code] = v;
  }
  return out;
}

async function runTrial() {
  trial.running = true;
  try {
    const res = await dryRunFormRules(scope.value, collect(trial.values), {
      mode: trial.mode,
      before: trial.mode === 'update' ? collect(trial.before) : null,
    });
    trial.done = true;
    trial.passed = res.passed;
    trial.errors = res.errors ?? [];
  } catch (e) {
    ElMessage.error(formRulesErrorMessage(e, '试算失败'));
  } finally {
    trial.running = false;
  }
}

function trialFieldText(e: FormRuleViolation): string {
  return e.field ? (fieldLabel.value.get(e.field) ?? e.field) : '整条记录';
}

function trialPlaceholder(f: FormRuleField): string {
  if (MULTI_TYPES.includes(f.type)) return '多个值用顿号或逗号分隔';
  if (f.type === 'select_data') return '被关联记录的 ID（24 位）';
  if (f.options?.length) return f.options.map(o => o.label).slice(0, 4).join(' / ');
  return '';
}
</script>

<template>
  <ElDrawer v-model="visible" title="数据校验" size="680px" append-to-body destroy-on-close>
    <div v-loading="loading" class="jdy2-rules-drawer">
      <ElAlert
        v-if="dirty"
        type="warning"
        :closable="false"
        show-icon
        title="表单有未保存的修改。规则按已保存的字段配置，新加的字段请先保存表单再来设置。"
        class="mb-12px"
      />
      <ElEmpty v-if="!formSaved" description="请先保存表单设计，再配置数据校验" />
      <template v-else>
        <div class="jdy2-rules-drawer__toolbar">
          <span class="jdy2-rules-drawer__desc">提交时按顺序校验全部启用的规则，错误一次全部提示；修改即时生效。</span>
          <ElDropdown trigger="click" @command="openCreate">
            <ElButton type="primary">新增规则</ElButton>
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem v-for="o in RULE_TYPE_OPTIONS" :key="o.value" :command="o.value">
                  <div class="jdy2-rules-drawer__menu-item">
                    <strong>{{ o.label }}</strong>
                    <span>{{ o.hint }}</span>
                  </div>
                </ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
        </div>

        <ElEmpty v-if="!rules.length && !loading" description="还没有校验规则" :image-size="80" />
        <VueDraggable v-model="rules" handle=".jdy2-rules-drawer__handle" :animation="150" @end="onSortEnd">
          <div
            v-for="rule in rules"
            :key="rule.id"
            class="jdy2-rules-drawer__item"
            :class="{ 'is-broken': (rule.broken_fields ?? []).length, 'is-off': !rule.enabled }"
          >
            <span class="jdy2-rules-drawer__handle" title="拖动排序">⋮⋮</span>
            <div class="jdy2-rules-drawer__main">
              <div class="jdy2-rules-drawer__head">
                <ElTag size="small" effect="plain">{{ RULE_TYPE_LABELS[rule.type] }}</ElTag>
                <span class="jdy2-rules-drawer__name">{{ rule.name || describeRule(rule, fields) }}</span>
              </div>
              <div v-if="rule.name" class="jdy2-rules-drawer__summary">{{ describeRule(rule, fields) }}</div>
              <div class="jdy2-rules-drawer__meta">
                <span>生效：{{ applyOnText(rule) || '—' }}</span>
                <span v-if="rule.message">提示：{{ rule.message }}</span>
              </div>
              <ElTag v-if="(rule.broken_fields ?? []).length" type="danger" size="small" class="mt-4px">
                引用的字段已被删除：{{ brokenText(rule) }}（已自动停用，请修改或删除）
              </ElTag>
            </div>
            <div class="jdy2-rules-drawer__ops">
              <ElSwitch :model-value="rule.enabled" size="small" @change="toggle(rule, Boolean($event))" />
              <ElButton link type="primary" @click="openEdit(rule)">编辑</ElButton>
              <ElButton link type="danger" @click="remove(rule)">删除</ElButton>
            </div>
          </div>
        </VueDraggable>

        <ElDivider content-position="left">试算</ElDivider>
        <div class="jdy2-rules-drawer__trial">
          <div class="jdy2-rules-drawer__trial-head">
            <ElRadioGroup v-model="trial.mode" size="small">
              <ElRadioButton value="create">按新增</ElRadioButton>
              <ElRadioButton value="update">按编辑（可填改前的值）</ElRadioButton>
            </ElRadioGroup>
            <ElButton size="small" @click="resetTrial">清空</ElButton>
            <ElButton size="small" type="primary" :loading="trial.running" @click="runTrial">运行试算</ElButton>
          </div>
          <p class="jdy2-rules-drawer__desc">只校验不保存；唯一规则会和库里已有的记录比对。</p>
          <div class="jdy2-rules-drawer__trial-grid">
            <template v-for="f in fields" :key="f.code">
              <label class="jdy2-rules-drawer__trial-label" :title="f.code">{{ f.label }}</label>
              <ElInput
                v-if="trial.mode === 'update'"
                v-model="trial.before[f.code]"
                size="small"
                placeholder="改前"
                :class="'jdy2-rules-drawer__trial-before'"
              />
              <ElInput v-model="trial.values[f.code]" size="small" :placeholder="trialPlaceholder(f) || (trial.mode === 'update' ? '改后' : '')" />
            </template>
          </div>
          <div v-if="trial.done" class="jdy2-rules-drawer__trial-result">
            <ElAlert v-if="trial.passed" type="success" :closable="false" show-icon title="全部通过" />
            <ElAlert v-else type="error" :closable="false" show-icon :title="`未通过（${trial.errors.length} 处）`">
              <div v-for="(e, i) in trial.errors" :key="i">{{ trialFieldText(e) }}：{{ e.message }}</div>
            </ElAlert>
          </div>
        </div>
      </template>
    </div>

    <RuleEditor
      v-model="editorVisible"
      :system-id="systemId"
      :column-id="columnId"
      :fields="fields"
      :rule="editingRule"
      :type="editingType"
      @saved="load"
    />
  </ElDrawer>
</template>

<style scoped>
.jdy2-rules-drawer__toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 12px;
}

.jdy2-rules-drawer__desc {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.jdy2-rules-drawer__menu-item {
  display: flex;
  flex-direction: column;
  line-height: 1.5;
  padding: 2px 0;
}

.jdy2-rules-drawer__menu-item span {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.jdy2-rules-drawer__item {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 10px 12px;
  margin-bottom: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-bg-color);
}

.jdy2-rules-drawer__item.is-off {
  opacity: 0.6;
}

.jdy2-rules-drawer__item.is-broken {
  border-color: var(--el-color-danger-light-5);
  background: var(--el-color-danger-light-9);
}

.jdy2-rules-drawer__handle {
  cursor: move;
  user-select: none;
  color: var(--el-text-color-placeholder);
  padding-top: 2px;
}

.jdy2-rules-drawer__main {
  flex: 1;
  min-width: 0;
}

.jdy2-rules-drawer__head {
  display: flex;
  align-items: center;
  gap: 8px;
}

.jdy2-rules-drawer__name {
  font-weight: 600;
  overflow-wrap: anywhere;
}

.jdy2-rules-drawer__summary,
.jdy2-rules-drawer__meta {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-regular);
  overflow-wrap: anywhere;
}

.jdy2-rules-drawer__meta {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  color: var(--el-text-color-secondary);
}

.jdy2-rules-drawer__ops {
  display: flex;
  align-items: center;
  gap: 4px;
  flex-shrink: 0;
}

.jdy2-rules-drawer__trial-head {
  display: flex;
  align-items: center;
  gap: 8px;
}

.jdy2-rules-drawer__trial-grid {
  display: grid;
  grid-template-columns: 120px 1fr;
  gap: 6px 10px;
  align-items: center;
  margin: 8px 0;
}

.jdy2-rules-drawer__trial-grid:has(.jdy2-rules-drawer__trial-before) {
  grid-template-columns: 120px 1fr 1fr;
}

.jdy2-rules-drawer__trial-label {
  font-size: 13px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.jdy2-rules-drawer__trial-result {
  margin-top: 8px;
}
</style>
