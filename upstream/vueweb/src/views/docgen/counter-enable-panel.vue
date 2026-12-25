<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  CounterError,
  type CounterMeta,
  type CounterOpeningItem,
  type CounterRule,
  type CounterTrialItem,
  enableCounterRule,
  previewCounterOpening,
  trialCounterRule,
} from '@/service/api/counters';
import { counterRuleSentence } from './counter-form';
import { deltaText, isPlainNumber, numText } from './counter-text';
import { useRecordPicker } from './use-record-picker';
import './counter.scss';

defineOptions({ name: 'DocgenCounterEnablePanel' });

/** 启用前两件事：拿真实单子试算（不改任何数），确认每一条从哪个数开始 */
const props = defineProps<{ rule: CounterRule; meta: CounterMeta; columnName: string }>();
const emit = defineEmits<{ enabled: [] }>();

const { records, loading: listLoading, error: listError, listed, search, start } = useRecordPicker(props.rule.system_id, props.rule.column_id);
const picked = ref('');
const running = ref(false);
const trialError = ref('');
const trial = ref<{ message: string; items: CounterTrialItem[] } | null>(null);
let trialSeq = 0;

const opening = ref<'current' | 'given'>('current');
const items = ref<CounterOpeningItem[]>([]);
const total = ref(0);
const openingLoading = ref(false);
const openingError = ref('');
const values = ref<Record<string, string>>({});
const errors = ref<string[]>([]);
const enabling = ref(false);

const keyOf = (i: CounterOpeningItem) => `${i.record_id}:${i.field}`;
const blanks = computed(() => items.value.filter((i) => i.now === null || i.now === '').length);
const partial = computed(() => total.value > items.value.length);
const messageOf = (e: unknown) => (e instanceof Error && e.message ? e.message : '操作没有成功，请稍后再试');

async function run() {
  if (!picked.value) return;
  trialSeq += 1;
  const mine = trialSeq;
  running.value = true;
  trialError.value = '';
  trial.value = null;
  try {
    const res = await trialCounterRule(props.rule.id, picked.value);
    if (mine === trialSeq) trial.value = res;
  } catch (e) {
    if (mine === trialSeq) trialError.value = messageOf(e);
  } finally {
    if (mine === trialSeq) running.value = false;
  }
}

async function loadOpening() {
  openingLoading.value = true;
  openingError.value = '';
  try {
    const res = await previewCounterOpening(props.rule.id);
    items.value = res.items;
    total.value = res.total;
    values.value = Object.fromEntries(res.items.map((i) => [keyOf(i), numText(i.now) || '0']));
  } catch (e) {
    openingError.value = messageOf(e);
  } finally {
    openingLoading.value = false;
  }
}

start();
loadOpening();

async function enable() {
  if (enabling.value || openingError.value) return;
  errors.value = [];
  if (opening.value === 'given') {
    const bad = items.value.filter((i) => !isPlainNumber(values.value[keyOf(i)] ?? ''));
    if (bad.length) {
      errors.value = [`有 ${bad.length} 条没有填对数字：${bad.slice(0, 3).map((i) => i.title).join('、')}`];
      return;
    }
  }
  try {
    await ElMessageBox.confirm(`从启用这一刻起，新提交的单子开始加减。以前已经提交的单子不补，以后改、删也不影响。启用后：这个数不能再手工填；「${props.columnName}」不能导入，外面的人通过分享链接填的也提交不了。`, `启用「${props.rule.name}」？`, {
      type: 'warning',
      confirmButtonText: '启用',
      cancelButtonText: '再看看',
    });
  } catch {
    return;
  }
  enabling.value = true;
  try {
    await enableCounterRule(
      props.rule.id,
      opening.value === 'current'
        ? { opening: 'current' }
        : { opening: 'given', values: items.value.map((i) => ({ record_id: i.record_id, field: i.field, value: values.value[keyOf(i)].trim() })) },
    );
    ElMessage.success('已启用，从现在起自动加减');
    emit('enabled');
  } catch (e) {
    errors.value = e instanceof CounterError && e.details.length ? e.details : [messageOf(e)];
  } finally {
    enabling.value = false;
  }
}

defineExpose({ enable, enabling });
</script>

<template>
  <div class="dc-enable">
    <p class="dg-recap">{{ counterRuleSentence(rule, columnName, meta) }}</p>
    <ElAlert v-if="errors.length" type="error" show-icon :closable="false" class="dg-block" title="没有启用">
      <ul class="dg-list">
        <li v-for="(m, i) in errors" :key="i">{{ m }}</li>
      </ul>
    </ElAlert>

    <h3 class="dg-step__title">1. 拿一张真实的单子试算（可以跳过）</h3>
    <p class="dg-step__hint">只是试算，什么数都不会改。</p>
    <div class="dg-trial__pick">
      <ElSelect
        v-model="picked"
        filterable
        remote
        remote-show-suffix
        :remote-method="search"
        :loading="listLoading"
        placeholder="选一张已经提交的单子，可以输关键词找"
        no-data-text="没有找到单子"
        class="dg-trial__select"
        aria-label="拿哪张单子试算"
        @change="run"
      >
        <ElOption v-for="r in records" :key="r.id" :value="r.id" :label="r.title">
          <span class="dg-trial__option">{{ r.title }}</span>
          <span class="dg-option-note">{{ r.time }}</span>
        </ElOption>
      </ElSelect>
    </div>
    <ElAlert v-if="listError" type="error" show-icon :closable="false" class="dg-block" :title="listError">
      <ElButton link type="primary" @click="start">重新加载</ElButton>
    </ElAlert>
    <p v-else-if="listed && !listLoading && !records.length && !picked" class="dg-empty-line">还没有提交过的单子，可以先跳过试算。</p>
    <ElAlert v-if="trialError" type="error" show-icon :closable="false" class="dg-block" :title="trialError" />
    <div v-loading="running" aria-live="polite">
      <template v-if="trial">
        <p v-if="!trial.items.length" class="dg-empty-line">{{ trial.message || '这张单子不会引起加减。' }}</p>
        <ul v-else class="dc-calc">
          <li v-for="(t, i) in trial.items" :key="i" :class="{ 'is-bad': !t.ok }">
            <span>「{{ t.target_title }}」的「{{ t.field_label }}」</span>
            <span class="dc-calc__nums">{{ numText(t.now) }} <b>{{ deltaText(t.delta) }}</b> → {{ numText(t.after) }}</span>
            <span v-if="t.message" class="dg-warn-text">{{ t.message }}</span>
          </li>
        </ul>
      </template>
    </div>

    <h3 class="dg-step__title dc-enable__next">2. 从哪个数开始算</h3>
    <ElAlert v-if="openingError" type="error" show-icon :closable="false" class="dg-block" :title="openingError">
      <ElButton link type="primary" @click="loadOpening">重新加载</ElButton>
    </ElAlert>
    <div v-else v-loading="openingLoading">
      <ElRadioGroup v-model="opening" class="dg-choices">
        <ElRadio value="current" border class="dg-choice" :class="{ 'is-on': opening === 'current' }">
          <span class="dg-choice__title">就用表里现在的数</span>
          <span class="dg-choice__note">共 {{ total }} 条<template v-if="blanks">，其中 {{ blanks }} 条是空的，按 0 开始</template></span>
        </ElRadio>
        <ElRadio value="given" border class="dg-choice" :disabled="partial" :class="{ 'is-on': opening === 'given' }">
          <span class="dg-choice__title">我重新填一遍</span>
          <span class="dg-choice__note">{{ partial ? '条数太多，这里填不了。请先在那张表里改好，再用现在的数' : '刚盘点过、和表里的数对不上时用' }}</span>
        </ElRadio>
      </ElRadioGroup>
      <ul v-if="items.length" class="dc-opening">
        <li v-for="i in items" :key="keyOf(i)">
          <span class="dc-opening__name">{{ i.title }} · {{ i.field_label }}</span>
          <ElInput v-if="opening === 'given'" v-model="values[keyOf(i)]" inputmode="decimal" :aria-label="`${i.title}的起始数`" class="dc-opening__input" />
          <span v-else>{{ numText(i.now) || '空（按 0）' }}</span>
        </li>
      </ul>
      <p v-if="partial" class="dg-field-note">这里只列出前 {{ items.length }} 条。</p>
    </div>
  </div>
</template>
