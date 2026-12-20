<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  type DocgenAvailableRule,
  DocgenError,
  type DocgenItemStatus,
  type DocgenJob,
  type DocgenJobItem,
  type DocgenPlanItem,
  type DocgenPreview,
  fetchDocgenJob,
  previewDocgen,
  retryDocgenItem,
  runDocgen,
} from '@/service/api/docgen';
import StandardDialog from '@/components/common/standard-dialog.vue';
import DocgenRecordViewDialog from './record-view-dialog.vue';
import './docgen.scss';

defineOptions({ name: 'DocgenGenerateDialog' });

/**
 * 列表里勾选记录后点「生成单据」：先预览（哪些能生成、哪些已经生成过、哪些有问题），确认后交给后台任务去建，
 * 这里只轮询进度。重复点、重复提交都不会多生成：服务端按「规则 + 记录 + 行」认单据。
 */
const props = defineProps<{
  rules: DocgenAvailableRule[];
  /** 勾选的记录（24 位记录号）；labels 给人看的名字，没有就按顺序叫「第 n 条」 */
  recordIds: string[];
  recordLabels?: Record<string, string>;
}>();

const emit = defineEmits<{ done: [] }>();
const visible = defineModel<boolean>('visible', { required: true });

const ruleId = ref(0);
const stage = ref<'preview' | 'running' | 'finished'>('preview');
const loading = ref(false);
const previewError = ref('');
const preview = ref<DocgenPreview | null>(null);
const picked = ref<Set<string>>(new Set());
const starting = ref(false);
const job = ref<DocgenJob | null>(null);
const retrying = ref(0);
const viewerVisible = ref(false);
const viewing = ref<{ recordId: string; title: string } | null>(null);
let pollTimer: ReturnType<typeof setTimeout> | undefined;
let pollFailures = 0;
let seq = 0;

const ITEM_STATUS: Record<DocgenItemStatus, { text: string; tone: string }> = {
  new: { text: '可生成', tone: 'new' },
  done: { text: '已生成过', tone: 'done' },
  running: { text: '正在生成', tone: 'running' },
  uncertain: { text: '上次结果待确认', tone: 'warn' },
  invalid: { text: '不能生成', tone: 'bad' },
};
const JOB_ITEM_STATUS: Record<DocgenJobItem['status'], { text: string; tone: string }> = {
  pending: { text: '排队中', tone: 'running' },
  running: { text: '生成中', tone: 'running' },
  done: { text: '已生成', tone: 'done' },
  failed: { text: '没有生成', tone: 'bad' },
  uncertain: { text: '结果待确认', tone: 'warn' },
};

const currentRule = computed(() => props.rules.find((r) => r.id === ruleId.value) ?? null);
/** 并单：勾的几条合成一张（一条记录占目标单据子表的一行），不是一条生成一张 */
const isMerge = computed(() => currentRule.value?.split_mode === 'group');
const items = computed(() => preview.value?.items ?? []);
const newItems = computed(() => items.value.filter((i) => i.status === 'new'));
const counts = computed(() => ({
  fresh: newItems.value.length,
  done: items.value.filter((i) => i.status === 'done').length,
  bad: items.value.filter((i) => i.status === 'invalid').length,
  busy: items.value.filter((i) => i.status === 'running' || i.status === 'uncertain').length,
}));
const recordNotes = computed(() =>
  (preview.value?.records ?? [])
    .map((r) => {
      const name = recordName(r.record_id, r.title);
      const notes: string[] = [];
      // 能生成的记录一般没有说明；并单时会有（「已经进过 1 张单据，这次会再进一张」），也要让人看到
      if (r.note) notes.push(r.note);
      if (r.orphans > 0) notes.push(`以前生成过 ${r.orphans} 张单据，对应的行后来改过或删掉了，这些单据不会跟着变`);
      return notes.length ? `${name}：${notes.join('；')}` : '';
    })
    .filter(Boolean),
);
const overLimit = computed(() => currentRule.value !== null && picked.value.size > currentRule.value.max_items);
const jobItems = computed(() => job.value?.items ?? []);
const jobPercent = computed(() => {
  const total = job.value?.total ?? 0;
  if (!total) return 0;
  const settled = jobItems.value.filter((i) => i.status === 'done' || i.status === 'failed' || i.status === 'uncertain').length;
  return Math.min(100, Math.round((settled / total) * 100));
});
const jobSummary = computed(() => {
  const ok = jobItems.value.filter((i) => i.status === 'done').length;
  const failed = jobItems.value.filter((i) => i.status === 'failed').length;
  const unsure = jobItems.value.filter((i) => i.status === 'uncertain').length;
  return { ok, failed, unsure };
});

function messageOf(e: unknown): string {
  return e instanceof Error && e.message ? e.message : '操作没有成功，请稍后再试';
}

function recordName(recordId: string, title?: string): string {
  const label = props.recordLabels?.[recordId] || title;
  if (label) return label;
  const index = props.recordIds.indexOf(recordId);
  return index >= 0 ? `第 ${index + 1} 条记录` : '记录';
}

function sourceText(item: { record_id: string; record_title?: string; row_no: number | null }): string {
  // 并单的一张对应好几条来源记录：服务端给的是「3 条记录：甲、乙、丙」
  if (isMerge.value) return item.record_title || '选中的记录';
  const name = recordName(item.record_id, item.record_title);
  return item.row_no ? `${name} · 第 ${item.row_no} 行` : name;
}

function openTarget(item: DocgenJobItem) {
  if (!item.target_record_id || !job.value) return;
  viewing.value = {
    recordId: item.target_record_id,
    title: currentRule.value?.target_name || job.value.rule_name || '生成的单据',
  };
  viewerVisible.value = true;
}

function summaryText(item: { summary: Array<{ label: string; text: string }> }): string {
  return item.summary.map((s) => `${s.label}：${s.text}`).join('　');
}

/** 并单预览里那张小表的列名：取第一行的（每一行的列是一样的） */
function mergeColumns(item: DocgenPlanItem): string[] {
  return item.merge?.rows[0]?.cells.map((c) => c.label) ?? [];
}

function stopPolling() {
  if (pollTimer) clearTimeout(pollTimer);
  pollTimer = undefined;
}

async function loadPreview() {
  seq += 1;
  const mine = seq;
  stopPolling();
  stage.value = 'preview';
  job.value = null;
  preview.value = null;
  previewError.value = '';
  picked.value = new Set();
  if (!ruleId.value || !props.recordIds.length) return;
  loading.value = true;
  try {
    const data = await previewDocgen(ruleId.value, props.recordIds);
    if (mine !== seq) return;
    preview.value = data;
    picked.value = new Set(data.items.filter((i) => i.status === 'new').map((i) => i.key));
  } catch (e) {
    if (mine !== seq) return;
    previewError.value = messageOf(e);
  } finally {
    if (mine === seq) loading.value = false;
  }
}

watch(visible, (open) => {
  if (!open) {
    seq += 1;
    stopPolling();
    return;
  }
  ruleId.value = props.rules[0]?.id ?? 0;
  loadPreview();
});

onBeforeUnmount(stopPolling);

function togglePick(item: DocgenPlanItem, on: boolean) {
  const next = new Set(picked.value);
  if (on) next.add(item.key);
  else next.delete(item.key);
  picked.value = next;
}

function toggleAll(on: boolean) {
  picked.value = on ? new Set(newItems.value.map((i) => i.key)) : new Set();
}

async function poll() {
  if (!job.value) return;
  try {
    job.value = (await fetchDocgenJob(job.value.id)).job;
    pollFailures = 0;
  } catch {
    pollFailures += 1;
  }
  const status = job.value?.status;
  if (status === 'done' || status === 'partial' || status === 'failed') {
    stage.value = 'finished';
    emit('done');
    return;
  }
  // 网络抖动时放慢，不放弃：任务在后台跑，和这个窗口开不开着没有关系
  pollTimer = setTimeout(poll, pollFailures > 3 ? 6000 : 1500);
}

async function start() {
  if (starting.value || !preview.value || !picked.value.size || overLimit.value) return;
  starting.value = true;
  try {
    const res = await runDocgen(preview.value.run_token, [...picked.value]);
    job.value = res.job;
    stage.value = 'running';
    pollFailures = 0;
    pollTimer = setTimeout(poll, 800);
  } catch (e) {
    if (e instanceof DocgenError && e.status === 409) {
      ElMessage.warning(`${e.message}，已为你重新预览`);
      await loadPreview();
    } else {
      ElMessage.error(messageOf(e));
    }
  } finally {
    starting.value = false;
  }
}

async function retry(item: DocgenJobItem) {
  if (!job.value || retrying.value) return;
  let confirmed = false;
  if (item.status === 'uncertain') {
    try {
      await ElMessageBox.confirm(
        `这一张提交出去以后没有收到明确的结果，可能已经生成、也可能没有。请先到「${currentRule.value?.target_name || '目标表单'}」里找一下，确认没有这张单据再重试，否则会多出一张。`,
        '确认没有生成，再重试',
        { type: 'warning', confirmButtonText: '我已确认没有生成，重试', cancelButtonText: '先不重试' },
      );
      confirmed = true;
    } catch {
      return;
    }
  }
  retrying.value = item.id;
  try {
    job.value = (await retryDocgenItem(job.value.id, item.id, confirmed)).job;
    stage.value = 'running';
    pollFailures = 0;
    stopPolling();
    pollTimer = setTimeout(poll, 800);
  } catch (e) {
    ElMessage.error(messageOf(e));
  } finally {
    retrying.value = 0;
  }
}

function close() {
  visible.value = false;
}
</script>

<template>
  <StandardDialog v-model="visible" title="生成单据" width="880px" top="8vh" class="dg-dialog" :close-on-click-modal="false">
    <div class="dg-generate">
      <div class="dg-generate__rule">
        <span class="dg-generate__label">按规则</span>
        <ElSelect v-if="rules.length > 1" v-model="ruleId" :disabled="stage !== 'preview' || loading" class="dg-select-wide" @change="loadPreview">
          <ElOption v-for="r in rules" :key="r.id" :value="r.id" :label="r.name" />
        </ElSelect>
        <span v-else class="dg-static">{{ currentRule?.name }}</span>
        <span v-if="currentRule && isMerge" class="dg-generate__target">
          选中的记录合成一张{{ currentRule.target_name ? `「${currentRule.target_name}」` : '单据' }}，一条记录占一行
        </span>
        <span v-else-if="currentRule" class="dg-generate__target">
          {{ currentRule.split_mode === 'row' ? '子表的每一行' : '每条记录' }}生成一张{{ currentRule.target_name ? `「${currentRule.target_name}」` : '单据' }}
        </span>
      </div>

      <!-- 预览 -->
      <template v-if="stage === 'preview'">
        <div v-loading="loading" class="dg-generate__body">
          <ElAlert v-if="previewError" :title="previewError" type="error" show-icon :closable="false" class="dg-block">
            <ElButton link type="primary" @click="loadPreview">重新预览</ElButton>
          </ElAlert>
          <template v-else-if="preview">
            <div class="dg-stats">
              <span>选了 <b>{{ recordIds.length }}</b> 条记录</span>
              <span v-if="isMerge && counts.fresh" class="dg-stats__item dg-stats__item--new">
                其中 <b>{{ newItems[0]?.merge?.count ?? 0 }}</b> 条将合成 <b>1</b> 张
              </span>
              <span v-else class="dg-stats__item dg-stats__item--new">可生成 <b>{{ counts.fresh }}</b> 张</span>
              <span v-if="counts.done" class="dg-stats__item">已生成过 <b>{{ counts.done }}</b> 张</span>
              <span v-if="counts.busy" class="dg-stats__item dg-stats__item--warn">处理中或待确认 <b>{{ counts.busy }}</b> 张</span>
              <span v-if="counts.bad" class="dg-stats__item dg-stats__item--bad">不能生成 <b>{{ counts.bad }}</b> 张</span>
            </div>
            <ElAlert v-if="recordNotes.length" type="info" show-icon :closable="false" class="dg-block">
              <ul class="dg-list">
                <li v-for="(note, i) in recordNotes" :key="i">{{ note }}</li>
              </ul>
            </ElAlert>
            <ElTable v-if="items.length" :data="items" class="dg-table" max-height="380" row-key="key">
              <ElTableColumn width="48" align="center">
                <template #header>
                  <ElCheckbox
                    :model-value="!!newItems.length && picked.size === newItems.length"
                    :indeterminate="picked.size > 0 && picked.size < newItems.length"
                    :disabled="!newItems.length"
                    aria-label="全选可生成的"
                    @change="(v) => toggleAll(!!v)"
                  />
                </template>
                <template #default="{ row }">
                  <ElCheckbox
                    :model-value="picked.has(row.key)"
                    :disabled="row.status !== 'new'"
                    :aria-label="`选择 ${sourceText(row)}`"
                    @change="(v) => togglePick(row, !!v)"
                  />
                </template>
              </ElTableColumn>
              <ElTableColumn label="来源" :min-width="isMerge ? 150 : 170" show-overflow-tooltip>
                <template #default="{ row }">{{ sourceText(row) }}</template>
              </ElTableColumn>
              <ElTableColumn label="将生成的内容" :min-width="isMerge ? 460 : 320">
                <template #default="{ row }">
                  <div class="dg-summary" :title="summaryText(row)">{{ summaryText(row) || '—' }}</div>
                  <ul v-if="row.problems.length" class="dg-problems">
                    <li v-for="(p, i) in row.problems" :key="i">{{ p }}</li>
                  </ul>
                  <!-- 并单：这一张里每条来源记录占的那一行、主表的汇总数 -->
                  <div v-if="row.merge" class="dg-merge">
                    <dl v-if="row.merge.totals.length" class="dg-merge__totals">
                      <div v-for="t in row.merge.totals" :key="t.label" class="dg-merge__total">
                        <dt>{{ t.label }}</dt>
                        <dd>{{ t.text || '—' }}</dd>
                      </div>
                    </dl>
                    <div class="dg-merge__scroll">
                      <table class="dg-merge__rows">
                        <caption>「{{ row.merge.subform }}」里的 {{ row.merge.count }} 行</caption>
                        <thead>
                          <tr>
                            <th scope="col">来源记录</th>
                            <th v-for="label in mergeColumns(row)" :key="label" scope="col">{{ label }}</th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="r in row.merge.rows" :key="r.record_id">
                            <th scope="row">{{ r.title || '（无标题）' }}</th>
                            <td v-for="c in r.cells" :key="c.label" :title="c.text">{{ c.text || '—' }}</td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </template>
              </ElTableColumn>
              <ElTableColumn label="情况" width="132">
                <template #default="{ row }">
                  <span class="dg-tag" :class="`dg-tag--${ITEM_STATUS[row.status as DocgenItemStatus].tone}`">
                    {{ ITEM_STATUS[row.status as DocgenItemStatus].text }}
                  </span>
                </template>
              </ElTableColumn>
            </ElTable>
            <ElEmpty v-else :image-size="72" :description="isMerge ? '选中的记录都进不了这一张，原因见上面的说明' : '选中的记录里没有可以生成的内容'" />
            <p v-if="overLimit" class="dg-warn-text">这条规则一次最多生成 {{ currentRule?.max_items }} 张，请少选一些，分几次生成。</p>
          </template>
        </div>
      </template>

      <!-- 进行中 / 结果 -->
      <template v-else>
        <div class="dg-progress">
          <ElProgress :percentage="jobPercent" :status="stage === 'finished' ? (jobSummary.failed || jobSummary.unsure ? 'warning' : 'success') : undefined" :stroke-width="10" />
          <p class="dg-progress__text" aria-live="polite">
            <template v-if="stage === 'running'">正在生成，共 {{ job?.total }} 张。可以关掉这个窗口，生成会在后台继续。</template>
            <template v-else>
              已生成 {{ jobSummary.ok }} 张<template v-if="jobSummary.failed">，{{ jobSummary.failed }} 张没有生成</template
              ><template v-if="jobSummary.unsure">，{{ jobSummary.unsure }} 张结果待确认</template>。
            </template>
          </p>
        </div>
        <ElTable :data="jobItems" class="dg-table" max-height="360" row-key="id">
          <ElTableColumn label="来源" min-width="170" show-overflow-tooltip>
            <template #default="{ row }">{{ sourceText(row) }}</template>
          </ElTableColumn>
          <ElTableColumn label="内容" min-width="300">
            <template #default="{ row }">
              <div class="dg-summary" :title="summaryText(row)">{{ summaryText(row) || '—' }}</div>
              <p v-if="row.error" class="dg-problems dg-problems--plain">{{ row.error }}</p>
            </template>
          </ElTableColumn>
          <ElTableColumn label="结果" width="120">
            <template #default="{ row }">
              <span class="dg-tag" :class="`dg-tag--${JOB_ITEM_STATUS[row.status as DocgenJobItem['status']].tone}`">
                {{ JOB_ITEM_STATUS[row.status as DocgenJobItem['status']].text }}
              </span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="84" align="right">
            <template #default="{ row }">
              <ElButton v-if="row.status === 'done' && row.target_record_id" link type="primary" @click="openTarget(row)">查看</ElButton>
              <ElButton
                v-else-if="stage === 'finished' && (row.status === 'failed' || row.status === 'uncertain')"
                link
                type="primary"
                :loading="retrying === row.id"
                @click="retry(row)"
              >
                重试
              </ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </template>
    </div>

    <template #footer>
      <template v-if="stage === 'preview'">
        <ElButton @click="close">取消</ElButton>
        <ElButton type="primary" :loading="starting" :disabled="loading || !picked.size || overLimit" @click="start">
          {{ picked.size ? (isMerge ? '合成 1 张' : `生成 ${picked.size} 张`) : '生成' }}
        </ElButton>
      </template>
      <template v-else>
        <ElButton v-if="stage === 'finished'" @click="loadPreview">再看一遍预览</ElButton>
        <ElButton type="primary" @click="close">{{ stage === 'running' ? '关闭，后台继续' : '完成' }}</ElButton>
      </template>
    </template>
  </StandardDialog>
  <DocgenRecordViewDialog
    v-if="viewing && job"
    v-model:visible="viewerVisible"
    :system-id="job.target_system_id"
    :column-id="job.target_column_id"
    :definition-id="job.target_definition_id"
    :record-id="viewing.recordId"
    :title="viewing.title"
  />
</template>
