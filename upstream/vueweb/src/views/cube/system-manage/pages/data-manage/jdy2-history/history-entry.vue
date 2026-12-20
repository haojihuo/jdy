<script setup lang="ts">
import { computed, inject, ref, watch } from 'vue';
import {
  type HistoryEntry,
  HistoryUnavailable,
  fetchInstanceHistory,
} from '@/service/api/jdy2-form-history';
import { formatPlatformUserName, loadPlatformUserNameMap } from '@/service/api/org-user-names';
import { systemManagePageKey } from '../../../service/system-manage-page-key';
import {
  type FieldMeta,
  OP_TEXT,
  SOURCE_TEXT,
  buildFieldMetaMap,
  formatHistoryTime,
  formatHistoryValue,
  statusText,
} from './format';

defineOptions({ name: 'Jdy2HistoryEntry' });

/**
 * 记录弹窗里的「修改记录」（第四波 Z3）：右上角一个小入口，点开是一条时间线，
 * 每条显示时间、操作人、来源、做了什么，展开看「字段：改前 → 改后」和子表的增删改。
 * 新增弹窗、草稿不显示；功能关闭（接口 404）或这条记录看不到时整块不显示。
 */
const page = inject(systemManagePageKey)!;
const { editingMongoInstanceId, currentSystemId, currentColumnId, selectedFd, rowDialogMode, rowDialogVisible } = page;

const PER_PAGE = 20;
const available = ref(false);
const total = ref(0);
const items = ref<HistoryEntry[]>([]);
const pageNo = ref(1);
const loading = ref(false);
const error = ref('');
const drawerVisible = ref(false);
const expanded = ref<Set<string>>(new Set());
const names = ref<Map<number, string> | null>(null);
let seq = 0;

const systemId = computed(() => Number(currentSystemId.value) || 0);
const columnId = computed(() => Number(currentColumnId.value) || 0);
const instanceId = computed(() => String(editingMongoInstanceId.value || ''));
const metaByCode = computed(() => buildFieldMetaMap(selectedFd.value?.schema?.fieldSchema));
const canShow = computed(
  () => rowDialogMode.value !== 'create' && instanceId.value.length === 24 && systemId.value > 0 && columnId.value > 0,
);

async function load(p: number) {
  seq += 1;
  const mine = seq;
  if (!canShow.value) {
    available.value = false;
    return;
  }
  loading.value = true;
  error.value = '';
  try {
    const res = await fetchInstanceHistory({
      systemId: systemId.value,
      columnId: columnId.value,
      instanceId: instanceId.value,
      page: p,
      perPage: PER_PAGE,
    });
    if (mine !== seq) return;
    available.value = true;
    items.value = res.items;
    total.value = res.total;
    pageNo.value = p;
  } catch (e) {
    if (mine !== seq) return;
    if (e instanceof HistoryUnavailable) {
      available.value = false;
    } else {
      // 403 等：看不到就不显示入口；抽屉已经打开时把原因写出来
      error.value = e instanceof Error ? e.message : '加载修改记录失败';
      if (!drawerVisible.value) available.value = false;
    }
  } finally {
    if (mine === seq) loading.value = false;
  }
}

watch(
  () => [rowDialogVisible.value, canShow.value, instanceId.value] as const,
  ([visible, show]) => {
    drawerVisible.value = false;
    expanded.value = new Set();
    items.value = [];
    total.value = 0;
    if (visible && show) void load(1);
    else available.value = false;
  },
  { immediate: true },
);

async function open() {
  drawerVisible.value = true;
  if (!names.value) names.value = await loadPlatformUserNameMap();
  void load(1);
}

function toggle(id: string) {
  const next = new Set(expanded.value);
  if (next.has(id)) next.delete(id);
  else next.add(id);
  expanded.value = next;
}

function actorText(e: HistoryEntry): string {
  if (e.actor_user_id > 0) return e.actor_name || formatPlatformUserName(names.value, e.actor_user_id);
  return e.actor_name || '系统';
}

function meta(code: string): FieldMeta | undefined {
  return metaByCode.value.get(code);
}

function label(code: string, fallback: string): string {
  return meta(code)?.label || fallback || code;
}

function value(type: string, code: string, v: unknown, truncated?: boolean): string {
  const text = formatHistoryValue(type, v, meta(code));
  return truncated ? `${text}…（过长已截断）` : text;
}

function summary(e: HistoryEntry): string {
  const parts: string[] = [];
  if (e.changes?.length) {
    const labels = e.changes.slice(0, 3).map((c) => label(c.code, c.label));
    parts.push(`${labels.join('、')}${e.changes.length > 3 ? ` 等 ${e.changes.length} 个字段` : ''}`);
  }
  for (const s of e.subform_summary || []) {
    const bits: string[] = [];
    if (s.added) bits.push(`新增 ${s.added} 行`);
    if (s.removed) bits.push(`删除 ${s.removed} 行`);
    if (s.modified) bits.push(`修改 ${s.modified} 行`);
    if (bits.length) parts.push(`${s.label}：${bits.join('，')}`);
  }
  if (e.status_change) parts.push(`状态 ${statusText(e.status_change.from)} → ${statusText(e.status_change.to)}`);
  return parts.join('；');
}

function hasDetail(e: HistoryEntry): boolean {
  return Boolean(e.changes?.length || e.subform_summary?.some((s) => s.cells?.length || s.added_rows?.length || s.removed_rows?.length));
}

const tagType = (op: string) =>
  op === 'delete' || op === 'subform_delete' ? 'danger' : op === 'create' || op === 'import_create' ? 'success' : op === 'approval' ? 'warning' : 'info';
</script>

<template>
  <div v-if="canShow && available" class="jdy2-history-entry">
    <ElButton link type="primary" size="small" @click="open">修改记录<template v-if="total">（{{ total }}）</template></ElButton>
    <ElDrawer v-model="drawerVisible" title="修改记录" size="520px" append-to-body destroy-on-close class="jdy2-history-drawer">
      <div v-loading="loading" class="jdy2-history">
        <p v-if="error" class="jdy2-history__error">{{ error }}</p>
        <ElEmpty v-else-if="!loading && !items.length" description="还没有修改记录" :image-size="80" />
        <ElTimeline v-else>
          <ElTimelineItem v-for="e in items" :key="e.id" :timestamp="formatHistoryTime(e.at)" placement="top">
            <div class="jdy2-history__head">
              <ElTag size="small" :type="tagType(e.op)" disable-transitions>{{ OP_TEXT[e.op] || e.op }}</ElTag>
              <span class="jdy2-history__actor">{{ actorText(e) }}</span>
              <span class="jdy2-history__source">来源：{{ SOURCE_TEXT[e.source] || e.source }}</span>
            </div>
            <div v-if="summary(e)" class="jdy2-history__summary">{{ summary(e) }}</div>
            <div v-if="e.note" class="jdy2-history__note">{{ e.note }}</div>
            <ElButton v-if="hasDetail(e)" link size="small" @click="toggle(e.id)">
              {{ expanded.has(e.id) ? '收起' : '展开明细' }}
            </ElButton>
            <div v-if="expanded.has(e.id)" class="jdy2-history__detail">
              <div v-for="c in e.changes" :key="c.code" class="jdy2-history__row">
                <span class="jdy2-history__label">{{ label(c.code, c.label) }}</span>
                <span class="jdy2-history__before">{{ value(c.type, c.code, c.before, c.before_truncated) }}</span>
                <span class="jdy2-history__arrow">→</span>
                <span class="jdy2-history__after">{{ value(c.type, c.code, c.after, c.after_truncated) }}</span>
              </div>
              <div v-for="s in e.subform_summary" :key="s.subform_id" class="jdy2-history__subform">
                <div class="jdy2-history__subform-title">
                  子表「{{ s.label }}」：{{ s.rows_before }} 行 → {{ s.rows_after }} 行
                  <template v-if="s.counts_only">（行数较多，只记行数）</template>
                </div>
                <div v-if="s.added_rows?.length" class="jdy2-history__row">新增第 {{ s.added_rows.join('、') }} 行</div>
                <div v-if="s.removed_rows?.length" class="jdy2-history__row">删除原第 {{ s.removed_rows.join('、') }} 行</div>
                <div v-for="(c, i) in s.cells" :key="`${c.row}-${c.code}-${i}`" class="jdy2-history__row">
                  <span class="jdy2-history__label">第 {{ c.row }} 行 · {{ label(c.code, c.label) }}</span>
                  <span class="jdy2-history__before">{{ value(c.type, c.code, c.before, c.before_truncated) }}</span>
                  <span class="jdy2-history__arrow">→</span>
                  <span class="jdy2-history__after">{{ value(c.type, c.code, c.after, c.after_truncated) }}</span>
                </div>
                <div v-if="s.cells_omitted" class="jdy2-history__row">另有 {{ s.cells_omitted }} 处单元格变化未逐条记录</div>
              </div>
            </div>
          </ElTimelineItem>
        </ElTimeline>
        <ElPagination
          v-if="total > PER_PAGE"
          class="jdy2-history__pager"
          layout="prev, pager, next"
          size="small"
          :total="total"
          :page-size="PER_PAGE"
          :current-page="pageNo"
          @current-change="load"
        />
      </div>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
.jdy2-history-entry {
  display: flex;
  justify-content: flex-end;
  margin-bottom: -8px;
}

.jdy2-history {
  min-height: 200px;
  padding-right: 4px;
}

.jdy2-history__head {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.jdy2-history__actor {
  font-weight: 500;
  color: var(--el-text-color-primary);
}

.jdy2-history__source,
.jdy2-history__note {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.jdy2-history__summary {
  margin-top: 4px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  word-break: break-all;
}

.jdy2-history__detail {
  margin-top: 6px;
  padding: 8px 10px;
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
}

.jdy2-history__row {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  padding: 3px 0;
  font-size: 13px;
  line-height: 1.5;
  word-break: break-all;
}

.jdy2-history__label {
  min-width: 90px;
  color: var(--el-text-color-secondary);
}

.jdy2-history__before {
  color: var(--el-color-danger);
  text-decoration: line-through;
}

.jdy2-history__after {
  color: var(--el-color-success);
}

.jdy2-history__arrow {
  color: var(--el-text-color-placeholder);
}

.jdy2-history__subform {
  margin-top: 6px;
}

.jdy2-history__subform-title {
  font-size: 13px;
  font-weight: 500;
}

.jdy2-history__error {
  color: var(--el-color-danger);
  font-size: 13px;
}

.jdy2-history__pager {
  margin-top: 12px;
  justify-content: center;
}
</style>
