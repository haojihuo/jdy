<script setup lang="ts">
import { computed, ref } from 'vue';
import {
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElDialog,
  ElDivider,
  ElForm,
  ElFormItem,
  ElIcon,
  ElInput,
  ElInputNumber,
  ElOption,
  ElRadio,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSwitch,
  ElTooltip,
} from 'element-plus';
import { Close, Plus } from '@element-plus/icons-vue';
import type { SurveyQuestion, SurveyQuestionType } from '@/service/api/survey';
import { QUESTION_TYPES, defaultQuestionExam, isScorable, newOption, newRow, typeMeta } from '@/views/survey/shared/question-types';

/** 右栏「题目设置」：标题 / 说明 / 必答 / 选项 / 行 / 题型专属属性 /（考试模式）分值与答案 */
const props = defineProps<{ q: SurveyQuestion; exam?: boolean }>();
const emit = defineEmits<{ (e: 'change-type', type: SurveyQuestionType): void }>();

const meta = computed(() => typeMeta(props.q.type));

/** 允许在同组题型之间切换（选择题三种 / 文本两种 / 矩阵两种） */
const switchable = computed(() => {
  const groups: SurveyQuestionType[][] = [
    ['radio', 'checkbox', 'select'],
    ['text', 'textarea'],
    ['matrix_radio', 'matrix_checkbox'],
  ];
  const g = groups.find((x) => x.includes(props.q.type));
  return g ? QUESTION_TYPES.filter((t) => g.includes(t.type)) : [];
});

// ---------- 选项 ----------
function addOption() {
  props.q.options = [...(props.q.options ?? []), newOption(`选项${(props.q.options?.length ?? 0) + 1}`)];
}
function removeOption(i: number) {
  if (!props.q.options || props.q.options.length <= 1) return;
  const [removed] = props.q.options.splice(i, 1);
  props.q.logic.jumps = props.q.logic.jumps.filter((j) => j.optionId !== removed.id);
  const ex = props.q.exam;
  if (ex) {
    if (ex.answer === removed.id) ex.answer = null;
    else if (Array.isArray(ex.answer) && props.q.type === 'checkbox') ex.answer = ex.answer.filter((x: string) => x !== removed.id);
  }
}
function addRow() {
  const prefix = props.q.type === 'blank' ? '填空' : '项目';
  props.q.rows = [...(props.q.rows ?? []), newRow(`${prefix}${(props.q.rows?.length ?? 0) + 1}`)];
}
function removeRow(i: number) {
  if (!props.q.rows || props.q.rows.length <= 1) return;
  const [removed] = props.q.rows.splice(i, 1);
  const ans = props.q.exam?.answer;
  if (props.q.type === 'blank' && ans && typeof ans === 'object') delete ans[removed.id];
}

/** 判断题固定两个选项；量表最多 11 级 */
const optionLimit = computed(() => (props.q.type === 'judge' ? 2 : props.q.type === 'scale' ? 11 : 100));
const optionMin = computed(() => (props.q.type === 'judge' ? 2 : props.q.type === 'scale' ? 2 : 1));
const rowLimit = computed(() => (props.q.type === 'blank' ? 20 : 100));

// ---------- 考试 ----------
const showExam = computed(() => Boolean(props.exam) && isScorable(props.q.type));
function ensureExam() {
  if (!props.q.exam) props.q.exam = defaultQuestionExam();
  return props.q.exam;
}
/** 文本题可接受多个答案，用 | 分隔 */
const textAnswer = computed({
  get: () => (Array.isArray(props.q.exam?.answer) ? props.q.exam!.answer.join(' | ') : ''),
  set: (v: string) => {
    const list = v
      .split('|')
      .map((s) => s.trim())
      .filter(Boolean);
    ensureExam().answer = list.length ? list : null;
  },
});
function blankAnswer(rowId: string): string {
  const a = props.q.exam?.answer;
  return a && typeof a === 'object' && Array.isArray(a[rowId]) ? a[rowId].join(' | ') : '';
}
function setBlankAnswer(rowId: string, v: string) {
  const ex = ensureExam();
  const base = ex.answer && typeof ex.answer === 'object' && !Array.isArray(ex.answer) ? { ...ex.answer } : {};
  const list = v
    .split('|')
    .map((s) => s.trim())
    .filter(Boolean);
  if (list.length) base[rowId] = list;
  else delete base[rowId];
  ex.answer = Object.keys(base).length ? base : null;
}

// 批量编辑
const batchVisible = ref(false);
const batchTarget = ref<'options' | 'rows'>('options');
const batchText = ref('');
function openBatch(target: 'options' | 'rows') {
  batchTarget.value = target;
  batchText.value = (target === 'options' ? props.q.options ?? [] : props.q.rows ?? []).map((x) => x.label).join('\n');
  batchVisible.value = true;
}
function applyBatch() {
  const labels = batchText.value
    .split('\n')
    .map((s) => s.trim())
    .filter(Boolean);
  if (!labels.length) return;
  if (batchTarget.value === 'options') {
    const old = props.q.options ?? [];
    props.q.options = labels.map((label, i) => (old[i] ? { ...old[i], label } : newOption(label)));
    const ids = new Set(props.q.options.map((o) => o.id));
    props.q.logic.jumps = props.q.logic.jumps.filter((j) => ids.has(j.optionId));
  } else {
    const old = props.q.rows ?? [];
    props.q.rows = labels.map((label, i) => (old[i] ? { ...old[i], label } : newRow(label)));
  }
  batchVisible.value = false;
}

const CONTACT_FIELDS = [
  { key: 'name', label: '姓名' },
  { key: 'phone', label: '手机号' },
  { key: 'email', label: '邮箱' },
  { key: 'company', label: '单位' },
];
</script>

<template>
  <ElForm label-position="top" size="small" class="qp" @submit.prevent>
    <!-- 题型切换 -->
    <ElFormItem v-if="switchable.length > 1" label="题型">
      <ElRadioGroup :model-value="q.type" @update:model-value="emit('change-type', $event as SurveyQuestionType)">
        <ElRadioButton v-for="t in switchable" :key="t.type" :value="t.type">{{ t.label }}</ElRadioButton>
      </ElRadioGroup>
    </ElFormItem>

    <template v-if="q.type !== 'pagebreak'">
      <ElFormItem :label="q.type === 'section' ? '标题（可留空）' : '题目'">
        <ElInput v-model="q.title" type="textarea" :autosize="{ minRows: 1, maxRows: 4 }" maxlength="500" placeholder="输入题目" />
      </ElFormItem>
      <ElFormItem v-if="q.type !== 'section'" label="题目说明">
        <ElInput v-model="q.description" type="textarea" :autosize="{ minRows: 1, maxRows: 4 }" maxlength="1000" placeholder="可选，显示在题目下方" />
      </ElFormItem>
      <ElFormItem v-if="q.type === 'section'" label="说明内容">
        <ElInput v-model="q.props.content" type="textarea" :autosize="{ minRows: 3, maxRows: 10 }" maxlength="5000" placeholder="支持换行" />
      </ElFormItem>
      <ElFormItem v-if="meta.answerable" label="">
        <ElSwitch v-model="q.required" active-text="必答" />
      </ElFormItem>
    </template>
    <p v-else class="qp__tip">分页符之前的题目为一页，填写时显示「下一页」。</p>

    <!-- 选项 -->
    <template v-if="meta.hasOptions">
      <ElDivider content-position="left">{{ meta.hasRows ? '列（选项）' : q.type === 'scale' ? '量表级别（从低到高）' : '选项' }}</ElDivider>
      <div class="qp__list">
        <div v-for="(o, i) in q.options" :key="o.id" class="qp__row">
          <ElInput v-model="o.label" maxlength="200" placeholder="选项内容" />
          <ElTooltip v-if="q.type === 'radio' || q.type === 'checkbox'" content="选中后可填写文字（如「其他」）">
            <ElCheckbox v-model="o.allowInput" class="qp__row-cb">可填</ElCheckbox>
          </ElTooltip>
          <ElButton v-if="q.type !== 'judge'" text :icon="Close" :disabled="(q.options?.length ?? 0) <= optionMin" @click="removeOption(i)" />
        </div>
      </div>
      <div v-if="q.type !== 'judge'" class="qp__row-actions">
        <ElButton text type="primary" :icon="Plus" :disabled="(q.options?.length ?? 0) >= optionLimit" @click="addOption">添加选项</ElButton>
        <ElButton text @click="openBatch('options')">批量编辑</ElButton>
      </div>
      <ElFormItem v-if="!['matrix_radio', 'matrix_checkbox', 'judge', 'scale'].includes(q.type)" label="">
        <ElSwitch v-model="q.props.randomize" active-text="选项随机排列" />
      </ElFormItem>
      <template v-if="q.type === 'checkbox'">
        <div class="qp__inline">
          <ElFormItem label="最少选">
            <ElInputNumber v-model="q.props.min" :min="0" :max="q.options?.length ?? 0" controls-position="right" />
          </ElFormItem>
          <ElFormItem label="最多选（0 不限）">
            <ElInputNumber v-model="q.props.max" :min="0" :max="q.options?.length ?? 0" controls-position="right" />
          </ElFormItem>
        </div>
      </template>
    </template>

    <!-- 行 -->
    <template v-if="meta.hasRows">
      <ElDivider content-position="left">{{ q.type === 'sort' ? '排序项' : q.type === 'blank' ? '填空项（每项一个输入框）' : '行（子问题）' }}</ElDivider>
      <div class="qp__list">
        <div v-for="(r, i) in q.rows" :key="r.id" class="qp__row">
          <ElInput v-model="r.label" maxlength="200" />
          <ElButton text :icon="Close" :disabled="(q.rows?.length ?? 0) <= 1" @click="removeRow(i)" />
        </div>
      </div>
      <div class="qp__row-actions">
        <ElButton text type="primary" :icon="Plus" :disabled="(q.rows?.length ?? 0) >= rowLimit" @click="addRow">添加</ElButton>
        <ElButton text @click="openBatch('rows')">批量编辑</ElButton>
      </div>
    </template>

    <!-- 题型属性 -->
    <template v-if="q.type === 'text'">
      <ElDivider content-position="left">校验</ElDivider>
      <ElFormItem label="内容格式">
        <ElSelect v-model="q.props.format">
          <ElOption value="text" label="任意文本" />
          <ElOption value="number" label="数字" />
          <ElOption value="phone" label="手机号" />
          <ElOption value="email" label="邮箱" />
          <ElOption value="idcard" label="身份证号" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="占位提示"><ElInput v-model="q.props.placeholder" maxlength="100" /></ElFormItem>
      <div v-if="q.props.format === 'number'" class="qp__inline">
        <ElFormItem label="最小值"><ElInputNumber v-model="q.props.min" controls-position="right" /></ElFormItem>
        <ElFormItem label="最大值"><ElInputNumber v-model="q.props.max" controls-position="right" /></ElFormItem>
      </div>
      <ElFormItem v-else label="最大字数（0 不限）"><ElInputNumber v-model="q.props.maxLength" :min="0" :max="5000" controls-position="right" /></ElFormItem>
    </template>

    <template v-if="q.type === 'textarea'">
      <ElDivider content-position="left">填写</ElDivider>
      <ElFormItem label="占位提示"><ElInput v-model="q.props.placeholder" maxlength="100" /></ElFormItem>
      <ElFormItem label="最大字数（0 不限）"><ElInputNumber v-model="q.props.maxLength" :min="0" :max="20000" controls-position="right" /></ElFormItem>
    </template>

    <template v-if="q.type === 'date'">
      <ElDivider content-position="left">日期</ElDivider>
      <ElSwitch v-model="q.props.withTime" active-text="包含时间" />
    </template>

    <template v-if="q.type === 'rating'">
      <ElDivider content-position="left">评分</ElDivider>
      <ElFormItem label="最高分">
        <ElRadioGroup v-model="q.props.max">
          <ElRadioButton :value="5">5</ElRadioButton>
          <ElRadioButton :value="7">7</ElRadioButton>
          <ElRadioButton :value="10">10</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
      <ElFormItem label="图标">
        <ElRadioGroup v-model="q.props.icon">
          <ElRadioButton value="star">星星</ElRadioButton>
          <ElRadioButton value="heart">爱心</ElRadioButton>
          <ElRadioButton value="number">数字</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
      <div class="qp__inline">
        <ElFormItem label="低分文案"><ElInput v-model="q.props.lowLabel" maxlength="20" placeholder="如：很差" /></ElFormItem>
        <ElFormItem label="高分文案"><ElInput v-model="q.props.highLabel" maxlength="20" placeholder="如：很好" /></ElFormItem>
      </div>
    </template>

    <template v-if="q.type === 'nps'">
      <ElDivider content-position="left">量表文案</ElDivider>
      <div class="qp__inline">
        <ElFormItem label="0 分含义"><ElInput v-model="q.props.lowLabel" maxlength="20" /></ElFormItem>
        <ElFormItem label="10 分含义"><ElInput v-model="q.props.highLabel" maxlength="20" /></ElFormItem>
      </div>
    </template>

    <template v-if="q.type === 'slider'">
      <ElDivider content-position="left">范围</ElDivider>
      <div class="qp__inline qp__inline--3">
        <ElFormItem label="最小"><ElInputNumber v-model="q.props.min" controls-position="right" /></ElFormItem>
        <ElFormItem label="最大"><ElInputNumber v-model="q.props.max" controls-position="right" /></ElFormItem>
        <ElFormItem label="步长"><ElInputNumber v-model="q.props.step" :min="0.01" controls-position="right" /></ElFormItem>
      </div>
      <ElFormItem label="单位"><ElInput v-model="q.props.unit" maxlength="10" placeholder="如：元、%" /></ElFormItem>
    </template>

    <template v-if="q.type === 'file'">
      <ElDivider content-position="left">上传限制</ElDivider>
      <div class="qp__inline">
        <ElFormItem label="最多文件数"><ElInputNumber v-model="q.props.maxCount" :min="1" :max="5" controls-position="right" /></ElFormItem>
        <ElFormItem label="单个大小 MB"><ElInputNumber v-model="q.props.maxSizeMb" :min="1" :max="10" controls-position="right" /></ElFormItem>
      </div>
      <ElFormItem label="文件类型">
        <ElRadioGroup v-model="q.props.accept">
          <ElRadioButton value="any">不限</ElRadioButton>
          <ElRadioButton value="image">仅图片</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
    </template>

    <template v-if="q.type === 'contact'">
      <ElDivider content-position="left">收集字段</ElDivider>
      <ElCheckboxGroup v-model="q.props.fields" :min="1">
        <ElCheckbox v-for="f in CONTACT_FIELDS" :key="f.key" :value="f.key">{{ f.label }}</ElCheckbox>
      </ElCheckboxGroup>
    </template>

    <template v-if="q.type === 'scale'">
      <ElDivider content-position="left">两端文案（可选）</ElDivider>
      <div class="qp__inline">
        <ElFormItem label="左端"><ElInput v-model="q.props.lowLabel" maxlength="20" placeholder="默认取第一级" /></ElFormItem>
        <ElFormItem label="右端"><ElInput v-model="q.props.highLabel" maxlength="20" placeholder="默认取最后一级" /></ElFormItem>
      </div>
    </template>

    <template v-if="q.type === 'number'">
      <ElDivider content-position="left">数值</ElDivider>
      <div class="qp__inline">
        <ElFormItem label="最小值（空不限）"><ElInputNumber v-model="q.props.min" :value-on-clear="null" controls-position="right" /></ElFormItem>
        <ElFormItem label="最大值（空不限）"><ElInputNumber v-model="q.props.max" :value-on-clear="null" controls-position="right" /></ElFormItem>
        <ElFormItem label="步长"><ElInputNumber v-model="q.props.step" :min="0.0001" controls-position="right" /></ElFormItem>
        <ElFormItem label="小数位"><ElInputNumber v-model="q.props.decimals" :min="0" :max="4" controls-position="right" /></ElFormItem>
      </div>
      <div class="qp__inline">
        <ElFormItem label="单位"><ElInput v-model="q.props.unit" maxlength="10" placeholder="如：岁、元" /></ElFormItem>
        <ElFormItem label="占位提示"><ElInput v-model="q.props.placeholder" maxlength="100" /></ElFormItem>
      </div>
    </template>

    <template v-if="q.type === 'blank'">
      <ElDivider content-position="left">填写</ElDivider>
      <ElFormItem label="输入框占位提示"><ElInput v-model="q.props.placeholder" maxlength="100" placeholder="默认：请填写" /></ElFormItem>
    </template>

    <template v-if="q.type === 'signature'">
      <ElDivider content-position="left">签名</ElDivider>
      <ElFormItem label="签名板提示"><ElInput v-model="q.props.hint" maxlength="50" placeholder="默认：请在此处手写签名" /></ElFormItem>
      <p class="qp__tip">签名以 PNG 图片保存，可在答卷详情中查看与下载。</p>
    </template>

    <!-- 考试：分值 / 标准答案 / 解析 -->
    <template v-if="showExam && q.exam">
      <ElDivider content-position="left">考试设置</ElDivider>
      <div class="qp__exam">
        <ElFormItem label="本题分值">
          <ElInputNumber v-model="q.exam.score" :min="0" :max="1000" :step="1" :precision="1" controls-position="right" />
        </ElFormItem>

        <ElFormItem v-if="q.type === 'radio' || q.type === 'select' || q.type === 'judge'" label="正确答案">
          <ElRadioGroup v-model="q.exam.answer" class="qp__answers">
            <ElRadio v-for="o in q.options" :key="o.id" :value="o.id">{{ o.label || '（空选项）' }}</ElRadio>
          </ElRadioGroup>
        </ElFormItem>

        <template v-else-if="q.type === 'checkbox'">
          <ElFormItem label="正确答案（全部勾选）">
            <ElCheckboxGroup
              :model-value="Array.isArray(q.exam.answer) ? q.exam.answer : []"
              class="qp__answers"
              @update:model-value="q.exam.answer = ($event as string[]).length ? $event : null"
            >
              <ElCheckbox v-for="o in q.options" :key="o.id" :value="o.id">{{ o.label || '（空选项）' }}</ElCheckbox>
            </ElCheckboxGroup>
          </ElFormItem>
          <ElFormItem label=""><ElSwitch v-model="q.exam.partial" active-text="少选（无错选）得一半分" /></ElFormItem>
        </template>

        <ElFormItem v-else-if="q.type === 'text'" label="正确答案（多个可接受答案用 | 分隔）">
          <ElInput :model-value="textAnswer" maxlength="500" placeholder="如：119 | 一一九" @change="textAnswer = String($event)" />
        </ElFormItem>

        <ElFormItem v-else-if="q.type === 'number'" label="正确答案">
          <ElInputNumber v-model="q.exam.answer" :value-on-clear="null" controls-position="right" />
        </ElFormItem>

        <template v-else-if="q.type === 'blank'">
          <ElFormItem label="各空答案（多个可接受答案用 | 分隔）">
            <div class="qp__list">
              <ElInput
                v-for="r in q.rows"
                :key="r.id"
                :model-value="blankAnswer(r.id)"
                maxlength="300"
                @change="setBlankAnswer(r.id, String($event))"
              >
                <template #prepend>{{ r.label }}</template>
              </ElInput>
            </div>
          </ElFormItem>
          <ElFormItem label=""><ElSwitch v-model="q.exam.partial" active-text="按答对空数给分" /></ElFormItem>
        </template>

        <ElFormItem label="答案解析（交卷后展示）">
          <ElInput v-model="q.exam.explanation" type="textarea" :autosize="{ minRows: 2, maxRows: 6 }" maxlength="2000" placeholder="可选" />
        </ElFormItem>
        <p class="qp__tip">文本类答案判分时忽略大小写与首尾空格；未设置正确答案的题不计分。</p>
      </div>
    </template>

    <ElDialog v-model="batchVisible" title="批量编辑（每行一项）" width="420px" append-to-body>
      <ElInput v-model="batchText" type="textarea" :rows="10" />
      <template #footer>
        <ElButton @click="batchVisible = false">取消</ElButton>
        <ElButton type="primary" @click="applyBatch">应用</ElButton>
      </template>
    </ElDialog>
  </ElForm>
</template>

<style scoped lang="scss">
.qp {
  :deep(.el-form-item) {
    margin-bottom: 12px;
  }
  :deep(.el-form-item__label) {
    padding-bottom: 2px;
    font-size: 12.5px;
  }
  :deep(.el-divider--horizontal) {
    margin: 14px 0 10px;
  }
  :deep(.el-divider__text) {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
  :deep(.el-input-number) {
    width: 100%;
  }
  :deep(.el-select) {
    width: 100%;
  }
}
.qp__tip {
  margin: 0;
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}
.qp__list {
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.qp__row {
  display: flex;
  align-items: center;
  gap: 4px;
}
.qp__row-cb {
  flex-shrink: 0;
  margin-right: 0;
}
.qp__row-actions {
  display: flex;
  gap: 4px;
  margin: 6px 0 8px;
}
.qp__exam {
  padding: 10px 12px 2px;
  border-radius: 8px;
  background: color-mix(in srgb, #f59e0b 7%, transparent);
  border: 1px solid color-mix(in srgb, #f59e0b 22%, transparent);
}
.qp__answers {
  display: flex;
  flex-direction: column;
  align-items: flex-start;

  :deep(.el-radio),
  :deep(.el-checkbox) {
    height: 26px;
    margin-right: 0;
  }
}
.qp__inline {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;

  &--3 {
    grid-template-columns: 1fr 1fr 1fr;
  }
}
</style>
