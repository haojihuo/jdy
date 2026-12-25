<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElInput, ElOption, ElRadioButton, ElRadioGroup, ElSelect, ElTag } from 'element-plus';
import {
  type AssistFormula,
  type AssistOption,
  type AssistResult,
  askFormulaSentence,
  assistErrorMessage,
  parseFormulaSentence,
} from '@/service/api/formula-assist';
import type { CreateFieldAfterFn } from '@/views/form-designer/modules/properties/property-types';
import type { FieldSchema, FieldType } from '@/views/form-designer/types/schema';
import { readDefaultFormulaText, readFieldDefaultMode } from '@/views/form-designer/utils/default-value-utils';
import { formulaCycleMessage } from '@/views/form-designer/utils/field-dependencies';
import { formulaFunctionError, formulaSyntaxError } from '@/views/form-designer/utils/formula-syntax';
import { type SampleTable, buildAssistFields, buildSamples, exampleSentences, runSample } from './samples';

defineOptions({ name: 'FormulaAssistDialog' });

const props = defineProps<{
  field: FieldSchema;
  allFields: FieldSchema[];
  createFieldAfter?: CreateFieldAfterFn;
}>();

const visible = defineModel<boolean>({ required: true });

/** 只有点了「用这个」才发出来；在这之前不动表单 */
const emit = defineEmits<{ confirm: [formulaText: string] }>();

const TYPE_LABELS: Record<string, string> = { number: '数字', date_time: '日期', input_text: '单行文本' };

const sentence = ref('');
const loading = ref<'' | 'rule' | 'ai'>('');
const error = ref('');
const result = ref<AssistResult | null>(null);
const blankMode = ref<'zero' | 'empty'>('zero');
const table = ref<SampleTable>({ columns: [], rows: [] });
const showFormula = ref(false);
const inputRef = ref<InstanceType<typeof ElInput> | null>(null);
let running: AbortController | null = null;

const context = computed(() => buildAssistFields(props.allFields, props.field));
const examples = computed(() => exampleSentences(context.value.target, context.value.fields));

const chosen = computed<AssistFormula | null>(() => {
  const r = result.value;
  if (r?.status !== 'ok') return null;
  return r.blank ? r.blank[blankMode.value] : r;
});

/** 交给表单之前再查一遍：写法、函数、和别的字段有没有互相等 */
const blocked = computed(() => {
  if (!chosen.value) return '';
  const text = chosen.value.formula;
  return formulaSyntaxError(text) || formulaFunctionError(text) || formulaCycleMessage(props.allFields, { id: props.field.id, text }) || '';
});

const results = computed(() => {
  const formula = chosen.value?.formula;
  return formula ? table.value.rows.map((row) => runSample(props.allFields, props.field, formula, table.value, row)) : [];
});

const replaces = computed(() => {
  const mode = readFieldDefaultMode(props.field);
  if (mode === 'linkage') return '用了以后，这个字段现在的「数据联动」设置会被换掉。';
  if (readDefaultFormulaText(props.field.specialSettings)) return '用了以后，这个字段现在的公式会被换掉。';
  const value = props.field.specialSettings?.defaultValue;
  const hasValue = Array.isArray(value) ? value.length > 0 : value !== undefined && value !== null && String(value) !== '';
  return hasValue || props.field.specialSettings?.defaultCurrentTime ? '用了以后，这个字段现在的默认值会被换掉。' : '';
});

function stop(): void {
  running?.abort();
  running = null;
  loading.value = '';
}

function reset(): void {
  stop();
  error.value = '';
  result.value = null;
  showFormula.value = false;
}

watch(visible, (open) => {
  reset();
  if (open) {
    sentence.value = '';
    nextTick(() => inputRef.value?.focus());
  }
});

// 换了字段（面板复用同一个组件）就关掉，免得把公式写到别的字段上
watch(
  () => props.field.id,
  () => {
    visible.value = false;
  },
);

// 改了话，旧的结果就不算数了
watch(sentence, () => {
  if (result.value || error.value || loading.value) reset();
});

async function run(kind: 'rule' | 'ai'): Promise<void> {
  const text = sentence.value.trim();
  if (!text || loading.value) return;
  reset();
  const mine = new AbortController();
  running = mine;
  loading.value = kind;
  try {
    const body = { sentence: text, ...context.value };
    const r = await (kind === 'ai' ? askFormulaSentence : parseFormulaSentence)(body, mine.signal);
    if (running !== mine) return;
    if (r.status === 'ok') {
      blankMode.value = r.blank?.current ?? 'zero';
      table.value = buildSamples(props.allFields, props.field, r.refs);
    }
    result.value = r;
  } catch (e) {
    if (running === mine) error.value = assistErrorMessage(e);
  } finally {
    if (running === mine) {
      running = null;
      loading.value = '';
    }
  }
}

async function say(text: string, submit = true): Promise<void> {
  sentence.value = text;
  await nextTick();
  if (submit) await run('rule');
  else inputRef.value?.focus();
}

const pick = (option: AssistOption) => say(option.text, option.submit !== false);

async function addField(item: { label: string; type: string }): Promise<void> {
  const created = props.createFieldAfter?.(props.field.id, { type: item.type as FieldType, label: item.label });
  if (!created) {
    error.value = '没能加上这个字段，请先在左边拖一个进来。';
    return;
  }
  await nextTick();
  await run('rule');
}

function onEnter(event: Event | KeyboardEvent): void {
  // 中文输入法选字时的回车不算
  if (event instanceof KeyboardEvent && (event.isComposing || event.shiftKey)) return;
  event.preventDefault();
  run('rule');
}

function use(): void {
  if (!chosen.value || blocked.value) return;
  emit('confirm', chosen.value.formula);
  visible.value = false;
}
</script>

<template>
  <ElDialog v-model="visible" class="formula-assist" width="min(720px, calc(100vw - 24px))" append-to-body destroy-on-close :close-on-click-modal="false">
    <template #header>
      <div class="formula-assist__title">用一句话设置「{{ field.label || '未命名字段' }}」</div>
      <div class="formula-assist__sub">说清楚用哪几个字段、怎么算。先看样例算得对不对，点「用这个」才会改表单。</div>
    </template>

    <ElInput
      ref="inputRef"
      v-model="sentence"
      type="textarea"
      :autosize="{ minRows: 2, maxRows: 5 }"
      maxlength="200"
      show-word-limit
      :placeholder="examples[0] ? `例如：${examples[0]}` : '例如：数量乘单价，没填就空着'"
      aria-label="说一句话"
      @keydown.enter="onEnter"
    />
    <div class="formula-assist__bar">
      <div v-if="!result && !error && examples.length" class="formula-assist__chips">
        <span class="formula-assist__muted">试试：</span>
        <button v-for="item in examples" :key="item" type="button" class="formula-assist__chip" @click="say(item, false)">{{ item }}</button>
      </div>
      <ElButton class="formula-assist__go" type="primary" :plain="result?.status === 'ok'" :loading="loading === 'rule'" :disabled="!sentence.trim() || loading === 'ai'" @click="run('rule')">看看结果</ElButton>
    </div>

    <ElAlert v-if="error" class="formula-assist__block" type="warning" :title="error" show-icon :closable="false" />

    <div v-if="loading === 'ai'" class="formula-assist__block formula-assist__muted">AI 正在写公式，一般要几秒到半分钟……</div>

    <section v-if="result?.status === 'clarify'" class="formula-assist__block formula-assist__card">
      <div class="formula-assist__question">{{ result.question }}</div>
      <div v-if="result.options.length" class="formula-assist__options">
        <ElButton v-for="item in result.options" :key="item.label + item.text" size="small" @click="pick(item)">{{ item.label }}</ElButton>
      </div>
      <div v-if="result.missing.length && createFieldAfter" class="formula-assist__options">
        <ElButton v-for="item in result.missing" :key="item.label" size="small" type="primary" plain @click="addField(item)">
          加一个{{ TYPE_LABELS[item.type] || '' }}字段「{{ item.label }}」
        </ElButton>
        <span class="formula-assist__muted">会加在这个字段后面</span>
      </div>
      <div v-if="!result.options.length && !result.missing.length" class="formula-assist__muted">改一下上面的话，再点「看看结果」。</div>
    </section>

    <section v-else-if="result?.status === 'need_ai'" class="formula-assist__block formula-assist__card">
      <template v-if="result.ai.available">
        <div class="formula-assist__question">这种说法系统还不认识，可以让 AI 来写。</div>
        <div class="formula-assist__muted">
          <template v-if="result.ai.points !== null">大约扣 {{ result.ai.points }} 点，没写出能用的不扣。</template>
          会把这句话和字段名（不含填过的数据）发给 AI。
        </div>
        <div class="formula-assist__options">
          <ElButton size="small" type="primary" @click="run('ai')">让 AI 试试<template v-if="result.ai.points !== null">（约 {{ result.ai.points }} 点）</template></ElButton>
        </div>
      </template>
      <template v-else>
        <div class="formula-assist__question">这种说法系统还不认识，换个说法试试。</div>
        <div class="formula-assist__muted">现在不能让 AI 来写：{{ result.ai.reason }}</div>
      </template>
    </section>

    <section v-else-if="chosen && result?.status === 'ok'" class="formula-assist__block">
      <div class="formula-assist__card">
        <div class="formula-assist__question">{{ chosen.explanation }}</div>
        <ul v-if="chosen.notes.length" class="formula-assist__notes">
          <li v-for="note in chosen.notes" :key="note">{{ note }}</li>
        </ul>
        <div v-if="chosen.refs.length" class="formula-assist__used">
          <span class="formula-assist__muted">用到的字段</span>
          <ElTag v-for="item in chosen.refs" :key="item.ref" size="small" type="info">{{ item.group ? `${item.group}·${item.label}` : item.label }}</ElTag>
        </div>
        <div v-if="result.blank" class="formula-assist__used">
          <span class="formula-assist__muted">有数字没填时</span>
          <ElRadioGroup v-model="blankMode" size="small">
            <ElRadioButton value="zero">当 0 算</ElRadioButton>
            <ElRadioButton value="empty">空着不算</ElRadioButton>
          </ElRadioGroup>
        </div>
      </div>

      <div class="formula-assist__sample-title">试算<span class="formula-assist__muted">（和填表时一样的算法，数可以改）</span></div>
      <div class="formula-assist__table-wrap" tabindex="0">
        <table class="formula-assist__table">
          <thead>
            <tr>
              <th v-for="col in table.columns" :key="col.ref">{{ col.label }}<span v-if="col.many" class="formula-assist__muted">（每行一个数，逗号隔开）</span></th>
              <th class="is-result">{{ field.label }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, i) in table.rows" :key="i">
              <td v-for="col in table.columns" :key="col.ref">
                <ElSelect v-if="col.options.length" v-model="row.values[col.ref]" size="small" clearable placeholder="没填" :aria-label="col.label" @clear="row.values[col.ref] = ''">
                  <ElOption v-for="item in col.options" :key="item.value" :label="item.label" :value="item.value" />
                </ElSelect>
                <ElInput v-else v-model="row.values[col.ref]" size="small" placeholder="没填" :aria-label="col.label" />
              </td>
              <td class="is-result">
                <strong v-if="results[i]?.text">{{ results[i].text }}</strong>
                <span v-else class="formula-assist__muted">空着</span>
                <div v-if="results[i]?.issue" class="formula-assist__issue">{{ results[i].issue }}</div>
                <div v-else-if="row.note" class="formula-assist__muted">{{ row.note }}</div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <button type="button" class="formula-assist__link" :aria-expanded="showFormula" @click="showFormula = !showFormula">{{ showFormula ? '收起公式' : '看公式' }}</button>
      <code v-if="showFormula" class="formula-assist__code">{{ chosen.formula }}</code>
      <ElAlert v-if="blocked" class="formula-assist__block" type="error" :title="`这个公式不能用：${blocked}`" show-icon :closable="false" />
      <div v-else-if="replaces" class="formula-assist__muted formula-assist__replace">{{ replaces }}</div>
    </section>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :disabled="!chosen || Boolean(blocked)" @click="use">用这个</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.formula-assist__title {
  font-size: 16px;
  font-weight: 600;
  color: var(--el-text-color-primary);
  word-break: break-all;
}

.formula-assist__sub,
.formula-assist__muted {
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.formula-assist__bar {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  gap: 8px;
  margin-top: 8px;
}

.formula-assist__chips {
  display: flex;
  flex: 1 1 260px;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.formula-assist__chip {
  padding: 2px 10px;
  font-size: 12px;
  line-height: 20px;
  color: var(--el-text-color-regular);
  text-align: left;
  cursor: pointer;
  background: var(--el-fill-color-light);
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;

  &:hover,
  &:focus-visible {
    color: var(--el-color-primary);
    border-color: var(--el-color-primary);
  }
}

.formula-assist__go {
  margin-left: auto;
}

.formula-assist__block {
  margin-top: 12px;
}

.formula-assist__card {
  padding: 12px;
  background: var(--el-fill-color-lighter);
  border-radius: 6px;
}

.formula-assist__question {
  font-size: 14px;
  line-height: 1.7;
  color: var(--el-text-color-primary);
  word-break: break-word;
}

.formula-assist__options,
.formula-assist__used {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 8px;

  :deep(.el-button) {
    max-width: 100%;
    height: auto;
    min-height: 24px;
    margin-left: 0;
    white-space: normal;
    text-align: left;
  }
}

.formula-assist__notes {
  padding-left: 18px;
  margin: 6px 0 0;
  font-size: 12px;
  line-height: 1.7;
  color: var(--el-text-color-secondary);
}

.formula-assist__sample-title {
  margin: 14px 0 6px;
  font-size: 14px;
  font-weight: 600;
}

.formula-assist__table-wrap {
  overflow-x: auto;
}

.formula-assist__table {
  width: 100%;
  font-size: 13px;
  border-collapse: collapse;

  th,
  td {
    min-width: 116px;
    padding: 6px 8px;
    text-align: left;
    vertical-align: top;
    border: 1px solid var(--el-border-color-lighter);
  }

  th {
    font-weight: 500;
    background: var(--el-fill-color-light);
  }

  .is-result {
    min-width: 120px;
    background: var(--el-color-primary-light-9);
  }
}

.formula-assist__issue {
  font-size: 12px;
  color: var(--el-color-danger);
}

.formula-assist__link {
  padding: 0;
  margin-top: 10px;
  font-size: 12px;
  color: var(--el-color-primary);
  cursor: pointer;
  background: none;
  border: 0;
}

.formula-assist__code {
  display: block;
  padding: 8px;
  margin-top: 6px;
  font-size: 12px;
  word-break: break-all;
  white-space: pre-wrap;
  background: var(--el-fill-color-light);
  border-radius: 4px;
}

.formula-assist__replace {
  margin-top: 8px;
}
</style>
