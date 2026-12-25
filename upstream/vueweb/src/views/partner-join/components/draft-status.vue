<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElDialog } from 'element-plus';
import { formatTime } from '@/service/api/partner-flow';
import type { DraftAutosave } from './use-draft-autosave';

/** 保存状态：一行字 + 两个人同时填时的对比框 */
defineOptions({ name: 'PartnerDraftStatus' });

const props = defineProps<{ auto: DraftAutosave }>();
const a = props.auto;

const clock = computed(() => String(a.savedAt.value ?? '').slice(11, 19));
const view = computed<{ kind: 'muted' | 'ok' | 'bad'; text: string }>(() => {
  switch (a.state.value) {
    case 'dirty':
      return { kind: 'muted', text: '有修改，停下几秒后自动保存' };
    case 'saving':
      return { kind: 'muted', text: '正在保存…' };
    case 'saved':
      if (a.fresh.value) return { kind: 'ok', text: `已自动保存${clock.value ? ` ${clock.value}` : ''}` };
      return { kind: 'muted', text: `上次保存 ${formatTime(a.savedAt.value)}` };
    case 'offline':
      return { kind: 'bad', text: '没有保存上：连不上服务器，可能是网络断了。内容还在这个页面里，恢复后会自动再存，先不要关闭页面' };
    case 'failed':
      return { kind: 'bad', text: `没有保存上：${a.reason.value}` };
    case 'conflict':
      return { kind: 'bad', text: '你的修改没有保存：这份申请刚被另一个人（或你在别处打开的页面）改过' };
    case 'closed':
      return { kind: 'bad', text: `你的修改没有保存：${a.reason.value}。请点「刷新」看最新进度` };
    default:
      return { kind: 'muted', text: '填写的内容会自动保存' };
  }
});

const open = ref(false);
watch(
  () => a.state.value,
  (s) => {
    open.value = s === 'conflict';
  },
);

function theirs() {
  open.value = false;
  a.useTheirs();
}
function mine() {
  open.value = false;
  a.useMine();
}
</script>

<template>
  <div class="pds" :class="`is-${view.kind}`" role="status" aria-live="polite">
    <span>{{ view.text }}</span>
    <ElButton v-if="a.state.value === 'offline' || a.state.value === 'failed'" link type="primary" size="small" @click="a.flush()">重试</ElButton>
    <ElButton v-if="a.state.value === 'conflict'" link type="primary" size="small" @click="open = true">选择用哪一份</ElButton>

    <ElDialog v-model="open" title="这份申请刚被改过" width="min(640px, 96vw)" append-to-body :close-on-click-modal="false">
      <p class="pds-p">
        {{ a.other.value.by || '另一个人（或你在别处打开的页面）' }}
        <template v-if="a.other.value.at">在 {{ formatTime(a.other.value.at) }} </template>保存过。你的修改还没有保存，请选择用哪一份。
      </p>
      <p v-if="a.comparing.value" class="pds-p">正在读取对方保存的内容…</p>
      <p v-else-if="a.reason.value" class="pds-p">
        {{ a.reason.value }}
        <ElButton link type="primary" @click="a.loadTheirs()">重试</ElButton>
      </p>
      <table v-else-if="a.diffs.value.length" class="pds-table">
        <thead>
          <tr>
            <th>不同的地方</th>
            <th>我填的</th>
            <th>已保存的</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="d in a.diffs.value" :key="d.label">
            <td>{{ d.label }}</td>
            <td>{{ d.mine }}</td>
            <td>{{ d.theirs }}</td>
          </tr>
        </tbody>
      </table>
      <p v-else class="pds-p">两份内容一样，选哪个都行。</p>
      <template #footer>
        <ElButton :disabled="!a.canChoose.value" @click="theirs">用已保存的</ElButton>
        <ElButton type="primary" :disabled="!a.canChoose.value" @click="mine">用我填的覆盖</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.pds {
  display: flex;
  flex: 1;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  min-width: 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pds.is-ok {
  color: var(--el-color-success);
}

.pds.is-bad {
  color: var(--el-color-danger);
}

.pds-p {
  margin: 0 0 12px;
  line-height: 1.7;
}

.pds-table {
  width: 100%;
  font-size: 13px;
  border-collapse: collapse;
}

.pds-table th,
.pds-table td {
  padding: 8px;
  text-align: left;
  vertical-align: top;
  word-break: break-word;
  border: 1px solid var(--el-border-color-lighter);
}
</style>
