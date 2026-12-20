<script setup lang="ts">
import { computed, reactive } from 'vue';
import { ElIcon } from 'element-plus';
import { ArrowRight, Check, Close, Loading, Minus } from '@element-plus/icons-vue';
import type { AiToolRunStep } from '@/service/api/ai-tools';
import { WF_NODE_METAS } from './model';

/**
 * 工作流一次运行的执行过程：每个节点一行（状态、用了什么模型、花了多少、多久），点开看这一步的输入、输出和依据。
 * 测试页（边跑边刷新）、运行记录、节点设置里的「上次运行」都用它。
 */

defineOptions({ name: 'WfRunSteps' });

const props = withDefaults(
  defineProps<{
    steps: AiToolRunStep[];
    /** 还在跑：最后补一行「后面的步骤排队中」 */
    running?: boolean;
    /** 一共有几个要干活的节点（带条件分支时实际走到的可能更少） */
    total?: number;
    /** 变量名 → 给人看的名称；不传就显示标识 */
    labelOf?: (nodeId: string, key: string) => string;
    /** 每一步带「只重跑这一步」 */
    rerunnable?: boolean;
    /** 正在单独重跑的节点 */
    rerunning?: string | null;
    /** 单独重跑过的节点（结果不是整次运行里的） */
    rerunDone?: string[];
    /** 旁边有画布：带「在画布上查看这个节点」 */
    locatable?: boolean;
  }>(),
  { running: false, total: 0, labelOf: undefined, rerunnable: false, rerunning: null, rerunDone: () => [], locatable: false },
);

const emit = defineEmits<{
  (e: 'rerun', step: AiToolRunStep): void;
  (e: 'locate', nodeId: string): void;
}>();

const toggled = reactive<Record<string, boolean>>({});

function isOpen(s: AiToolRunStep): boolean {
  // 失败的默认展开，其余默认收起
  return toggled[s.node_id] ?? s.status === 'failed';
}

function toggle(s: AiToolRunStep) {
  toggled[s.node_id] = !isOpen(s);
}

function text(v: unknown): string {
  if (v === null || v === undefined || v === '') return '（空）';
  if (typeof v === 'boolean') return v ? '是' : '否';
  if (Array.isArray(v)) {
    if (!v.length) return '（空）';
    return v.every((x) => x && typeof x === 'object') ? JSON.stringify(v, null, 2) : v.map(String).join('、');
  }
  if (typeof v === 'object') return JSON.stringify(v, null, 2);
  return String(v);
}

function label(s: AiToolRunStep, key: string): string {
  return props.labelOf?.(s.node_id, key) || key;
}

function clip(s: string, max: number): string {
  return s.length > max ? `${s.slice(0, max)}…` : s;
}

/** 收起时的一句话 */
function summary(s: AiToolRunStep): string {
  if (s.status === 'running') return '正在处理…';
  if (s.status === 'skipped') return '这次没走到，跳过';
  if (s.status === 'failed') return s.error || '失败';
  if (s.node_type === 'condition') return `走了「${s.outputs?.branch_name || (s.outputs?.branch === 'else' ? '否则' : s.outputs?.branch) || '—'}」`;
  if (s.node_type === 'knowledge') {
    const names = s.outputs?.names ?? [];
    return names.length ? `取到 ${names.length} 份资料` : '没有取到资料';
  }
  const values = Object.entries(s.outputs?.values ?? {});
  if (!values.length) return '没有产出';
  return clip(values.map(([k, v]) => `${label(s, k)}：${clip(text(v).replace(/\s+/g, ' '), 24)}`).join('；'), 90);
}

function meta(s: AiToolRunStep): string {
  if (s.status === 'skipped' || s.status === 'running') return '';
  const parts: string[] = [];
  if (s.model) parts.push(s.model);
  parts.push(s.points > 0 ? `${s.points} 点` : '不花额度');
  parts.push(s.duration_ms >= 100 ? `${(s.duration_ms / 1000).toFixed(1)} 秒` : '瞬间');
  return parts.join(' · ');
}

function valueRows(s: AiToolRunStep): { key: string; label: string; value: string; note: string; confidence: string }[] {
  const o = s.outputs ?? {};
  const explain = o.explain && !Array.isArray(o.explain) ? o.explain : {};
  return Object.entries(o.values ?? {}).map(([k, v]) => {
    const c = o.confidence?.[k];
    return { key: k, label: label(s, k), value: text(v), note: o.evidence?.[k] || explain[k] || '', confidence: typeof c === 'number' && s.node_type === 'llm' ? `${Math.round(c * 100)}%` : '' };
  });
}

function branchRows(s: AiToolRunStep): { branch: string; matched: boolean; why: string }[] {
  return Array.isArray(s.outputs?.explain) ? s.outputs.explain : [];
}

const pending = computed(() => {
  if (!props.running) return 0;
  return Math.max(0, props.total - props.steps.length);
});
</script>

<template>
  <ol class="rs">
    <li v-for="s in steps" :key="s.node_id" class="rs-step" :class="[`is-${s.status}`, { 'is-open': isOpen(s) }]">
      <button type="button" class="rs-head" :aria-expanded="isOpen(s)" @click="toggle(s)">
        <span class="rs-dot" aria-hidden="true">
          <ElIcon v-if="s.status === 'running'" class="rs-spin"><Loading /></ElIcon>
          <ElIcon v-else-if="s.status === 'succeeded'"><Check /></ElIcon>
          <ElIcon v-else-if="s.status === 'failed'"><Close /></ElIcon>
          <ElIcon v-else><Minus /></ElIcon>
        </span>
        <span class="rs-main">
          <span class="rs-title">
            <span class="rs-name">{{ s.node_name }}</span>
            <span class="rs-type">{{ WF_NODE_METAS[s.node_type]?.label ?? s.node_type }}</span>
            <span v-if="rerunDone.includes(s.node_id)" class="atx-tag atx-tag--blue">单独重跑的结果</span>
          </span>
          <span class="rs-summary">{{ summary(s) }}</span>
        </span>
        <span class="rs-meta">{{ meta(s) }}</span>
        <ElIcon class="rs-arrow"><ArrowRight /></ElIcon>
      </button>

      <div v-if="isOpen(s)" class="rs-body">
        <p v-if="s.error" class="rs-error" role="alert">{{ s.error }}</p>

        <template v-if="Object.keys(s.inputs ?? {}).length">
          <h5 class="rs-h">这一步拿到的</h5>
          <dl class="rs-kv">
            <template v-for="(v, k) in s.inputs" :key="k">
              <dt>{{ k }}</dt>
              <dd>{{ v || '（空）' }}</dd>
            </template>
          </dl>
        </template>

        <template v-if="s.node_type === 'condition' && branchRows(s).length">
          <h5 class="rs-h">判断过程</h5>
          <ul class="rs-branches">
            <li v-for="(b, i) in branchRows(s)" :key="i" :class="{ 'is-hit': b.matched }">
              <b>{{ b.branch }}</b>
              {{ b.matched ? '成立' : '不成立' }}
              <span v-if="b.why">：{{ b.why }}</span>
            </li>
          </ul>
        </template>

        <template v-if="valueRows(s).length">
          <h5 class="rs-h">这一步给出的</h5>
          <dl class="rs-kv">
            <template v-for="r in valueRows(s)" :key="r.key">
              <dt>
                {{ r.label }}
                <small v-if="r.confidence">把握 {{ r.confidence }}</small>
              </dt>
              <dd>
                {{ r.value }}
                <small v-if="r.note">{{ s.node_type === 'transform' ? '算法' : '依据' }}：{{ r.note }}</small>
              </dd>
            </template>
          </dl>
        </template>

        <p v-if="s.outputs?.names?.length" class="rs-line">
          <b>取到的资料</b>
          {{ s.outputs.names.join('、') }}
        </p>
        <p v-if="s.outputs?.notes" class="rs-line">
          <b>模型备注</b>
          {{ s.outputs.notes }}
        </p>
        <ul v-if="s.outputs?.warnings?.length" class="rs-warnings">
          <li v-for="(w, i) in s.outputs.warnings" :key="i">{{ w }}</li>
        </ul>

        <div v-if="locatable || rerunnable" class="rs-actions">
          <button v-if="locatable" type="button" class="atx-link" @click="emit('locate', s.node_id)">在画布上查看这个节点</button>
          <button v-if="rerunnable && s.status !== 'skipped' && s.status !== 'running'" type="button" class="atx-link" :disabled="rerunning !== null" @click="emit('rerun', s)">
            {{ rerunning === s.node_id ? '正在重跑…' : '只重跑这一步' }}
          </button>
        </div>
      </div>
    </li>

    <li v-if="pending" class="rs-step is-pending">
      <div class="rs-head">
        <span class="rs-dot" aria-hidden="true" />
        <span class="rs-main">
          <span class="rs-summary">后面最多还有 {{ pending }} 步</span>
        </span>
      </div>
    </li>
  </ol>
</template>

<style scoped lang="scss">
.rs {
  padding: 0;
  margin: 0;
  list-style: none;
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);
}

.rs-step {
  & + & {
    border-top: 1px solid var(--at-line-soft);
  }
}

.rs-head {
  display: flex;
  gap: 12px;
  align-items: center;
  width: 100%;
  min-height: 52px;
  padding: 8px 14px;
  font: inherit;
  color: inherit;
  text-align: left;
  background: none;
  border: none;
  border-radius: var(--at-radius-sm);

  &:is(button) {
    cursor: pointer;

    &:hover {
      background: var(--at-fill);
    }

    &:focus-visible {
      outline: 2px solid var(--at-blue);
      outline-offset: -2px;
    }
  }
}

.rs-dot {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 22px;
  font-size: 13px;
  color: var(--at-faint);
  background: var(--at-fill-strong);
  border-radius: 50%;

  .is-succeeded & {
    color: var(--at-green);
    background: var(--at-green-soft);
  }

  .is-failed & {
    color: #fff;
    background: var(--at-red);
  }

  .is-running & {
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
  }

  .is-pending & {
    background: none;
    border: 1.5px dashed #c3cad5;
  }
}

.rs-spin {
  animation: rs-rotate 1s linear infinite;
}

.rs-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.rs-title {
  display: flex;
  gap: 8px;
  align-items: center;
  min-width: 0;
}

.rs-name {
  overflow: hidden;
  font-size: 14px;
  font-weight: 500;
  color: var(--at-ink);
  text-overflow: ellipsis;
  white-space: nowrap;

  .is-skipped & {
    font-weight: 400;
    color: var(--at-muted);
  }
}

.rs-type {
  flex: 0 0 auto;
  font-size: 12px;
  color: var(--at-faint);
}

.rs-summary {
  overflow: hidden;
  font-size: 13px;
  color: var(--at-muted);
  text-overflow: ellipsis;
  white-space: nowrap;

  .is-failed & {
    color: var(--at-red);
  }

  .is-open & {
    display: none;
  }
}

.rs-meta {
  flex: 0 0 auto;
  font-size: 12px;
  color: var(--at-faint);
  white-space: nowrap;
}

.rs-arrow {
  flex: 0 0 auto;
  font-size: 13px;
  color: var(--at-faint);
  transition: transform 0.2s var(--at-ease);

  .is-open & {
    transform: rotate(90deg);
  }
}

.rs-body {
  padding: 2px 14px 14px 48px;
}

.rs-h {
  margin: 10px 0 6px;
  font-size: 12px;
  font-weight: 500;
  color: var(--at-faint);
}

.rs-kv {
  display: grid;
  grid-template-columns: minmax(84px, 0.32fr) minmax(0, 1fr);
  gap: 6px 12px;
  margin: 0;
  font-size: 13px;
  line-height: 1.6;

  dt {
    color: var(--at-muted);
    overflow-wrap: anywhere;
  }

  dd {
    margin: 0;
    color: var(--at-ink);
    white-space: pre-wrap;
    overflow-wrap: anywhere;
  }

  small {
    display: block;
    font-size: 12px;
    color: var(--at-faint);
  }
}

.rs-branches {
  padding: 0;
  margin: 0;
  font-size: 13px;
  line-height: 1.7;
  color: var(--at-muted);
  list-style: none;

  b {
    margin-right: 4px;
    font-weight: 500;
  }

  .is-hit {
    color: var(--at-ink);
  }
}

.rs-line {
  margin: 10px 0 0;
  font-size: 13px;
  line-height: 1.6;
  color: var(--at-text);

  b {
    margin-right: 8px;
    font-weight: 500;
    color: var(--at-muted);
  }
}

.rs-error {
  margin: 4px 0 0;
  font-size: 13px;
  line-height: 1.6;
  color: var(--at-red);
}

.rs-warnings {
  padding: 8px 12px 8px 28px;
  margin: 10px 0 0;
  font-size: 13px;
  line-height: 1.6;
  color: var(--at-amber);
  background: var(--at-amber-soft);
  border-radius: var(--at-radius-sm);
}

.rs-actions {
  display: flex;
  gap: 16px;
  margin-top: 12px;

  .atx-link {
    font-weight: 400;
  }
}

@keyframes rs-rotate {
  to {
    transform: rotate(360deg);
  }
}

@media (prefers-reduced-motion: reduce) {
  .rs-spin {
    animation: none;
  }
}
</style>
