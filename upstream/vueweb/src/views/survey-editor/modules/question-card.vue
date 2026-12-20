<script setup lang="ts">
import { computed } from 'vue';
import { ElIcon, ElTooltip } from 'element-plus';
import { ArrowDown, ArrowUp, Brush, Check, Close, CopyDocument, Delete, Minus, Plus, Rank, Star, Upload } from '@element-plus/icons-vue';
import type { SurveyQuestion } from '@/service/api/survey';
import { hasExamAnswer, isScorable, typeMeta } from '@/views/survey/shared/question-types';

/** 画布中的一道题：静态示意（不可交互），标题可直接编辑；悬浮工具条 */
const props = defineProps<{
  q: SurveyQuestion;
  number: number | undefined;
  selected: boolean;
  showNumber: boolean;
  color: string;
  isFirst: boolean;
  isLast: boolean;
  hasLogic: boolean;
  exam?: boolean;
}>();
const emit = defineEmits<{
  (e: 'select'): void;
  (e: 'remove'): void;
  (e: 'duplicate'): void;
  (e: 'move', delta: number): void;
  (e: 'update:title', v: string): void;
  /** 按住拖拽把手：父级据此把卡片置为 draggable，避免选中标题文字时误触发拖拽 */
  (e: 'grip'): void;
}>();

const meta = computed(() => typeMeta(props.q.type));

const CONTACT_LABEL: Record<string, string> = { name: '姓名', phone: '手机号', email: '邮箱', company: '单位' };

/** 考试模式下的分值徽标：未设答案时提示 */
const examBadge = computed(() => {
  if (!props.exam || !isScorable(props.q.type)) return null;
  if (!hasExamAnswer(props.q)) return { text: '未设答案', warn: true };
  return { text: `${props.q.exam?.score ?? 0} 分`, warn: false };
});
function isCorrect(optionId: string): boolean {
  if (!props.exam) return false;
  const a = props.q.exam?.answer;
  return Array.isArray(a) ? a.includes(optionId) : a === optionId;
}

function onTitleInput(ev: Event) {
  emit('update:title', (ev.target as HTMLElement).innerText.replace(/\n/g, ' ').trim());
}
function onTitleKeydown(ev: KeyboardEvent) {
  if (ev.key === 'Enter') {
    ev.preventDefault();
    (ev.target as HTMLElement).blur();
  }
}
</script>

<template>
  <div class="qc" :class="{ 'is-selected': selected, [`qc--${q.type}`]: true }" :style="{ '--c': color }" @mousedown="emit('select')">
    <ElTooltip content="按住拖动排序" placement="left">
      <div class="qc__grip" @mousedown.stop="emit('grip'); emit('select')"><ElIcon><Rank /></ElIcon></div>
    </ElTooltip>
    <!-- 分页符 -->
    <template v-if="q.type === 'pagebreak'">
      <div class="qc__pagebreak"><span>分页</span></div>
    </template>

    <template v-else>
      <div class="qc__head">
        <span v-if="showNumber && number" class="qc__num">{{ number }}.</span>
        <div
          class="qc__title"
          :class="{ 'is-empty': !q.title }"
          contenteditable="true"
          spellcheck="false"
          data-placeholder="点击输入题目"
          @blur="onTitleInput"
          @keydown="onTitleKeydown"
          v-text="q.title"
        />
        <span v-if="q.required && meta.answerable" class="qc__req">*</span>
        <span v-if="examBadge" class="qc__score" :class="{ 'is-warn': examBadge.warn }">{{ examBadge.text }}</span>
      </div>
      <div v-if="q.description" class="qc__desc">{{ q.description }}</div>

      <!-- 题型示意 -->
      <div class="qc__body">
        <!-- 单选 / 多选 -->
        <ul v-if="q.type === 'radio' || q.type === 'checkbox'" class="opts">
          <li v-for="o in q.options" :key="o.id" class="opts__item" :class="{ 'is-correct': isCorrect(o.id) }">
            <span class="opts__mark" :class="q.type === 'radio' ? 'opts__mark--radio' : 'opts__mark--check'" />
            <span class="opts__label">{{ o.label }}</span>
            <span v-if="o.allowInput" class="opts__input">请填写…</span>
            <span v-if="isCorrect(o.id)" class="opts__ok"><ElIcon><Check /></ElIcon>正确答案</span>
          </li>
        </ul>

        <!-- 判断 -->
        <div v-else-if="q.type === 'judge'" class="judge">
          <div v-for="(o, i) in q.options" :key="o.id" class="judge__tile" :class="{ 'is-correct': isCorrect(o.id) }">
            <ElIcon><component :is="i === 0 ? Check : Close" /></ElIcon>
            {{ o.label }}
          </div>
        </div>

        <!-- 下拉 -->
        <div v-else-if="q.type === 'select'" class="fake-select">
          <span>{{ exam && q.exam?.answer ? `正确答案：${q.options?.find((o) => o.id === q.exam?.answer)?.label ?? ''}` : '请选择' }}</span>
          <ElIcon><ArrowDown /></ElIcon>
        </div>

        <!-- 量表 -->
        <div v-else-if="q.type === 'scale'" class="scale">
          <div class="scale__dots">
            <span v-for="(o, i) in q.options" :key="o.id" class="scale__dot" :style="{ '--s': 0.7 + Math.abs(i - ((q.options?.length ?? 1) - 1) / 2) * 0.12 }" />
          </div>
          <div class="slider__labels">
            <span>{{ q.props.lowLabel || q.options?.[0]?.label }}</span>
            <span>{{ q.props.highLabel || q.options?.[(q.options?.length ?? 1) - 1]?.label }}</span>
          </div>
        </div>

        <!-- 数字 -->
        <div v-else-if="q.type === 'number'" class="number">
          <span class="number__btn"><ElIcon><Minus /></ElIcon></span>
          <span class="number__val">{{ exam && q.exam?.answer !== null && q.exam?.answer !== undefined ? q.exam.answer : q.props.placeholder || '0' }}</span>
          <span class="number__btn"><ElIcon><Plus /></ElIcon></span>
          <span v-if="q.props.unit" class="number__unit">{{ q.props.unit }}</span>
          <span v-if="q.props.min !== null || q.props.max !== null" class="number__range">范围 {{ q.props.min ?? '不限' }} ~ {{ q.props.max ?? '不限' }}</span>
        </div>

        <!-- 多项填空 -->
        <div v-else-if="q.type === 'blank'" class="blank">
          <div v-for="(r, i) in q.rows" :key="r.id" class="blank__row">
            <span class="blank__idx">{{ i + 1 }}</span>
            <span class="blank__lbl">{{ r.label }}</span>
            <span class="blank__line">{{ exam && q.exam?.answer?.[r.id]?.length ? q.exam.answer[r.id].join(' / ') : q.props.placeholder || '请填写' }}</span>
          </div>
        </div>

        <!-- 签名 -->
        <div v-else-if="q.type === 'signature'" class="sign">
          <ElIcon class="sign__icon"><Brush /></ElIcon>
          <span>{{ q.props.hint || '请在此处手写签名' }}</span>
        </div>

        <!-- 文本 -->
        <div v-else-if="q.type === 'text'" class="fake-input">
          {{ exam && Array.isArray(q.exam?.answer) && q.exam.answer.length ? `正确答案：${q.exam.answer.join(' / ')}` : q.props.placeholder || '请输入' }}
        </div>
        <div v-else-if="q.type === 'textarea'" class="fake-input fake-input--area">{{ q.props.placeholder || '请输入' }}</div>
        <div v-else-if="q.type === 'date'" class="fake-input fake-input--half">{{ q.props.withTime ? '选择日期时间' : '选择日期' }}</div>

        <!-- 评分 -->
        <div v-else-if="q.type === 'rating'" class="rating">
          <span v-if="q.props.lowLabel" class="rating__lbl">{{ q.props.lowLabel }}</span>
          <ElIcon v-for="i in Number(q.props.max) || 5" :key="i" class="rating__star"><Star /></ElIcon>
          <span v-if="q.props.highLabel" class="rating__lbl">{{ q.props.highLabel }}</span>
        </div>

        <!-- NPS -->
        <div v-else-if="q.type === 'nps'" class="nps">
          <div class="nps__cells">
            <span v-for="i in 11" :key="i" class="nps__cell">{{ i - 1 }}</span>
          </div>
          <div class="nps__labels">
            <span>{{ q.props.lowLabel }}</span>
            <span>{{ q.props.highLabel }}</span>
          </div>
        </div>

        <!-- 滑块 -->
        <div v-else-if="q.type === 'slider'" class="slider">
          <div class="slider__track"><div class="slider__thumb" /></div>
          <div class="slider__labels">
            <span>{{ q.props.min }}{{ q.props.unit }}</span>
            <span>{{ q.props.max }}{{ q.props.unit }}</span>
          </div>
        </div>

        <!-- 矩阵 -->
        <table v-else-if="q.type === 'matrix_radio' || q.type === 'matrix_checkbox'" class="matrix">
          <thead>
            <tr>
              <th></th>
              <th v-for="o in q.options" :key="o.id">{{ o.label }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in q.rows" :key="r.id">
              <td class="matrix__row">{{ r.label }}</td>
              <td v-for="o in q.options" :key="o.id">
                <span class="opts__mark" :class="q.type === 'matrix_radio' ? 'opts__mark--radio' : 'opts__mark--check'" />
              </td>
            </tr>
          </tbody>
        </table>

        <!-- 排序 -->
        <ul v-else-if="q.type === 'sort'" class="sort">
          <li v-for="(r, i) in q.rows" :key="r.id" class="sort__item">
            <span class="sort__idx">{{ i + 1 }}</span>
            <span class="flex-1">{{ r.label }}</span>
            <ElIcon class="sort__grip"><Rank /></ElIcon>
          </li>
        </ul>

        <!-- 文件 -->
        <div v-else-if="q.type === 'file'" class="file">
          <ElIcon class="file__icon"><Upload /></ElIcon>
          <span>点击上传（最多 {{ q.props.maxCount }} 个，单个 ≤ {{ q.props.maxSizeMb }}MB）</span>
        </div>

        <!-- 联系方式 -->
        <div v-else-if="q.type === 'contact'" class="contact">
          <div v-for="f in q.props.fields" :key="f" class="fake-input fake-input--half">{{ CONTACT_LABEL[f] ?? f }}</div>
        </div>

        <!-- 段落 -->
        <div v-else-if="q.type === 'section'" class="section">{{ q.props.content || '（在右侧填写说明内容）' }}</div>
      </div>

      <div v-if="hasLogic" class="qc__logic-badge">已设逻辑</div>
    </template>

    <!-- 工具条 -->
    <div class="qc__tools" @mousedown.stop>
      <ElTooltip content="上移"><button type="button" :disabled="isFirst" @click="emit('move', -1)"><ElIcon><ArrowUp /></ElIcon></button></ElTooltip>
      <ElTooltip content="下移"><button type="button" :disabled="isLast" @click="emit('move', 1)"><ElIcon><ArrowDown /></ElIcon></button></ElTooltip>
      <ElTooltip content="复制"><button type="button" @click="emit('duplicate')"><ElIcon><CopyDocument /></ElIcon></button></ElTooltip>
      <ElTooltip content="删除"><button type="button" class="is-danger" @click="emit('remove')"><ElIcon><Delete /></ElIcon></button></ElTooltip>
    </div>
  </div>
</template>

<style scoped lang="scss">
.qc {
  position: relative;
  padding: 14px 16px 14px 18px;
  border: 1px solid transparent;
  border-left: 3px solid transparent;
  border-radius: 12px;
  background: var(--el-bg-color);
  box-shadow: 0 1px 2px rgb(15 23 42 / 4%);
  cursor: pointer;
  transition: border-color 0.15s, box-shadow 0.15s;

  &:hover {
    border-color: var(--el-border-color);

    .qc__grip {
      opacity: 1;
    }
  }
  &.is-selected {
    border-color: var(--c);
    border-left-color: var(--c);
    box-shadow: 0 6px 24px rgb(15 23 42 / 8%);

    .qc__tools {
      opacity: 1;
      pointer-events: auto;
    }
  }
  &--section {
    background: var(--el-fill-color-lighter);
  }
  &--pagebreak {
    padding: 4px 16px;
    background: transparent;
    box-shadow: none;
  }
}
.qc__grip {
  position: absolute;
  top: 50%;
  left: -14px;
  display: flex;
  width: 22px;
  height: 28px;
  align-items: center;
  justify-content: center;
  border-radius: 6px;
  background: var(--el-bg-color);
  box-shadow: 0 1px 4px rgb(15 23 42 / 12%);
  color: var(--el-text-color-secondary);
  opacity: 0;
  transform: translateY(-50%);
  cursor: grab;
  transition: opacity 0.15s;
  z-index: 1;

  &:active {
    cursor: grabbing;
  }
}
.qc__head {
  display: flex;
  align-items: flex-start;
  gap: 4px;
  font-size: 15px;
  font-weight: 600;
  line-height: 1.5;
}
.qc__num {
  flex-shrink: 0;
  color: var(--el-text-color-secondary);
}
.qc__title {
  flex: 1;
  min-width: 40px;
  outline: none;
  border-radius: 4px;
  padding: 0 4px;
  margin: 0 -4px;

  &:focus {
    background: var(--el-fill-color-light);
  }
  &.is-empty::before {
    content: attr(data-placeholder);
    color: var(--el-text-color-placeholder);
    font-weight: 400;
  }
}
.qc__req {
  color: var(--el-color-danger);
}
.qc__score {
  flex-shrink: 0;
  margin-left: 6px;
  padding: 0 8px;
  border-radius: 999px;
  background: color-mix(in srgb, #f59e0b 14%, transparent);
  color: #b45309;
  font-size: 12px;
  font-weight: 600;
  line-height: 22px;

  &.is-warn {
    background: var(--el-fill-color);
    color: var(--el-text-color-secondary);
    font-weight: 400;
  }
}
.opts__item.is-correct {
  color: var(--el-color-success);
  .opts__mark {
    border-color: var(--el-color-success);
    background: var(--el-color-success);
  }
}
.opts__ok {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  font-size: 12px;
}
.judge {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  max-width: 360px;
}
.judge__tile {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  height: 40px;
  border: 1px solid var(--el-border-color);
  border-radius: 10px;

  &.is-correct {
    border-color: var(--el-color-success);
    background: var(--el-color-success-light-9);
    color: var(--el-color-success);
    font-weight: 600;
  }
}
.scale__dots {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 4px 6px;
  background: linear-gradient(var(--el-border-color), var(--el-border-color)) center / calc(100% - 24px) 2px no-repeat;
}
.scale__dot {
  width: calc(26px * var(--s));
  height: calc(26px * var(--s));
  border: 2px solid var(--el-border-color);
  border-radius: 50%;
  background: var(--el-bg-color);
}
.number {
  display: flex;
  align-items: center;
  gap: 8px;
}
.number__btn {
  display: flex;
  width: 32px;
  height: 32px;
  align-items: center;
  justify-content: center;
  border: 1px solid var(--el-border-color);
  border-radius: 8px;
  color: var(--el-text-color-secondary);
}
.number__val {
  min-width: 90px;
  padding: 6px 10px;
  border: 1px solid var(--el-border-color);
  border-radius: 8px;
  text-align: center;
  color: var(--el-text-color-placeholder);
}
.number__unit,
.number__range {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.blank__row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 7px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);
}
.blank__idx {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  background: color-mix(in srgb, var(--c) 12%, transparent);
  color: var(--c);
  font-size: 12px;
  line-height: 20px;
  text-align: center;
}
.blank__lbl {
  min-width: 70px;
}
.blank__line {
  flex: 1;
  color: var(--el-text-color-placeholder);
}
.sign {
  display: flex;
  height: 90px;
  align-items: center;
  justify-content: center;
  gap: 8px;
  border: 1px dashed var(--el-border-color);
  border-radius: 10px;
  background: repeating-linear-gradient(0deg, transparent 0 29px, var(--el-border-color-lighter) 29px 30px);
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.sign__icon {
  font-size: 20px;
}
.qc__desc {
  margin-top: 4px;
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
  white-space: pre-wrap;
}
.qc__body {
  margin-top: 10px;
  font-size: 13.5px;
  color: var(--el-text-color-regular);
}
.qc__logic-badge {
  position: absolute;
  top: 10px;
  right: 12px;
  padding: 1px 7px;
  border-radius: 999px;
  background: var(--el-color-warning-light-8);
  color: var(--el-color-warning-dark-2);
  font-size: 11px;
}
.qc__pagebreak {
  display: flex;
  align-items: center;
  gap: 10px;
  color: var(--el-text-color-placeholder);
  font-size: 12px;

  &::before,
  &::after {
    content: '';
    flex: 1;
    border-top: 1px dashed var(--el-border-color);
  }
}
.qc__tools {
  position: absolute;
  right: 10px;
  bottom: -14px;
  display: flex;
  gap: 2px;
  padding: 3px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
  box-shadow: 0 4px 14px rgb(15 23 42 / 10%);
  opacity: 0;
  pointer-events: none;
  transition: opacity 0.15s;
  z-index: 2;

  button {
    display: flex;
    width: 26px;
    height: 26px;
    align-items: center;
    justify-content: center;
    border: none;
    border-radius: 6px;
    background: transparent;
    color: var(--el-text-color-regular);
    cursor: pointer;

    &:hover:not(:disabled) {
      background: var(--el-fill-color);
      color: var(--c);
    }
    &.is-danger:hover:not(:disabled) {
      color: var(--el-color-danger);
    }
    &:disabled {
      opacity: 0.3;
      cursor: not-allowed;
    }
  }
}

/* 示意控件 */
.opts {
  margin: 0;
  padding: 0;
  list-style: none;
}
.opts__item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 5px 0;
}
.opts__mark {
  display: inline-block;
  width: 16px;
  height: 16px;
  flex-shrink: 0;
  border: 1.5px solid var(--el-border-color);
  background: var(--el-bg-color);

  &--radio {
    border-radius: 50%;
  }
  &--check {
    border-radius: 4px;
  }
}
.opts__input {
  flex: 1;
  max-width: 180px;
  border-bottom: 1px solid var(--el-border-color);
  color: var(--el-text-color-placeholder);
  font-size: 12.5px;
}
.fake-select,
.fake-input {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 34px;
  padding: 6px 10px;
  border: 1px solid var(--el-border-color);
  border-radius: 8px;
  background: var(--el-fill-color-blank);
  color: var(--el-text-color-placeholder);
}
.fake-input--area {
  min-height: 72px;
  align-items: flex-start;
}
.fake-input--half {
  max-width: 260px;
}
.rating {
  display: flex;
  align-items: center;
  gap: 6px;
}
.rating__star {
  font-size: 24px;
  color: var(--el-border-color);
}
.rating__lbl {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.nps__cells {
  display: flex;
  gap: 4px;
}
.nps__cell {
  flex: 1;
  padding: 6px 0;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  text-align: center;
  font-size: 12.5px;
}
.nps__labels,
.slider__labels {
  display: flex;
  justify-content: space-between;
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.slider__track {
  position: relative;
  height: 6px;
  margin: 10px 8px 6px;
  border-radius: 999px;
  background: var(--el-fill-color-dark);
}
.slider__thumb {
  position: absolute;
  top: -6px;
  left: 30%;
  width: 18px;
  height: 18px;
  border: 2px solid var(--c);
  border-radius: 50%;
  background: #fff;
}
.matrix {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;

  th,
  td {
    padding: 6px 4px;
    text-align: center;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }
  th {
    font-weight: 500;
    color: var(--el-text-color-secondary);
  }
}
.matrix__row {
  text-align: left !important;
}
.sort {
  margin: 0;
  padding: 0;
  list-style: none;
}
.sort__item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 7px 10px;
  margin-bottom: 6px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}
.sort__idx {
  width: 20px;
  height: 20px;
  border-radius: 50%;
  background: var(--el-fill-color);
  font-size: 12px;
  line-height: 20px;
  text-align: center;
}
.sort__grip {
  color: var(--el-text-color-placeholder);
}
.file {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 16px;
  border: 1px dashed var(--el-border-color);
  border-radius: 10px;
  color: var(--el-text-color-secondary);
  font-size: 12.5px;
}
.file__icon {
  font-size: 20px;
}
.contact {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}
.section {
  white-space: pre-wrap;
  line-height: 1.7;
  color: var(--el-text-color-regular);
}
</style>
