<script setup lang="ts">
import { computed, ref } from 'vue';
import { useMediaQuery } from '@vueuse/core';
import { ElMessage, ElMessageBox } from 'element-plus';
import { type CounterMeta, type CounterRule, deleteCounterRule, disableCounterRule, fetchCounterRules } from '@/service/api/counters';
import { counterRuleSentence, isHiddenRule } from './counter-form';
import './counter.scss';

defineOptions({ name: 'DocgenCounterSection' });

/** 「自动化」列表下半部分：这张表单的自动加减规则 */
const props = defineProps<{ systemId: number; columnId: number; columnName: string; meta: CounterMeta }>();

const emit = defineEmits<{
  edit: [rule: CounterRule];
  /** 试算、确认从哪个数开始，再启用 */
  enable: [rule: CounterRule];
  ledger: [rule: CounterRule];
}>();

const rules = ref<CounterRule[]>([]);
const loading = ref(false);
const loaded = ref(false);
const error = ref('');
const busyId = ref(0);
const narrow = useMediaQuery('(max-width: 760px)');
const reviews = computed(() => rules.value.filter((r) => r.review_count > 0));

const STATUS: Record<CounterRule['status'], { text: string; tone: string }> = {
  draft: { text: '未启用', tone: 'draft' },
  enabled: { text: '已启用', tone: 'enabled' },
  disabled: { text: '已停用', tone: 'disabled' },
  broken: { text: '要修', tone: 'bad' },
};

const messageOf = (e: unknown) => (e instanceof Error && e.message ? e.message : '操作没有成功，请稍后再试');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    rules.value = (await fetchCounterRules(props.systemId, props.columnId)).items;
    loaded.value = true;
  } catch (e) {
    error.value = messageOf(e);
  } finally {
    loading.value = false;
  }
}
load();

async function confirmed(text: string, title: string, ok: string): Promise<boolean> {
  try {
    await ElMessageBox.confirm(text, title, { type: 'warning', confirmButtonText: ok, cancelButtonText: '取消' });
    return true;
  } catch {
    return false;
  }
}

async function run(rule: CounterRule, work: () => Promise<unknown>, done: string) {
  if (busyId.value) return;
  busyId.value = rule.id;
  try {
    await work();
    ElMessage.success(done);
    await load();
  } catch (e) {
    ElMessageBox.alert(messageOf(e), '没有成功', { confirmButtonText: '知道了' }).catch(() => undefined);
  } finally {
    busyId.value = 0;
  }
}

async function disable(rule: CounterRule) {
  const ok = await confirmed('停用后，新提交的单子不再加减，目标表会少算。以前算过的单子以后改、删，仍会按原来的规则退回来。停用后会给企业主和超级管理员发一条站内信。', `停用「${rule.name}」？`, '停用');
  if (ok) run(rule, () => disableCounterRule(rule.id), '已停用');
}

async function remove(rule: CounterRule) {
  if (await confirmed('这条规则还没有加减过任何数，删掉没有影响。', `删除「${rule.name}」？`, '删除')) run(rule, () => deleteCounterRule(rule.id), '已删除');
}

defineExpose({ reload: load });
</script>

<template>
  <section v-loading="loading" class="dc-section" aria-label="自动加减">
    <div class="dc-section__head">
      <h3 class="dg-step__title">自动加减</h3>
      <p class="dg-hint">「{{ columnName }}」提交后，另一张表里的数跟着变；单子改了补差额，删了退回。</p>
    </div>
    <ElAlert v-if="meta.mode === 'pause'" type="warning" show-icon :closable="false" class="dg-block" title="自动加减暂停中" description="有启用规则的表单暂时不能提交，恢复后照常。请联系平台管理员。" />
    <ElAlert v-if="meta.is_flow" type="info" show-icon :closable="false" class="dg-block" title="流程表单暂不支持自动加减，后续开放" description="因为单子还在审批、被退回、被撤回时，数该怎么算还要做好。现在可以先在普通表单上用。" />
    <ElAlert v-if="reviews.length" type="error" show-icon :closable="false" class="dg-block" title="有单子「待核对」，先处理它们">
      保存中途断过，系统拿不准该算多少，先把数占住了，不会多发。
      <template v-for="r in reviews" :key="r.id">
        <span v-if="isHiddenRule(r)">「{{ r.name }}」有 {{ r.review_count }} 张，请能搭建两边表单的管理员处理。</span>
        <ElButton v-else link type="primary" @click="emit('ledger', r)">「{{ r.name }}」有 {{ r.review_count }} 张，去处理</ElButton>
      </template>
    </ElAlert>
    <ElAlert v-if="error" type="error" show-icon :closable="false" class="dg-block" :title="error">
      <ElButton link type="primary" @click="load">重新加载</ElButton>
    </ElAlert>
    <ul v-else-if="rules.length" class="dg-cards dc-cards">
      <li v-for="rule in rules" :key="rule.id" class="dg-cards__item" :class="{ 'is-narrow': narrow }">
        <div class="dg-cards__head">
          <strong>{{ rule.name }}</strong>
          <span class="dg-tag" :class="`dg-tag--${STATUS[rule.status].tone}`">{{ STATUS[rule.status].text }}</span>
        </div>
        <p>{{ counterRuleSentence(rule, columnName, meta) }}</p>
        <p v-if="rule.status === 'broken'" class="dg-warn-text">{{ rule.broken_reason || '规则用到的表单或字段变了' }}。修好并重新启用之前，「{{ columnName }}」不能提交。</p>
        <p v-if="isHiddenRule(rule)" class="dg-hint">这条规则改的是你看不到的表，要由能搭建两边表单的管理员来改{{ rule.status === 'enabled' || rule.status === 'broken' ? '；你可以停用它' : '、来启用' }}。</p>
        <div class="dg-cards__ops">
          <ElButton v-if="!isHiddenRule(rule)" link type="primary" @click="emit('edit', rule)">编辑</ElButton>
          <ElButton v-if="rule.status !== 'enabled' && !isHiddenRule(rule)" link type="primary" :disabled="meta.is_flow" @click="emit('enable', rule)">试算并启用</ElButton>
          <ElButton v-if="rule.status === 'enabled' || rule.status === 'broken'" link type="primary" :loading="busyId === rule.id" @click="disable(rule)">停用</ElButton>
          <ElButton v-if="!isHiddenRule(rule)" link type="primary" @click="emit('ledger', rule)">加减记录</ElButton>
          <span v-if="rule.review_count" class="dg-tag dg-tag--bad dg-tag--count">{{ rule.review_count }} 张待核对</span>
          <ElButton v-if="rule.can_delete" link type="danger" :loading="busyId === rule.id" @click="remove(rule)">删除</ElButton>
        </div>
      </li>
    </ul>
    <p v-else-if="loaded && !meta.is_flow" class="dg-empty-line">还没有自动加减规则。比如：一张单子提交后，另一张表里对应那一条的数量自动减少。</p>
  </section>
</template>
