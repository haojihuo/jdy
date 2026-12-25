<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  DocgenError,
  type DocgenRetryConfirm,
  type DocgenRule,
  type DocgenTrigger,
  type DocgenTriggerList,
  fetchDocgenTriggers,
  retryDocgenTrigger,
  retryFailedDocgenTriggers,
} from '@/service/api/docgen';
import DocgenRecordViewDialog from './record-view-dialog.vue';
import './docgen.scss';

defineOptions({ name: 'DocgenTriggersPanel' });

/**
 * 一条规则的「执行记录」：哪张单据触发的、结果怎样、没成功是为什么；没成功的可以重试，来源单据和生成出来的单据都能点开看。
 */
const props = defineProps<{
  rule: DocgenRule;
  columnName: string;
  /** 要定位到的那一次（失败提醒点进来的）；0 = 不定位 */
  focusId?: number;
  /** 后端支持一次重试全部没成功的 */
  canRetryAll?: boolean;
}>();

const data = ref<DocgenTriggerList | null>(null);
const loading = ref(false);
const loadingMore = ref(false);
const error = ref('');
const onlyFailed = ref(false);
const retrying = ref(0);
const retryingAll = ref(false);
const root = ref<HTMLElement | null>(null);
const located = ref(false);
/** 现在列的是从要看的那一次往前，不是最新的 */
const fromFocus = ref(false);
const viewer = reactive({ visible: false, systemId: 0, columnId: 0, definitionId: 0, recordId: '', title: '' });
let pollTimer: ReturnType<typeof setTimeout> | null = null;
let pollsLeft = 0;
let seq = 0;

const isSubmitted = computed(() => props.rule.config.auto?.on === 'submitted');
const generates = computed(() => props.rule.config.generate?.enabled !== false);
const targetName = computed(() => props.rule.target_name || '目标表单');

const STATUS_TEXT: Record<DocgenTrigger['status'], { text: string; tone: string }> = {
  pending: { text: '等处理', tone: 'new' },
  queued: { text: '正在处理', tone: 'running' },
  done: { text: '成功', tone: 'done' },
  skipped: { text: '不用执行', tone: 'disabled' },
  failed: { text: '没成功', tone: 'bad' },
};

function statusOf(t: DocgenTrigger): { text: string; tone: string } {
  if (t.status === 'pending' && t.stage === 'generate') return { text: '等待生成', tone: 'new' };
  if ((t.status === 'pending' || t.status === 'queued') && t.stage === 'notify') return { text: '正在发通知', tone: 'running' };
  // 单据生成了、但通知有人没收到：不能只显示「成功」
  if (t.status === 'done' && t.notify?.status === 'failed') return { text: '部分成功', tone: 'warn' };
  return STATUS_TEXT[t.status];
}

function eventText(t: DocgenTrigger): string {
  if (t.kind === 'submitted' || t.flow_status === 'submitted') {
    if (t.source === 'share') return '分享链接提交';
    if (t.source === 'docgen') return '别的规则生成';
    return '提交';
  }
  return t.flow_status === 'rejected' ? '流程被拒绝' : '流程通过';
}

function notifyText(t: DocgenTrigger): string {
  const n = t.notify;
  if (!n) return '';
  const base = { sent: `已通知 ${n.count} 人`, failed: '通知没有发成', pending: '通知还没发', skipped: '没有发通知' }[n.status];
  return n.note && n.note !== t.reason ? `${base}：${n.note}` : base;
}

function messageOf(e: unknown): string {
  return e instanceof Error && e.message ? e.message : '操作没有成功，请稍后再试';
}

function stopPolling() {
  if (pollTimer) clearTimeout(pollTimer);
  pollTimer = null;
  pollsLeft = 0;
}

onBeforeUnmount(stopPolling);

async function load(quiet = false) {
  seq += 1;
  const mine = seq;
  if (!quiet) loading.value = true;
  error.value = '';
  try {
    const res = await fetchDocgenTriggers(props.rule.id, { onlyFailed: onlyFailed.value, ...(quiet && fromFocus.value && props.focusId ? { beforeId: props.focusId + 1 } : {}) });
    if (mine !== seq) return;
    data.value = res;
    if (props.focusId && !located.value) await locate(props.focusId);
    // 还有在排队、在处理的：隔几秒自己再看一眼，最多看十来次
    if (pollTimer) clearTimeout(pollTimer);
    pollTimer = null;
    if (res.items.some((t) => t.status === 'pending' || t.status === 'queued') && pollsLeft > 0) {
      pollsLeft -= 1;
      pollTimer = setTimeout(() => load(true), 3000);
    }
  } catch (e) {
    if (mine === seq && !quiet) {
      data.value = null;
      error.value = messageOf(e);
    }
  } finally {
    if (mine === seq) loading.value = false;
  }
}

/** 找到要看的那一次：不在最新的一页里，就从它那一条往前取 */
async function locate(id: number) {
  located.value = true;
  if (!data.value?.items.some((t) => t.id === id)) {
    const older = await fetchDocgenTriggers(props.rule.id, { beforeId: id + 1 }).catch(() => null);
    if (older?.items[0]?.id !== id) {
      ElMessage.warning('提醒里说的那一次已经找不到了，下面是最近的记录');
      return;
    }
    data.value = older;
    fromFocus.value = true;
  }
  await nextTick();
  root.value?.querySelector('.is-focus')?.scrollIntoView({ block: 'center' });
}

function reload() {
  fromFocus.value = false;
  pollsLeft = 12;
  return load();
}

async function loadMore() {
  const before = data.value?.next_before_id;
  if (!before || loadingMore.value) return;
  loadingMore.value = true;
  // 接着往前翻时不再自动刷新：刷新会把翻出来的收回去
  stopPolling();
  const mine = seq;
  try {
    const res = await fetchDocgenTriggers(props.rule.id, { onlyFailed: onlyFailed.value, beforeId: before });
    if (mine === seq && data.value) data.value = { ...res, items: [...data.value.items, ...res.items] };
  } catch (e) {
    ElMessage.error(messageOf(e));
  } finally {
    loadingMore.value = false;
  }
}

watch(
  () => props.rule.id,
  () => {
    stopPolling();
    data.value = null;
    onlyFailed.value = false;
    reload();
  },
  { immediate: true },
);

function view(side: 'source' | 'target', recordId: string, title: string) {
  const rule = data.value?.rule;
  if (!rule) return;
  Object.assign(viewer, {
    systemId: side === 'source' ? rule.source_system_id : rule.target_system_id,
    columnId: side === 'source' ? rule.source_column_id : rule.target_column_id,
    definitionId: side === 'source' ? rule.source_definition_id : rule.target_definition_id,
    recordId,
    title,
    visible: true,
  });
}

const agree = (text: string, title: string, yes: string) =>
  ElMessageBox.confirm(text, title, { type: 'warning', confirmButtonText: yes, cancelButtonText: '取消' }).then(
    () => true,
    () => false,
  );

/** 有的行生成过、后来又改了内容：再生成会多出单据，后端先不放行，问过再带上确认重发 */
async function sendRetry(id: number, confirm: DocgenRetryConfirm): Promise<boolean> {
  try {
    await retryDocgenTrigger(id, confirm);
    return true;
  } catch (e) {
    if (!(e instanceof DocgenError) || e.code !== 'DOCGEN_ROW_CHANGED' || confirm.confirm_row_changed) throw e;
    if (!(await agree(e.message, '有的行已经生成过，还要重试吗？', '仍要重试'))) return false;
    return sendRetry(id, { ...confirm, confirm_row_changed: true });
  }
}

async function retryAll() {
  if (retryingAll.value) return;
  retryingAll.value = true;
  try {
    const { message } = await retryFailedDocgenTriggers(props.rule.id);
    ElMessage({ type: 'info', message, duration: 8000, showClose: true });
  } catch (e) {
    ElMessage.error(messageOf(e));
  } finally {
    await reload();
    retryingAll.value = false;
  }
}

async function retry(t: DocgenTrigger) {
  if (retrying.value) return;
  const confirm: DocgenRetryConfirm = {};
  if (t.needs_confirm) {
    const text = `上一次生成中途中断，单据是否已经建出来不确定。请先到「${targetName.value}」里确认没有这张单据，再重新生成；如果其实已经建出来了，重新生成会多出一张。`;
    if (!(await agree(text, '确认没有生成，再重试？', '我已确认没有生成，重新生成'))) return;
    confirm.confirm_not_created = true;
  }
  retrying.value = t.id;
  try {
    if (!(await sendRetry(t.id, confirm))) return;
    ElMessage.success('已重新排队，几秒钟后出结果');
    pollsLeft = 12;
  } catch (e) {
    ElMessage.error(messageOf(e));
  } finally {
    await load(true);
    retrying.value = 0;
  }
}

defineExpose({ reload, loading });
</script>

<template>
  <div ref="root" v-loading="loading" class="dg-triggers">
    <div class="dg-rules__head">
      <p class="dg-hint">
        「{{ columnName }}」里的单据每{{ isSubmitted ? '提交一张' : '走完一次流转' }}，这里记一行：做了没有、没做是为什么。没成功的先按「说明」把原因处理掉（比如改规则、给成员补权限），再点「重试」；重试按规则现在的设置重新判断。
        <template v-if="rule.auto_since">从 {{ rule.auto_since }} 起算，更早的不补。</template>
      </p>
      <span class="dg-triggers__tools">
        <ElCheckbox v-model="onlyFailed" @change="reload()">只看没成功的</ElCheckbox>
        <ElButton v-if="canRetryAll && (data?.failed_count ?? 0) > 0" :loading="retryingAll" @click="retryAll">全部重试</ElButton>
      </span>
    </div>
    <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="dg-block">
      <ElButton link type="primary" @click="reload">重新加载</ElButton>
    </ElAlert>
    <template v-else-if="data?.items.length">
      <p v-if="fromFocus" class="dg-field-note">
        这里从提醒里说的那一次开始往前列。<ElButton link type="primary" @click="reload()">看最新的</ElButton>
      </p>
      <div class="dg-runlist" role="table" aria-label="执行记录">
        <div class="dg-runlist__row dg-runlist__row--head" role="row">
          <span role="columnheader">来源单据</span>
          <span role="columnheader">怎么触发的</span>
          <span role="columnheader">结果</span>
          <span role="columnheader">说明</span>
          <span role="columnheader">操作</span>
        </div>
        <div v-for="t in data.items" :key="t.id" class="dg-runlist__row" :class="{ 'is-focus': t.id === focusId }" role="row">
          <span role="cell" class="dg-runlist__source">
            <ElButton link type="primary" @click="view('source', t.record_id, `${columnName} · ${t.record_title || '来源单据'}`)">{{ t.record_title || '查看单据' }}</ElButton>
          </span>
          <span role="cell" class="dg-runlist__when">
            {{ eventText(t) }}<br /><span class="dg-runlist__time">{{ t.ended_at || t.updated_at }}</span>
          </span>
          <span role="cell">
            <span class="dg-tag" :class="`dg-tag--${statusOf(t).tone}`">{{ statusOf(t).text }}</span>
          </span>
          <span role="cell" class="dg-runlist__note">
            <span v-if="t.reason" class="dg-reason" :class="{ 'dg-reason--bad': t.status === 'failed' }">{{ t.reason }}</span>
            <span v-if="generates && t.targets.length" class="dg-runlist__targets">
              <ElButton v-for="(id, i) in t.targets" :key="id" link type="primary" @click="view('target', id, targetName)">
                {{ t.targets.length > 1 ? `生成的单据 ${i + 1}` : '查看生成的单据' }}
              </ElButton>
            </span>
            <span v-if="notifyText(t)" class="dg-reason" :class="{ 'dg-reason--bad': t.notify?.status === 'failed' }">{{ notifyText(t) }}</span>
            <span v-if="!t.reason && !t.targets.length && !notifyText(t)" class="dg-muted">—</span>
          </span>
          <span role="cell" class="dg-runlist__op">
            <ElButton v-if="t.can_retry" link type="primary" :loading="retrying === t.id" @click="retry(t)">重试</ElButton>
            <span v-else class="dg-muted">—</span>
          </span>
        </div>
      </div>
      <div v-if="data.next_before_id" class="dg-runlist__more">
        <ElButton link type="primary" :loading="loadingMore" @click="loadMore">看更早的</ElButton>
      </div>
    </template>
    <ElEmpty v-else-if="!loading" :image-size="88" :description="onlyFailed ? '没有等处理的' : '还没有执行过'">
      <p v-if="!onlyFailed" class="dg-hint dg-hint--center">
        <template v-if="rule.status !== 'enabled'">这条规则没有启用，启用以后才会执行。</template>
        <template v-else>
          「{{ columnName }}」{{ isSubmitted ? '有人提交' : `的流程${rule.config.auto?.on === 'rejected' ? '被拒绝' : '通过'}` }}时，这里会记一行，一般几秒钟内出现。
        </template>
      </p>
    </ElEmpty>

    <DocgenRecordViewDialog
      v-if="viewer.recordId"
      v-model:visible="viewer.visible"
      :system-id="viewer.systemId"
      :column-id="viewer.columnId"
      :definition-id="viewer.definitionId"
      :record-id="viewer.recordId"
      :title="viewer.title"
    />
  </div>
</template>
