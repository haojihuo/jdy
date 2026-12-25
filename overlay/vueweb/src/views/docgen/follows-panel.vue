<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { type DocgenFollow, type DocgenFollowList, type DocgenRule, fetchDocgenFollows, retryDocgenFollow } from '@/service/api/docgen';
import DocgenRecordViewDialog from './record-view-dialog.vue';
import './docgen.scss';

defineOptions({ name: 'DocgenFollowsPanel' });

/**
 * 一条并单规则「最近的跟随更新」：来源单据被回写以后（或者有人点了「按来源更新」），合并出来的单据里哪几行跟着变了、
 * 没变是为什么；没成功的可以重试。放在「自动化」对话框里，和「回写记录」是同一个样子。
 */
const props = defineProps<{
  rule: DocgenRule;
}>();

const data = ref<DocgenFollowList | null>(null);
const loading = ref(false);
const error = ref('');
const onlyFailed = ref(false);
const retrying = ref(0);
const viewer = reactive({ visible: false, systemId: 0, columnId: 0, definitionId: 0, recordId: '', title: '' });
let pollTimer: ReturnType<typeof setTimeout> | null = null;
let pollsLeft = 0;

const ORIGIN_TEXT: Record<DocgenFollow['origin'], string> = {
  writeback: '来源单据变了',
  manual: '手工按来源更新',
  create: '合并后写汇总数',
};

const STATUS_TEXT: Record<DocgenFollow['status'], { text: string; tone: string }> = {
  pending: { text: '等处理', tone: 'new' },
  done: { text: '已更新', tone: 'done' },
  skipped: { text: '不用更新', tone: 'disabled' },
  failed: { text: '没成功', tone: 'bad' },
};

const targetName = computed(() => props.rule.target_name || '目标表单');
const stopCount = computed(() => props.rule.config.merge?.follow.stop.length ?? 0);

/** 处理完了但一格都没改（来源改的不是带过来的那几列）：不说「已更新」 */
function statusOf(f: DocgenFollow): { text: string; tone: string } {
  // 内容隐去的那几条，改了什么是看不到，不是没变
  if (!f.hidden && f.status === 'done' && !(f.result?.rows ?? []).some((r) => r.state === 'updated')) {
    return { text: '没有变化', tone: 'disabled' };
  }
  return STATUS_TEXT[f.status];
}

/** 「说明」那一格：每条来源记录对应的那一行怎么样了，一行一句；最后一句是汇总数 */
function linesOf(f: DocgenFollow): string[] {
  const lines: string[] = [];
  for (const r of f.result?.rows ?? []) {
    const name = r.title || '来源单据';
    if (r.state === 'updated') lines.push(`${name}：更新了 ${r.changed.join('、') || '这一行'}`);
    else if (r.state === 'row_gone') lines.push(`${name}：它占的那一行已经被删掉，不再跟随`);
    else if (r.state === 'source_gone') lines.push(`${name}：来源单据已经不在了，那一行保持原样`);
    else if (r.state === 'problem') lines.push(`${name}：没有更新${r.note ? `，${r.note}` : ''}`);
  }
  const totals = (f.result?.totals ?? []).map((t) => `${t.label} ${t.value ?? '—'}`);
  if (totals.length) lines.push(`汇总数：${totals.join('，')}`);
  return lines;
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
  const ruleId = props.rule.id;
  if (!quiet) loading.value = true;
  error.value = '';
  try {
    const res = await fetchDocgenFollows(ruleId, onlyFailed.value);
    if (props.rule.id !== ruleId) return;
    data.value = res;
    // 还有等处理的：隔几秒自己再看一眼，最多看十来次
    if (pollTimer) clearTimeout(pollTimer);
    pollTimer = null;
    if (res.items.some((f) => f.status === 'pending') && pollsLeft > 0) {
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

function viewRecord(f: DocgenFollow) {
  const rule = data.value?.rule;
  if (!rule) return;
  Object.assign(viewer, {
    systemId: rule.target_system_id,
    columnId: rule.target_column_id,
    definitionId: rule.target_definition_id,
    recordId: f.record_id,
    title: `${targetName.value} · ${f.record_title || '单据'}`,
    visible: true,
  });
}

async function retry(f: DocgenFollow) {
  if (retrying.value) return;
  retrying.value = f.id;
  try {
    await retryDocgenFollow(f.id);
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
        按这条规则合并出来的「{{ targetName }}」，里面的每一行对应一条来源单据。来源单据被回写改了内容以后（或者有人在「关联单据」里点了「按来源更新」），这里记一行：哪几行跟着变了、没变是为什么。只更新规则带过来的那几列和汇总数，手工填写的列不动；行被删掉的不再跟随。
        <template v-if="data && !data.rule.follow_enabled">这条规则没有开「跟随来源」，来源单据变了不会自动更新，只能手工点「按来源更新」。</template>
        <template v-else-if="stopCount">规则配了停止条件（比如已封账），成立以后这张单据不再更新。</template>
        没成功的先按「说明」把原因处理掉，再点「重试」；重试按来源单据现在的内容重新做一遍。
      </p>
      <ElCheckbox v-model="onlyFailed" @change="load()">只看没成功的</ElCheckbox>
    </div>
    <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="dg-block" />
    <ElTable v-else-if="data?.items.length" :data="data.items" class="dg-table" row-key="id" max-height="460">
      <ElTableColumn :label="`被更新的${targetName}`" min-width="150" show-overflow-tooltip>
        <template #default="{ row }">
          <span v-if="row.hidden" class="dg-muted">（无权查看）</span>
          <ElButton v-else link type="primary" @click="viewRecord(row)">{{ row.record_title || '查看单据' }}</ElButton>
        </template>
      </ElTableColumn>
      <ElTableColumn label="起因" width="128">
        <template #default="{ row }">{{ ORIGIN_TEXT[row.origin as DocgenFollow['origin']] ?? '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="时间" width="164" prop="updated_at" />
      <ElTableColumn label="结果" width="96">
        <template #default="{ row }">
          <span class="dg-tag" :class="`dg-tag--${statusOf(row).tone}`">{{ statusOf(row).text }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="说明" min-width="320">
        <template #default="{ row }">
          <span v-if="row.reason" :class="row.status === 'failed' ? 'dg-reason dg-reason--bad' : 'dg-reason'">{{ row.reason }}</span>
          <ul v-if="linesOf(row).length" class="dg-follow-lines">
            <li v-for="(line, i) in linesOf(row)" :key="i">{{ line }}</li>
          </ul>
          <span v-else-if="!row.reason" class="dg-muted">—</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="88" fixed="right">
        <template #default="{ row }">
          <ElButton v-if="row.can_retry" link type="primary" :loading="retrying === row.id" @click="retry(row)">重试</ElButton>
          <span v-else class="dg-muted">—</span>
        </template>
      </ElTableColumn>
    </ElTable>
    <ElEmpty v-else-if="!loading" :image-size="88" :description="onlyFailed ? '没有不成功的' : '还没有跟随更新的记录'">
      <p v-if="!onlyFailed" class="dg-hint dg-hint--center">
        按这条规则合并出单据以后，来源单据的内容被回写改动时会在这里记一行，一般几秒钟内出现。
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
