<script setup lang="ts">
import { computed, defineAsyncComponent, inject, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import {
  DocgenError,
  type DocgenFollowResult,
  type DocgenLink,
  type DocgenLinks,
  fetchDocgenLinks,
  followDocgenRecord,
  voidDocgenLink,
} from '@/service/api/docgen';
import { systemManagePageKey } from '@/views/cube/system-manage/service/system-manage-page-key';
import DocgenRecordViewDialog from './record-view-dialog.vue';
import './docgen.scss';

const DocgenRulesDialog = defineAsyncComponent(() => import('./rules-dialog.vue'));

defineOptions({ name: 'DocgenLinksPanel' });

/**
 * 「关联单据」：这张单据是从哪张生成的（上查）、它又生成了哪些（下查）。
 * 没有任何关联时什么都不画；只列本人有权限看的，其余只给个数。点「查看」打开只读的单据，里面还能接着往上、往下查。
 * 几条来源记录合成的单据（并单）多一个「按来源更新」：把并进来的每一行按来源单据现在的内容更新一遍。
 */
const props = withDefaults(
  defineProps<{
    systemId: number;
    columnId: number;
    recordId: string;
    /** 已经打开了几层查看窗口；太深就不再往下开，免得窗口叠成一摞 */
    depth?: number;
    /** 在审批中心的详情页里用时给审批实例号：审批参与人也算看得到这张单据本身 */
    approvalInstanceId?: number;
  }>(),
  { depth: 0, approvalInstanceId: 0 },
);

/** 按来源更新以后告诉外面一声：外面显示的单据内容已经旧了，要重新取 */
const emit = defineEmits<{ changed: [] }>();

const MAX_DEPTH = 6;
const data = ref<DocgenLinks | null>(null);
const viewing = ref<DocgenLink | null>(null);
const viewerVisible = ref(false);
const voiding = ref(0);
const following = ref(false);
/** 上一次「按来源更新」的结果，留在面板上给人看 */
const followNote = ref<{ tone: 'done' | 'warn'; text: string } | null>(null);
let seq = 0;

/** 挂在数据列表的单据对话框里时拿得到列表页；审批中心、关联单据的查看窗口里拿不到 */
const page = inject(systemManagePageKey, null);

/** 这张单据提交后该自动做、但没做成的 */
const autoFailed = computed(() => data.value?.auto_failed ?? []);
const rulesVisible = ref(false);
const rulesFocus = ref<{ ruleId: number; triggerId: number } | null>(null);

function openRuns(ruleId: number, triggerId = 0) {
  rulesFocus.value = { ruleId, triggerId };
  rulesVisible.value = true;
}

/** 处理完关掉以后，提示可能已经不成立了 */
watch(rulesVisible, (shown) => {
  if (!shown) load();
});

const hasAny = computed(() => data.value !== null && (autoFailed.value.length > 0 || data.value.up.length > 0 || data.value.down.length > 0 || data.value.hidden > 0));
const mergedFrom = computed(() => (data.value?.up ?? []).some((l) => l.merged));
const groups = computed(() => [
  { key: 'up', title: '来源单据', hint: mergedFrom.value ? '这张单据由它们合并生成，一条占一行' : '这张单据由它生成', items: data.value?.up ?? [] },
  { key: 'down', title: '生成的单据', hint: '由这张单据生成', items: data.value?.down ?? [] },
]);

async function load() {
  seq += 1;
  const mine = seq;
  if (props.systemId <= 0 || props.columnId <= 0 || props.recordId.length !== 24) {
    data.value = null;
    return;
  }
  try {
    const res = await fetchDocgenLinks({
      systemId: props.systemId,
      columnId: props.columnId,
      recordId: props.recordId,
      approvalInstanceId: props.approvalInstanceId,
    });
    if (mine === seq) data.value = res;
  } catch {
    // 关联单据是附带信息：取不到就不显示，不打扰看单据的人
    if (mine === seq) data.value = null;
  }
}

watch(
  () => [props.systemId, props.columnId, props.recordId, props.approvalInstanceId] as const,
  () => {
    followNote.value = null;
    load();
  },
  { immediate: true },
);

function stateOf(link: DocgenLink): { text: string; tone: string; title?: string } | null {
  if (link.status === 'void') return { text: '关联已作废', tone: 'disabled' };
  if (link.deleted) return { text: '单据已删除', tone: 'bad' };
  if (link.record_status === 'draft') return { text: '草稿', tone: 'warn' };
  if (link.row_gone) {
    return { text: '那一行已删除', tone: 'warn', title: '它在合并出来的单据里占的那一行已经被删掉，不再跟着它更新；点「按来源更新」会重新核对一遍' };
  }
  return null;
}

/** 这块面板挂在数据列表的单据对话框里、显示的正是对话框里那张单据时，给出列表里的那一行（用来重新打开） */
function hostRow() {
  if (!page || props.depth > 0 || !page.rowDialogVisible.value) return null;
  const editing = (page as unknown as { editingMongoInstanceId?: { value: string | null } }).editingMongoInstanceId?.value;
  if (String(editing ?? '') !== props.recordId) return null;
  return page.dynamicTableRows.value.find((row) => page.getRowMongoId(row) === props.recordId) ?? null;
}

/** 更新的结果写成一句话 */
function followText(result: DocgenFollowResult | null, fallback: string): { tone: 'done' | 'warn'; text: string } {
  if (!result) return { tone: 'warn', text: fallback || '没有更新' };
  const rows = result.rows ?? [];
  const updated = rows.filter((r) => r.state === 'updated');
  const columns = [...new Set(updated.flatMap((r) => r.changed ?? []))];
  const parts: string[] = [];
  if (updated.length) parts.push(`更新了 ${updated.length} 行${columns.length ? `（${columns.slice(0, 6).join('、')}${columns.length > 6 ? ' 等' : ''}）` : ''}`);
  else parts.push('各行和来源单据一致，没有要改的');
  if (result.totals?.length) parts.push('汇总数已重算');
  const gone = rows.filter((r) => r.state === 'row_gone').length;
  if (gone) parts.push(`${gone} 条来源对应的行已被删除，没有补回`);
  const lost = rows.filter((r) => r.state === 'source_gone').length;
  if (lost) parts.push(`${lost} 条来源单据已经不在了，对应的行保持原样`);
  const problems = rows.filter((r) => r.state === 'problem');
  if (problems.length) {
    parts.push(`${problems.length} 行没有更新：${problems.map((r) => `${r.title || '来源单据'}${r.note ? `（${r.note}）` : ''}`).join('；')}`);
  }
  return { tone: problems.length ? 'warn' : 'done', text: `${parts.join('；')}。` };
}

async function followSources() {
  if (following.value || !data.value?.follow?.available) return;
  const row = hostRow();
  const editingHere = row !== null && page?.rowDialogMode.value === 'edit';
  try {
    await ElMessageBox.confirm(
      `把并进来的每一行按来源单据现在的内容更新一遍，并重算汇总数；手工填写的列（比如序号、备注）不动。${
        editingHere ? '更新后这个窗口会重新载入单据，窗口里还没有保存的修改会丢失。' : ''
      }`,
      '按来源更新这张单据？',
      { confirmButtonText: '更新', cancelButtonText: '取消' },
    );
  } catch {
    return;
  }
  following.value = true;
  followNote.value = null;
  try {
    const res = await followDocgenRecord(props.systemId, props.columnId, props.recordId);
    followNote.value = res.outcome === 'skipped' ? { tone: 'warn', text: res.message || '没有更新' } : followText(res.result, res.message);
    emit('changed');
    // 对话框里的表单还是更新前的内容：不重新载入的话，接着点「提交」会把刚更新的行盖回去
    if (row && page) {
      if (page.rowDialogMode.value === 'edit') page.openEditRowDialog(row);
      else page.openViewRowDialog(row);
    }
  } catch (e) {
    const text = e instanceof Error && e.message ? e.message : '没有更新成功，请稍后再试';
    if (e instanceof DocgenError && e.status === 409) followNote.value = { tone: 'warn', text };
    else ElMessage.error(text);
  } finally {
    following.value = false;
    await load();
  }
}

function open(link: DocgenLink) {
  if (link.deleted) return;
  viewing.value = link;
  viewerVisible.value = true;
}

async function voidLink(link: DocgenLink) {
  let reason = '';
  try {
    const res = await ElMessageBox.prompt(
      link.merged
        ? '作废后，这条来源记录和合并出来的单据不再关联：它在那张单据里占的那一行不会被删除，但不再跟着它更新；这条记录可以重新并进别的单据。'
        : '作废后，这一行可以重新生成一张新的单据；已经生成的那张单据不会被删除，需要的话请到它所在的表单里另行处理。',
      '作废这条关联？',
      {
        inputPlaceholder: '作废原因（必填，如：生成错了，已删除原单）',
        inputValidator: (v) => (String(v || '').trim().length >= 2 ? true : '请写明原因'),
        confirmButtonText: '作废',
        cancelButtonText: '取消',
        type: 'warning',
      },
    );
    reason = String(res.value || '').trim();
  } catch {
    return;
  }
  voiding.value = link.link_id;
  try {
    await voidDocgenLink(link.link_id, reason);
    ElMessage.success('已作废');
    await load();
  } catch (e) {
    ElMessage.error(e instanceof Error && e.message ? e.message : '没有作废成功，请稍后再试');
  } finally {
    voiding.value = 0;
  }
}

defineExpose({ reload: load });
</script>

<template>
  <section v-if="hasAny && data" class="dg-links" aria-label="关联单据">
    <header class="dg-links__head">
      <span class="dg-links__title">关联单据</span>
      <span
        v-if="data.hidden > 0"
        class="dg-links__hidden"
        title="这些单据所在的表单没有对你开放查看；需要的话请联系管理员在权限设置里开通"
      >
        另有 {{ data.hidden }} 张你没有查看权限
      </span>
      <span v-if="data.follow" class="dg-links__follow">
        <ElButton
          v-if="data.follow.available"
          size="small"
          :icon="Refresh"
          :loading="following"
          title="把并进来的每一行按来源单据现在的内容更新一遍，并重算汇总数"
          @click="followSources"
        >
          按来源更新
        </ElButton>
        <span v-else class="dg-links__follow-off">{{ data.follow.reason || '现在不能按来源更新' }}</span>
      </span>
    </header>
    <p v-if="followNote" class="dg-links__note" :class="`dg-links__note--${followNote.tone}`" role="status">{{ followNote.text }}</p>
    <ul v-if="autoFailed.length" class="dg-links__failed" role="status">
      <li v-for="(f, i) in autoFailed" :key="i">
        <span>「{{ f.rule_name }}」：{{ f.message || '没有生成，已通知管理员' }}</span>
        <ElButton v-if="f.rule_id" link type="primary" @click="openRuns(f.rule_id, f.trigger_id)">看原因</ElButton>
      </li>
    </ul>
    <template v-for="g in groups" :key="g.key">
      <div v-if="g.items.length" class="dg-links__group">
        <div class="dg-links__group-title">
          {{ g.title }}<span class="dg-links__group-hint">{{ g.hint }}</span>
        </div>
        <ul class="dg-links__list">
          <li v-for="link in g.items" :key="link.link_id" class="dg-links__item" :class="{ 'is-void': link.status === 'void' }">
            <div class="dg-links__main">
              <span class="dg-links__column">{{ link.column_name || `栏目 #${link.column_id}` }}</span>
              <span class="dg-links__doc" :title="link.title">{{ link.title || '（无标题）' }}</span>
              <span v-if="stateOf(link)" class="dg-tag" :class="`dg-tag--${stateOf(link)!.tone}`" :title="stateOf(link)!.title">
                {{ stateOf(link)!.text }}
              </span>
            </div>
            <div class="dg-links__meta">
              <span>{{ link.rule_name }}</span>
              <span v-if="link.merged">合并</span>
              <span v-else-if="link.row_no">第 {{ link.row_no }} 行</span>
              <span>{{ link.created_at }}</span>
            </div>
            <div class="dg-links__actions">
              <ElButton v-if="!link.deleted && depth < MAX_DEPTH" link type="primary" @click="open(link)">查看</ElButton>
              <ElButton
                v-if="data.can_void && link.status === 'active'"
                link
                type="danger"
                :loading="voiding === link.link_id"
                @click="voidLink(link)"
              >
                作废关联
              </ElButton>
            </div>
          </li>
        </ul>
      </div>
    </template>
    <DocgenRecordViewDialog
      v-if="viewing"
      v-model:visible="viewerVisible"
      :system-id="viewing.system_id"
      :column-id="viewing.column_id"
      :definition-id="viewing.definition_id"
      :record-id="viewing.record_id"
      :title="`${viewing.column_name} · ${viewing.title}`"
      :depth="depth + 1"
    />
    <DocgenRulesDialog v-if="rulesFocus" v-model:visible="rulesVisible" :system-id="systemId" :column-id="columnId" column-name="这张表单" :focus="rulesFocus" />
  </section>
</template>
