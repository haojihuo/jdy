<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type DocgenRule,
  type DocgenWriteback,
  type DocgenWritebackList,
  type DocgenWritebackOn,
  fetchDocgenWritebacks,
  retryDocgenWriteback,
} from '@/service/api/docgen';
import DocgenRecordViewDialog from './record-view-dialog.vue';
import './docgen.scss';

defineOptions({ name: 'DocgenWritebacksPanel' });

/**
 * 一条规则「最近的回写」：这条规则生成的单据每生成出来、流程通过或被拒绝一次，往上游单据上写了什么、没写是为什么；
 * 没成功的可以重试。放在「自动化」对话框里，和「执行记录」是同一个样子。
 */
const props = defineProps<{
  rule: DocgenRule;
}>();

const data = ref<DocgenWritebackList | null>(null);
const loading = ref(false);
const error = ref('');
const onlyFailed = ref(false);
const retrying = ref(0);
const viewer = reactive({ visible: false, systemId: 0, columnId: 0, definitionId: 0, recordId: '', title: '' });
let pollTimer: ReturnType<typeof setTimeout> | null = null;
let pollsLeft = 0;

const EVENT_TEXT: Record<DocgenWritebackOn, string> = {
  generated: '单据生成出来',
  approved: '流程通过',
  rejected: '流程被拒绝',
};

const STATUS_TEXT: Record<DocgenWriteback['status'], { text: string; tone: string }> = {
  pending: { text: '等处理', tone: 'new' },
  done: { text: '已写', tone: 'done' },
  skipped: { text: '不用写', tone: 'disabled' },
  failed: { text: '没成功', tone: 'bad' },
};

/** 处理完了但一个字段都没写（要取的内容是空的、被更新的事件写过了）：不说「已写」 */
function statusOf(w: DocgenWriteback): { text: string; tone: string } {
  // 内容隐去的那几条，写了什么是看不到，不是没写
  if (!w.hidden && w.status === 'done' && !w.written.some((x) => Object.keys(x.set ?? {}).length > 0)) {
    return { text: '没有写', tone: 'disabled' };
  }
  return STATUS_TEXT[w.status];
}

const targetName = computed(() => props.rule.target_name || '目标表单');

/** 规则里现在配的回写，一句话一条 */
const configured = computed(() =>
  (data.value?.writebacks ?? []).map((w) => {
    let where = '来源单据';
    if (w.to === 'ancestor') {
      const name = w.to_name ? `「${w.to_name}」` : '另一张表单';
      where = `往上找到的${name}${w.reach === 'all' ? '（全部）' : '（最近的一张）'}`;
    }
    return `${EVENT_TEXT[w.on]}时，写${where}的 ${w.fields} 个字段`;
  }),
);

const hasFlowEvents = computed(() => (data.value?.writebacks ?? []).some((w) => w.on !== 'generated'));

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
  const ruleId = props.rule.id;
  if (!quiet) loading.value = true;
  error.value = '';
  try {
    const res = await fetchDocgenWritebacks(ruleId, onlyFailed.value);
    if (props.rule.id !== ruleId) return;
    data.value = res;
    // 还有等处理的：隔几秒自己再看一眼，最多看十来次
    if (pollTimer) clearTimeout(pollTimer);
    pollTimer = null;
    if (res.items.some((w) => w.status === 'pending') && pollsLeft > 0) {
      pollsLeft -= 1;
      pollTimer = setTimeout(() => load(true), 3000);
    }
  } catch (e) {
    if (!quiet) {
      data.value = null;
      error.value = messageOf(e);
    }
  } finally {
    loading.value = false;
  }
}

function reload() {
  pollsLeft = 12;
  return load();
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

/** 「写了什么」：字段名称 = 写成的值；几张上游单据写的一样时合成一句 */
function writtenText(w: DocgenWriteback): string {
  const lines = w.written.map((x) => {
    const fields = Object.entries(x.set ?? {}).map(([code, value]) => `${x.labels?.[code] ?? code} = ${String(value)}`);
    if (!fields.length) return x.note ?? '';
    return x.note ? `${fields.join('，')}（${x.note}）` : fields.join('，');
  });
  const distinct = [...new Set(lines.filter(Boolean))];
  if (!distinct.length) return '';
  if (distinct.length === 1) return w.written.length > 1 ? `${w.written.length} 张上游单据：${distinct[0]}` : distinct[0];
  return distinct.join('；');
}

function viewRecord(w: DocgenWriteback) {
  const rule = data.value?.rule;
  if (!rule) return;
  Object.assign(viewer, {
    systemId: rule.target_system_id,
    columnId: rule.target_column_id,
    definitionId: rule.target_definition_id,
    recordId: w.record_id,
    title: `${targetName.value} · ${w.record_title || '单据'}`,
    visible: true,
  });
}

async function retry(w: DocgenWriteback) {
  if (retrying.value) return;
  retrying.value = w.id;
  try {
    await retryDocgenWriteback(w.id);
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
  <div v-loading="loading" class="dg-triggers">
    <div class="dg-rules__head">
      <p class="dg-hint">
        这条规则生成的「{{ targetName }}」每生成出来、流程通过或被拒绝一次，这里记一行：往上游单据上写了什么、没写是为什么。没成功的先按「说明」把原因处理掉（比如把被写的字段改回只读、重新保存规则），再点「重试」；重试按规则现在的设置重新做，已经被更新的事件写过的字段不会被盖回去。
        <template v-if="configured.length">现在配了 {{ configured.length }} 条回写：{{ configured.join('；') }}。</template>
        <template v-if="hasFlowEvents && rule.writeback_since">流程通过 / 被拒绝时的回写从 {{ rule.writeback_since }} 起算，这之前结束的流程不补。</template>
      </p>
      <ElCheckbox v-model="onlyFailed" @change="load()">只看没成功的</ElCheckbox>
    </div>
    <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="dg-block" />
    <ElTable v-else-if="data?.items.length" :data="data.items" class="dg-table" row-key="id" max-height="460">
      <ElTableColumn :label="`触发的${targetName}`" min-width="150" show-overflow-tooltip>
        <template #default="{ row }">
          <span v-if="row.hidden" class="dg-muted">（无权查看）</span>
          <ElButton v-else link type="primary" @click="viewRecord(row)">{{ row.record_title || '查看单据' }}</ElButton>
        </template>
      </ElTableColumn>
      <ElTableColumn label="时机" width="112">
        <template #default="{ row }">{{ EVENT_TEXT[row.event as DocgenWritebackOn] }}</template>
      </ElTableColumn>
      <ElTableColumn label="发生时间" width="164" prop="event_at" />
      <ElTableColumn label="结果" width="96">
        <template #default="{ row }">
          <span class="dg-tag" :class="`dg-tag--${statusOf(row).tone}`">{{ statusOf(row).text }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="说明" min-width="300">
        <template #default="{ row }">
          <span v-if="row.reason" :class="row.status === 'failed' ? 'dg-reason dg-reason--bad' : 'dg-reason'">{{ row.reason }}</span>
          <span v-else-if="writtenText(row)" class="dg-reason">{{ writtenText(row) }}</span>
          <span v-else class="dg-muted">—</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="88" fixed="right">
        <template #default="{ row }">
          <ElButton v-if="row.can_retry" link type="primary" :loading="retrying === row.id" @click="retry(row)">重试</ElButton>
          <span v-else class="dg-muted">—</span>
        </template>
      </ElTableColumn>
    </ElTable>
    <ElEmpty v-else-if="!loading" :image-size="88" :description="onlyFailed ? '没有不成功的' : '还没有回写的记录'">
      <p v-if="!onlyFailed" class="dg-hint dg-hint--center">规则启用以后，按这条规则生成的单据到了回写的时机会在这里记一行，一般几秒钟内出现。</p>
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
