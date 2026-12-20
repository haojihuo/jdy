<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElAlert, ElButton, ElEmpty, ElMessage, ElMessageBox, ElOption, ElProgress, ElSelect, ElTag, ElTooltip } from 'element-plus';
import { CircleCheck, CircleClose, Clock, Loading, Refresh, VideoPlay } from '@element-plus/icons-vue';
import {
  type HsPipelineOverview,
  type HsPipelineRun,
  type HsPipelineStep,
  type HsPipelineStepName,
  cancelHsPipeline,
  publishHsPipeline,
  fetchHsPipeline,
  fetchHsPipelineRun,
  hsNotifyError,
  rerunHsPipeline,
  startHsPipeline,
} from '@/service/api/hardsys';
import type { PmState } from '../composables/use-pm';

/**
 * 右栏「开发」（第 4 批 a）：
 *  - 原型已批准、没跑过：一个按钮「开始开发」
 *  - 跑的时候：七步步骤条（代码规格 → 后端 → 前端 → 装配 → 自检 → 部署沙箱 → 交付）+ 当前心跳文案 + 实时日志（来自 log 事件）
 *  - 失败 / 卡住 / 取消：报错 + 「从这一步重跑」；成功：去「输出」看版本
 */
const props = defineProps<{ systemId: number; pm: PmState }>();
const emit = defineEmits<{ (e: 'open-tab', tab: string): void }>();

const ov = ref<HsPipelineOverview | null>(null);
const run = ref<HsPipelineRun | null>(null);
const selectedId = ref<number | null>(null);
const loading = ref(false);
const starting = ref(false);
const acting = ref(false);
const rerunFrom = ref<HsPipelineStepName>('spec');
const logRef = ref<HTMLElement | null>(null);

const live = computed(() => props.pm.pipeline);
const liveBusy = computed(() => props.pm.pipelineBusy.value);
const protoApproved = computed(() => props.pm.proto.status === 'approved' || !!ov.value?.can_start);
const logs = computed(() => props.pm.logs.value.slice(-300));

const STATUS: Record<string, { text: string; type: 'success' | 'info' | 'warning' | 'danger' | 'primary' }> = {
  queued: { text: '排队中', type: 'info' },
  running: { text: '开发中', type: 'primary' },
  stuck: { text: '卡住', type: 'warning' },
  failed: { text: '失败', type: 'danger' },
  succeeded: { text: '已交付', type: 'success' },
  cancelled: { text: '已取消', type: 'info' },
  awaiting_publish: { text: '待确认发布', type: 'warning' },
};

const STEP_HINT: Record<string, string> = {
  spec: '把计划书 + 原型规格压成实体 / 字段 / 接口 / 权限点',
  backend: '每个实体：迁移 + 模型 + 控制器 + 测试（并行）',
  frontend: '每页原型 → 真页面（接 @/hs 接口；禁 @/proto）',
  assemble: 'base-kit + 生成物 → git 提交',
  selfcheck: '锁定文件 / php -l + pint / 路由 ↔ 权限点 / vue-tsc / vite / phpunit，失败回修 ≤ 2 轮',
  deploy: '沙箱部署 + 冒烟（匿名 401 / 超管 200 / 员工 403）',
  deliver: '记版本、切 current_version、通知',
};

async function load(selectLatest = false) {
  loading.value = true;
  try {
    const r = await fetchHsPipeline(props.systemId);
    ov.value = r;
    if (!r.items.length) {
      run.value = null;
      selectedId.value = null;
      return;
    }
    if (selectLatest || !selectedId.value || !r.items.some((x) => x.id === selectedId.value)) {
      selectedId.value = r.current?.id ?? r.items[0].id;
      run.value = r.current && r.current.id === selectedId.value ? r.current : null;
    }
    if (!run.value || run.value.id !== selectedId.value) await loadOne();
    else syncRerunFrom();
  } catch (err) {
    hsNotifyError(err, '加载流水线失败');
  } finally {
    loading.value = false;
  }
}

async function loadOne() {
  if (!selectedId.value) return;
  try {
    const r = await fetchHsPipelineRun(props.systemId, selectedId.value);
    run.value = r.run;
    syncRerunFrom();
  } catch (err) {
    hsNotifyError(err, '加载失败');
  }
}

function syncRerunFrom() {
  const r = run.value;
  if (!r) return;
  const failed = r.steps.find((s) => s.status === 'failed');
  rerunFrom.value = (failed?.name ?? r.step) as HsPipelineStepName;
}

// 事件驱动刷新：状态 / 步骤切换时拉详情；忙时每个心跳不拉（心跳文案直接用 live.message）
let lastKey = '';
watch(
  () => [props.pm.signals.pipeline, live.value.status, live.value.step, live.value.stepStatus, live.value.id] as const,
  ([, st, step, stepStatus, id]) => {
    const key = `${id}|${st}|${step}|${stepStatus}`;
    if (key !== lastKey) {
      lastKey = key;
      load(true);
    }
  },
  { immediate: true },
);
watch(selectedId, (v, old) => {
  if (v && v !== old) loadOne();
});
watch(
  () => logs.value.length,
  () => {
    nextTick(() => {
      const el = logRef.value;
      if (el) el.scrollTop = el.scrollHeight;
    });
  },
);

async function start() {
  try {
    await ElMessageBox.confirm('按已批准的原型与计划书生成全部后端 / 前端代码，自检通过后部署到沙箱。全程十几分钟到一小时，可以先去忙别的。', '开始开发', { type: 'info', confirmButtonText: '开始', cancelButtonText: '取消' });
  } catch {
    return;
  }
  starting.value = true;
  try {
    const r = await startHsPipeline(props.systemId);
    ElMessage.success(`v${r.run.version} 开发已开始`);
    await props.pm.nudge();
    await load(true);
  } catch (err) {
    hsNotifyError(err, '启动失败');
  } finally {
    starting.value = false;
  }
}

async function rerun() {
  if (!run.value) return;
  acting.value = true;
  try {
    const r = await rerunHsPipeline(props.systemId, run.value.id, rerunFrom.value);
    run.value = r.run;
    ElMessage.success(`从「${stepLabel(rerunFrom.value)}」重跑`);
    await props.pm.nudge();
  } catch (err) {
    hsNotifyError(err, '重跑失败');
  } finally {
    acting.value = false;
  }
}

/**
 * 确认发布（审计 Z-094）：代码是模型写的，自检通过后控制面不再自动部署，停在「待确认发布」。
 * 这里是那一步的人工确认；确认前提醒先去「输出」看改动和自检报告。
 */
async function publish() {
  if (!run.value) return;
  try {
    await ElMessageBox.confirm(
      `确认把 v${run.value.version} 部署上线？建议先在「输出」里看过代码改动和自检报告。部署后有权限的成员就能用到这一版。`,
      '确认发布',
      { type: 'warning', confirmButtonText: '确认发布', cancelButtonText: '再看看' },
    );
  } catch {
    return;
  }
  acting.value = true;
  try {
    const r = await publishHsPipeline(props.systemId, run.value.id);
    run.value = r.run;
    ElMessage.success(`v${r.run.version} 已确认，开始部署`);
    await props.pm.nudge();
    await load(true);
  } catch (err) {
    hsNotifyError(err, '确认发布失败');
  } finally {
    acting.value = false;
  }
}

async function cancel() {
  if (!run.value) return;
  try {
    await ElMessageBox.confirm('标记为取消后 worker 里正在跑的这一步会在结束时丢弃结果；已完成的步骤保留，可「从这一步重跑」。', '取消开发', { type: 'warning', confirmButtonText: '取消开发', cancelButtonText: '再等等' });
  } catch {
    return;
  }
  acting.value = true;
  try {
    const r = await cancelHsPipeline(props.systemId, run.value.id);
    run.value = r.run;
    await props.pm.nudge();
  } catch (err) {
    hsNotifyError(err, '操作失败');
  } finally {
    acting.value = false;
  }
}

function stepLabel(name: string) {
  return ov.value?.steps.find((s) => s.name === name)?.label ?? run.value?.steps.find((s) => s.name === name)?.label ?? name;
}
function stepIcon(s: HsPipelineStep) {
  if (s.status === 'ok') return CircleCheck;
  if (s.status === 'failed') return CircleClose;
  if (s.status === 'running') return Loading;
  return Clock;
}
function fmtMs(ms?: number | null) {
  if (!ms) return '';
  return ms >= 60_000 ? `${Math.floor(ms / 60_000)}m${Math.round((ms % 60_000) / 1000)}s` : `${(ms / 1000).toFixed(1)}s`;
}
function fmtTokens(n?: number | null) {
  return n ? `${(n / 1000).toFixed(1)}k tok` : '';
}
const rerunOptions = computed(() => {
  const r = run.value;
  if (!r) return [];
  // 只能从「之前都成功」的步骤开始
  const out: Array<{ name: HsPipelineStepName; label: string }> = [];
  for (const s of r.steps) {
    out.push({ name: s.name, label: s.label });
    if (s.status !== 'ok') break;
  }
  return out;
});
const progress = computed(() => {
  const r = run.value;
  if (!r) return 0;
  if (r.status === 'succeeded') return 100;
  const ok = r.steps.filter((s) => s.status === 'ok').length;
  // 当前步算半格
  const running = r.steps.some((s) => s.status === 'running') ? 0.5 : 0;
  return Math.round(((ok + running) / r.steps.length) * 100);
});
</script>

<template>
  <div class="hs-dev-tab h-full flex flex-col overflow-hidden">
    <!-- 没跑过 -->
    <div v-if="!ov?.items.length && !liveBusy" class="h-full flex items-center justify-center">
      <ElEmpty :description="protoApproved ? '原型已批准，可以开始开发了' : '批准原型后，AI 会按原型把代码写出来、自检、部署到沙箱'">
        <ElButton v-if="protoApproved" type="primary" :icon="VideoPlay" :loading="starting" @click="start">开始开发</ElButton>
      </ElEmpty>
    </div>

    <template v-else>
      <!-- 工具条 -->
      <div class="shrink-0 flex flex-wrap items-center gap-8px border-b border-#ebeef5 px-12px py-8px">
        <ElSelect v-if="ov" v-model="selectedId" size="small" style="width: 200px">
          <ElOption v-for="r in ov.items" :key="r.id" :value="r.id" :label="`v${r.version} · ${STATUS[r.status]?.text ?? r.status}${r.from_step ? '（重跑）' : ''}`" />
        </ElSelect>
        <ElTag v-if="run" size="small" :type="STATUS[run.status]?.type ?? 'info'">{{ STATUS[run.status]?.text ?? run.status }}</ElTag>
        <ElTooltip v-if="run && run.repairs" :content="`自检回修 ${run.repairs} 轮${run.smoke_repairs ? `，冒烟回修 ${run.smoke_repairs} 轮` : ''}`" placement="bottom">
          <ElTag size="small" effect="plain" type="warning">回修 {{ run.repairs + run.smoke_repairs }}</ElTag>
        </ElTooltip>
        <span class="flex-1" />
        <ElButton size="small" :icon="Refresh" :loading="loading" @click="load()">刷新</ElButton>
        <ElButton v-if="run?.busy" size="small" type="danger" plain :loading="acting" @click="cancel">取消</ElButton>
        <ElButton v-if="ov?.can_start && !liveBusy" size="small" type="primary" :icon="VideoPlay" :loading="starting" @click="start">开发下一版</ElButton>
      </div>

      <div class="min-h-0 flex-1 overflow-y-auto p-12px">
        <!-- 进行中 -->
        <div v-if="run?.busy || liveBusy" class="mb-12px rounded-8px border border-#d9ecff bg-#f5f9ff p-12px">
          <div class="mb-6px flex items-center justify-between text-13px">
            <span class="font-500">v{{ run?.version ?? live.version }} · {{ stepLabel(live.step || run?.step || '') }}</span>
            <span class="text-#909399">{{ live.message || run?.message || '' }}</span>
          </div>
          <ElProgress :percentage="progress" :stroke-width="8" :show-text="false" :indeterminate="progress === 0" :duration="3" />
          <div v-if="run && run.heartbeat_age !== null && run.heartbeat_age > 120" class="mt-6px text-12px text-#e6a23c">
            已 {{ Math.round(run.heartbeat_age / 60) }} 分钟没有心跳；超过 {{ Math.round(run.stuck_after / 60) }} 分钟会自动标为「卡住」，之后可从这一步重跑。
          </div>
        </div>

        <ElAlert v-if="run && (run.status === 'failed' || run.status === 'stuck' || run.status === 'cancelled')" :type="run.status === 'stuck' ? 'warning' : 'error'" :closable="false" class="mb-12px" show-icon :title="`v${run.version} 在「${run.step_label}」${STATUS[run.status]?.text}`">
          <div class="whitespace-pre-wrap text-12px">{{ run.error }}</div>
          <div v-if="run.can_rerun" class="mt-8px flex items-center gap-8px">
            <span class="text-12px">从这一步重跑：</span>
            <ElSelect v-model="rerunFrom" size="small" style="width: 140px">
              <ElOption v-for="s in rerunOptions" :key="s.name" :value="s.name" :label="s.label" />
            </ElSelect>
            <ElButton size="small" type="primary" :loading="acting" @click="rerun">重跑</ElButton>
            <span class="text-12px text-#909399">之前的步骤保留结果；模型相关的步骤会重新调用模型。</span>
          </div>
        </ElAlert>
        <ElAlert v-if="run && (run.can_publish || run.status === 'awaiting_publish')" type="warning" :closable="false" class="mb-12px" show-icon :title="`v${run.version} 自检已通过，等待确认发布`">
          <div class="mt-4px flex flex-wrap items-center gap-8px text-12px">
            <span>确认之前这一版不会部署。请先查看代码改动与自检报告。</span>
            <ElButton size="small" text type="primary" @click="emit('open-tab', 'output')">看版本与自检报告 →</ElButton>
            <ElButton size="small" type="primary" :loading="acting" @click="publish">确认发布</ElButton>
          </div>
        </ElAlert>
        <ElAlert v-if="run?.status === 'succeeded'" type="success" :closable="false" class="mb-12px" show-icon :title="`v${run.version} 已交付并部署到沙箱`">
          <div class="mt-4px flex items-center gap-8px text-12px">
            <span>左侧栏打开这个系统就能用。</span>
            <ElButton size="small" text type="primary" @click="emit('open-tab', 'output')">看版本与自检报告 →</ElButton>
          </div>
        </ElAlert>

        <!-- 步骤条 -->
        <div v-if="run" class="rounded-8px border border-#ebeef5">
          <div v-for="s in run.steps" :key="s.name" class="hs-step flex items-start gap-10px border-b border-#f2f3f5 px-12px py-8px last:border-b-0" :class="`is-${s.status}`">
            <component :is="stepIcon(s)" class="mt-2px h-16px w-16px shrink-0 hs-step-icon" :class="{ 'is-loading': s.status === 'running' }" />
            <div class="min-w-0 flex-1">
              <div class="flex items-center gap-8px text-13px">
                <span class="font-500">{{ s.seq }}. {{ s.label }}</span>
                <span v-if="s.status === 'running'" class="text-12px text-#409eff">{{ live.message || run.message || '进行中' }}…</span>
                <span v-if="s.retries" class="text-12px text-#909399">重跑 {{ s.retries }} 次</span>
                <span class="flex-1" />
                <span v-if="s.tokens" class="text-12px text-#909399">{{ fmtTokens(s.tokens) }}</span>
                <span v-if="s.duration_ms" class="text-12px text-#909399">{{ fmtMs(s.duration_ms) }}</span>
              </div>
              <div class="text-12px text-#909399">{{ STEP_HINT[s.name] }}</div>
              <div v-if="s.status === 'ok' && s.output" class="mt-2px text-12px text-#606266">
                <template v-if="s.name === 'spec'">{{ s.output.entities }} 个实体 · {{ s.output.endpoints }} 个接口 · {{ s.output.permissions }} 个权限点</template>
                <template v-else-if="s.name === 'backend' || s.name === 'frontend'">{{ s.output.files }} 个文件</template>
                <template v-else-if="s.name === 'assemble'">{{ s.output.files }} 个文件 · commit {{ String(s.output.commit ?? '').slice(0, 8) }}</template>
                <template v-else-if="s.name === 'selfcheck'">
                  <ElTag v-for="c in (s.output.checks as Array<{ name: string; ok: boolean; ms: number }>) ?? []" :key="c.name" size="small" effect="plain" :type="c.ok ? 'success' : 'danger'" class="mr-4px">{{ c.name }} {{ fmtMs(c.ms) }}</ElTag>
                  <span v-if="s.output.repairs">回修 {{ s.output.repairs }} 轮</span>
                </template>
                <template v-else-if="s.name === 'deploy'">部署 #{{ s.output.deployment_id }} · 冒烟 {{ s.output.smoke }} 项</template>
                <template v-else-if="s.name === 'deliver'">版本 #{{ s.output.version_id }} · {{ s.output.files }} 个文件</template>
              </div>
              <div v-if="s.status === 'failed' && s.error" class="mt-2px whitespace-pre-wrap text-12px text-#f56c6c">{{ s.error }}</div>
            </div>
          </div>
        </div>

        <!-- 实时日志 -->
        <div v-if="run?.busy || liveBusy" class="mt-12px">
          <div class="mb-4px text-12px text-#909399">实时日志（完整日志在「控制台」）</div>
          <div ref="logRef" class="hs-log max-h-260px overflow-y-auto rounded-8px bg-#1e1e1e p-8px font-mono text-12px leading-18px text-#d4d4d4">
            <div v-for="l in logs" :key="l.id" :class="{ 'text-#e6a23c': l.level === 'warn', 'text-#f56c6c': l.level === 'error' }">{{ l.text }}</div>
            <div v-if="!logs.length" class="text-#808080">等待日志…</div>
          </div>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped>
.hs-step.is-ok .hs-step-icon {
  color: #67c23a;
}
.hs-step.is-failed .hs-step-icon {
  color: #f56c6c;
}
.hs-step.is-running .hs-step-icon {
  color: #409eff;
}
.hs-step.is-pending .hs-step-icon {
  color: #c0c4cc;
}
.hs-step-icon.is-loading {
  animation: hs-spin 1s linear infinite;
}
@keyframes hs-spin {
  to {
    transform: rotate(360deg);
  }
}
</style>
