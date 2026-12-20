<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElButton } from 'element-plus';
import type { AiPendingAction } from '@/service/api/ai-actions';
import CardShell from './card-shell.vue';
import SettledLine from './settled-line.vue';
import {
  type DiffRow,
  actionState,
  columnsOf,
  dangerText,
  diffRows,
  impactText,
  isDeleting,
  settledText,
} from './action-view';

/**
 * 确认执行卡：AI 要动数据 / 规则 / 记忆之前先摆出来，点了「确认执行」才真的做。
 * 删除类再多问一次。处理完收成一行。
 */
defineOptions({ name: 'AiStudioActionCard' });

const props = defineProps<{ action: AiPendingAction }>();
const emit = defineEmits<{ confirm: []; reject: [] }>();

const ROWS_SHOWN = 5;
const now = ref(Date.now());
const asking = ref(false);
/** 按下去就锁住，等状态变了再放开：双击只交一次 */
const locked = ref(false);
const all = ref(false);
let timer: number | undefined;

const state = computed(() => actionState(props.action, now.value));
const danger = computed(() => isDeleting(props.action));
const rows = computed(() => diffRows(props.action));
const columns = computed(() => columnsOf(props.action));
const visible = computed(() => (all.value ? rows.value : rows.value.slice(0, ROWS_SHOWN)));
/** 只有一条，或者是修改：竖着摆「项目 / 改前 / 改后」；多条新增或删除：横着摆成表 */
const updating = computed(() => rows.value.some((r) => r.kind === 'update'));
const upright = computed(() => rows.value.length === 1 || updating.value);
const hidden = computed(() => Math.max(0, (props.action.preview?.total ?? 0) - visible.value.length));
const tone = computed(() => {
  if (state.value === 'done') return 'ok';
  if (state.value === 'failed') return 'fail';
  return state.value === 'expired' ? 'warn' : 'off';
});

/** 修改时只摆变了的；一项都没变就全摆出来，别给一张空表 */
function shownCells(row: DiffRow) {
  const changed = row.cells.filter((c) => c.changed);
  return row.kind === 'update' && changed.length ? changed : row.cells;
}

function arm() {
  window.clearTimeout(timer);
  now.value = Date.now();
  const until = props.action.expires_at ? Date.parse(props.action.expires_at) : Number.NaN;
  if (props.action.status !== 'pending' || Number.isNaN(until) || until <= now.value) return;
  timer = window.setTimeout(arm, Math.min(until - now.value + 200, 60 * 1000));
}

watch(
  () => [props.action.status, props.action.expires_at, props.action] as const,
  () => {
    locked.value = false;
    if (props.action.status !== 'pending') asking.value = false;
    arm();
  },
  { immediate: true },
);
onBeforeUnmount(() => window.clearTimeout(timer));

function onConfirm() {
  if (locked.value || state.value !== 'pending') return;
  if (danger.value && !asking.value) {
    asking.value = true;
    return;
  }
  locked.value = true;
  emit('confirm');
}

function onReject() {
  if (locked.value || state.value !== 'pending') return;
  locked.value = true;
  emit('reject');
}
</script>

<template>
  <CardShell
    v-if="state === 'pending' || state === 'executing'"
    :title="action.title"
    :meta="impactText(action)"
    :tone="danger ? 'danger' : 'normal'"
  >
    <p v-if="action.summary" class="act__summary">{{ action.summary }}</p>

    <template v-if="rows.length">
      <table v-if="upright" class="act__table">
        <thead>
          <tr>
            <th>项目</th>
            <template v-if="updating">
              <th>改前</th>
              <th>改后</th>
            </template>
            <th v-else>{{ rows[0].kind === 'add' ? '新增内容' : '将删除的内容' }}</th>
          </tr>
        </thead>
        <tbody>
          <template v-for="(row, i) in visible" :key="i">
            <tr v-if="rows.length > 1">
              <td :colspan="3" class="act__row-title">{{ row.title || `第 ${i + 1} 条` }}</td>
            </tr>
            <tr v-for="cell in shownCells(row)" :key="cell.label">
              <td class="act__label">{{ cell.label }}</td>
              <template v-if="updating">
                <td class="act__old">{{ row.kind === 'add' ? '' : cell.before }}</td>
                <td class="act__new">{{ row.kind === 'remove' ? '（删除）' : cell.after }}</td>
              </template>
              <td v-else>{{ row.kind === 'add' ? cell.after : cell.before }}</td>
            </tr>
          </template>
        </tbody>
      </table>

      <div v-else class="act__scroll">
        <table class="act__table is-wide">
          <thead>
            <tr>
              <th v-for="column in columns" :key="column.key">{{ column.label }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, i) in visible" :key="i">
              <td v-for="cell in row.cells" :key="cell.label" :title="row.kind === 'add' ? cell.after : cell.before">
                {{ row.kind === 'add' ? cell.after : cell.before }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <button v-if="!all && rows.length > ROWS_SHOWN" type="button" class="act__more" @click="all = true">
        再看 {{ rows.length - ROWS_SHOWN }} 条
      </button>
      <div v-else-if="hidden > 0" class="act__hint">还有 {{ hidden }} 条没有列出来，会一起处理</div>
    </template>

    <ul v-if="action.preview?.notes?.length" class="act__notes">
      <li v-for="(note, i) in action.preview.notes" :key="i">{{ note }}</li>
    </ul>

    <div v-if="asking && state === 'pending'" class="act__ask" role="alert">{{ dangerText(action) }}</div>

    <template #footer>
      <template v-if="state === 'executing'">
        <ElButton size="small" :type="danger ? 'danger' : 'primary'" loading>正在执行</ElButton>
      </template>
      <template v-else-if="asking">
        <ElButton size="small" type="danger" :loading="locked" @click="onConfirm">
          {{ action.kind === 'demo_clear' ? '确定清除' : '确定删除' }}
        </ElButton>
        <ElButton size="small" :disabled="locked" @click="asking = false">再想想</ElButton>
      </template>
      <template v-else>
        <ElButton size="small" :type="danger ? 'danger' : 'primary'" :loading="locked" @click="onConfirm">
          确认执行
        </ElButton>
        <ElButton size="small" :disabled="locked" @click="onReject">取消</ElButton>
      </template>
    </template>
  </CardShell>

  <SettledLine v-else :text="settledText(action, state)" :tone="tone">
    <div v-if="state === 'expired'" class="act__again">要继续的话，把刚才的要求再说一遍</div>
  </SettledLine>
</template>

<style scoped lang="scss">
.act__summary {
  margin: 0 0 10px;
}

.act__row-title {
  background: var(--el-fill-color-lighter);
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.act__scroll {
  overflow-x: auto;
  scrollbar-width: thin;
}

.act__table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
  line-height: 1.5;

  th,
  td {
    padding: 5px 8px;
    border: 1px solid var(--el-border-color-lighter);
    text-align: left;
    vertical-align: top;
    overflow-wrap: anywhere;
  }

  th {
    background: var(--el-fill-color-light);
    font-weight: 500;
    color: var(--el-text-color-secondary);
  }

  &.is-wide {
    th,
    td {
      max-width: 180px;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
  }
}

.act__label {
  width: 30%;
  color: var(--el-text-color-secondary);
}

.act__old {
  color: var(--el-text-color-secondary);
}

.act__new {
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.act__more {
  margin-top: 6px;
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-color-primary);
  font: inherit;
  cursor: pointer;
}

.act__hint,
.act__again {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.act__again {
  margin-top: 0;
  padding-left: 20px;
}

.act__notes {
  margin: 10px 0 0;
  padding-left: 18px;
  list-style: disc;
  color: var(--el-text-color-secondary);
}

.act__ask {
  margin-top: 10px;
  font-weight: 600;
  color: var(--el-color-danger);
}
</style>
