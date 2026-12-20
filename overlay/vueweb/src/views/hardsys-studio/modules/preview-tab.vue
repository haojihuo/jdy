<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElEmpty, ElImage, ElInput, ElMessage, ElMessageBox, ElOption, ElProgress, ElSelect, ElTag, ElTooltip } from 'element-plus';
import { Check, Monitor, Refresh } from '@element-plus/icons-vue';
import {
  HS_PROTO_BUSY,
  type HsPrototype,
  type HsPrototypeBrief,
  approveHsPrototype,
  fetchHsPrototype,
  fetchHsPrototypeShot,
  fetchHsPrototypes,
  hsNotifyError,
  reviseHsPrototype,
  startHsPrototype,
} from '@/service/api/hardsys';
import { sendKeyHint, trySend } from '@/utils/jdy2-send-key';
import type { PmState } from '../composables/use-pm';

/**
 * 右栏「预览」（第 3 批）：
 *  - 没原型：计划书批准后一个按钮「生成原型」
 *  - 生成中：进度条 + 当前步骤（来自 prototype 事件）
 *  - 就绪：版本切换、评审分、按页截图墙（分数 + 问题）、「在真实外壳里预览」（新页签打开 hardsys_preview）、改原型、批准
 */
const props = defineProps<{ systemId: number; pm: PmState }>();
const router = useRouter();

const list = ref<HsPrototypeBrief[]>([]);
const currentId = ref<number | null>(null);
const proto = ref<HsPrototype | null>(null);
const loading = ref(false);
const starting = ref(false);
const approving = ref(false);
const revising = ref(false);
const note = ref('');
const shotUrls = ref<Record<string, string>>({});
const shotRole = ref('');

const planApproved = computed(() => props.pm.overview.value?.plan?.status === 'approved' || props.pm.status.value === 'approved' || !!props.pm.proto.status);
const live = computed(() => props.pm.proto);
const liveBusy = computed(() => props.pm.protoBusy.value);
const current = computed(() => proto.value);
const roles = computed(() => current.value?.roles ?? []);
const shots = computed(() => (current.value?.shots ?? []).filter((s) => !shotRole.value || s.role === shotRole.value));
const pageTitle = (key: string) => current.value?.pages.find((p) => p.key === key)?.title ?? key;
const minScore = 0.75;

const STATUS: Record<string, { text: string; type: 'success' | 'info' | 'warning' | 'danger' | 'primary' }> = {
  generating: { text: '生成中', type: 'primary' },
  building: { text: '构建中', type: 'primary' },
  shooting: { text: '截图中', type: 'primary' },
  judging: { text: '评审中', type: 'primary' },
  fixing: { text: '修正中', type: 'primary' },
  ready: { text: '待批准', type: 'warning' },
  approved: { text: '已批准', type: 'success' },
  failed: { text: '失败', type: 'danger' },
  superseded: { text: '旧版本', type: 'info' },
};

function revokeShots() {
  for (const u of Object.values(shotUrls.value)) URL.revokeObjectURL(u);
  shotUrls.value = {};
}

async function loadList(selectLatest = false) {
  try {
    const r = await fetchHsPrototypes(props.systemId);
    list.value = r.items;
    if (!list.value.length) {
      proto.value = null;
      currentId.value = null;
      return;
    }
    if (selectLatest || !currentId.value || !list.value.some((p) => p.id === currentId.value)) {
      currentId.value = r.current_prototype_id && list.value.some((p) => p.id === r.current_prototype_id) ? r.current_prototype_id : list.value[0].id;
    }
    await loadOne();
  } catch (err) {
    hsNotifyError(err, '加载原型失败');
  }
}

async function loadOne() {
  if (!currentId.value) return;
  loading.value = true;
  try {
    const r = await fetchHsPrototype(props.systemId, currentId.value);
    proto.value = r.prototype;
    if (!shotRole.value || !r.prototype.roles.some((x) => x.key === shotRole.value)) shotRole.value = r.prototype.roles[0]?.key ?? '';
    revokeShots();
    // 截图要带登录态，<img> 直连不行 → 逐张 blob
    for (const s of r.prototype.shots ?? []) {
      if (!s.ok) continue;
      fetchHsPrototypeShot(props.systemId, r.prototype.id, s.file)
        .then((u) => {
          shotUrls.value = { ...shotUrls.value, [s.file]: u };
        })
        .catch(() => undefined);
    }
  } finally {
    loading.value = false;
  }
}

// 事件驱动刷新：原型状态变化（generating → … → ready）时重拉；忙时只在状态切换时拉，不要每 2 秒拉详情
let lastStatus: string | null = null;
watch(
  () => [props.pm.signals.prototype, live.value.status, live.value.id] as const,
  ([, st, id]) => {
    if (st !== lastStatus || (id && id !== currentId.value && !HS_PROTO_BUSY.includes(st as never))) {
      lastStatus = st;
      loadList(true);
    }
  },
  { immediate: true },
);
watch(currentId, (v, old) => {
  if (v && v !== old) loadOne();
});
onBeforeUnmount(revokeShots);

async function start() {
  starting.value = true;
  try {
    await startHsPrototype(props.systemId);
    ElMessage.success('开始生成原型，几分钟到几十分钟不等，可以先去忙别的');
    await props.pm.nudge();
  } catch (err) {
    hsNotifyError(err, '启动失败');
  } finally {
    starting.value = false;
  }
}

async function revise() {
  if (!current.value || note.value.trim().length < 2) return;
  revising.value = true;
  try {
    await reviseHsPrototype(props.systemId, current.value.id, note.value.trim());
    note.value = '';
    ElMessage.success('已按您的意见开始生成下一版');
    await props.pm.nudge();
  } catch (err) {
    hsNotifyError(err, '提交失败');
  } finally {
    revising.value = false;
  }
}

async function approve() {
  if (!current.value) return;
  try {
    await ElMessageBox.confirm(`批准原型 v${current.value.version}？批准后系统进入开发阶段（第 4 批），之后改需求要重新出原型。`, '批准原型', { type: 'info', confirmButtonText: '批准', cancelButtonText: '再看看' });
  } catch {
    return;
  }
  approving.value = true;
  try {
    await approveHsPrototype(props.systemId, current.value.id);
    ElMessage.success('原型已批准');
    await loadList(true);
    await props.pm.loadAll();
  } catch (err) {
    hsNotifyError(err, '批准失败');
  } finally {
    approving.value = false;
  }
}

function openPreview() {
  if (!current.value) return;
  const r = router.resolve({ name: 'hardsys_preview', query: { systemId: String(props.systemId), prototypeId: String(current.value.id) } });
  window.open(r.href, '_blank');
}

function scoreType(s: number | null) {
  if (s === null) return 'info';
  return s >= minScore ? 'success' : s >= 0.5 ? 'warning' : 'danger';
}
function fmtMs(ms?: number) {
  return ms ? `${(ms / 1000).toFixed(1)}s` : '—';
}
</script>

<template>
  <div class="hs-preview-tab h-full flex flex-col overflow-hidden">
    <!-- 没有原型 -->
    <div v-if="!list.length && !liveBusy" class="h-full flex items-center justify-center">
      <ElEmpty :description="planApproved ? '计划书已批准，可以出设计级原型了' : '计划书批准后，PM 会把它做成可点的原型'">
        <ElButton v-if="planApproved" type="primary" :icon="Monitor" :loading="starting" @click="start">生成原型</ElButton>
      </ElEmpty>
    </div>

    <template v-else>
      <!-- 工具条 -->
      <div class="shrink-0 flex flex-wrap items-center gap-8px border-b border-#ebeef5 px-12px py-8px">
        <ElSelect v-model="currentId" size="small" style="width: 220px">
          <ElOption v-for="p in list" :key="p.id" :value="p.id" :label="`v${p.version} · ${STATUS[p.status]?.text ?? p.status}${typeof p.avg === 'number' ? ` · ${p.avg.toFixed(2)}` : ''}${p.is_current ? '（当前）' : ''}`" />
        </ElSelect>
        <ElTag v-if="current" size="small" :type="STATUS[current.status]?.type ?? 'info'">{{ STATUS[current.status]?.text ?? current.status }}</ElTag>
        <ElTooltip v-if="current && typeof current.avg === 'number'" :content="`相似度 / 可用性平均；阈值 ${minScore}；自修正 ${current.rounds} 轮`" placement="bottom">
          <ElTag size="small" effect="plain" :type="scoreType(current.avg)">评审 {{ current.avg.toFixed(2) }}</ElTag>
        </ElTooltip>
        <span v-if="current?.scores?.build" class="text-12px text-#909399">构建 {{ fmtMs(current.scores.build.ms) }}</span>
        <span v-if="current?.scores?.shots" class="text-12px text-#909399">截图 {{ fmtMs(current.scores.shots.ms) }}</span>
        <span class="flex-1" />
        <ElButton size="small" :icon="Refresh" :loading="loading" @click="loadList()">刷新</ElButton>
        <ElButton v-if="current && (current.status === 'ready' || current.status === 'approved' || current.status === 'superseded') && current.preview_path" size="small" type="primary" plain :icon="Monitor" @click="openPreview">
          在真实外壳里预览
        </ElButton>
        <ElButton v-if="current?.status === 'ready'" size="small" type="primary" :icon="Check" :loading="approving" @click="approve">批准原型</ElButton>
      </div>

      <div class="min-h-0 flex-1 overflow-y-auto p-12px">
        <!-- 进行中 -->
        <div v-if="liveBusy" class="mb-12px rounded-8px border border-#d9ecff bg-#f5f9ff p-12px">
          <div class="mb-6px flex items-center justify-between text-13px">
            <span class="font-500">原型 v{{ live.version }} {{ STATUS[live.status || '']?.text ?? '' }}</span>
            <span class="text-#909399">{{ live.step }}</span>
          </div>
          <ElProgress :percentage="Math.round((live.progress ?? 0.05) * 100)" :stroke-width="8" :show-text="false" :indeterminate="live.progress === null" :duration="3" />
          <div class="mt-6px text-12px text-#909399">规格 → 逐页生成 → lint / 构建 → 截图 → 多模态评审 → 自修正（最多 3 轮）。过程里的每一步在「控制台」里能看到。</div>
        </div>

        <ElAlert v-if="current?.status === 'failed'" type="error" :closable="false" class="mb-12px" :title="`v${current.version} 生成失败`" :description="current.error || ''" show-icon />
        <ElAlert v-if="current?.revision_note" type="info" :closable="false" class="mb-12px" show-icon :title="`这版按您的意见改：${current.revision_note}`" />
        <ElAlert
          v-if="current?.scores?.build && current.scores.build.typecheck === false"
          type="warning" :closable="false" class="mb-12px" show-icon
          :title="`这版还有 ${current.scores.build.type_errors ?? '若干'} 处类型错误没修掉`"
          description="页面能打开、能点，不影响看原型；进入开发阶段时流水线会把它们修掉。"
        />

        <template v-if="current">
          <!-- 角色 / 页面概览 -->
          <div class="mb-12px grid grid-cols-2 gap-10px">
            <div class="rounded-8px border border-#ebeef5 p-10px">
              <div class="mb-6px text-12px text-#909399">角色视角（{{ roles.length }}）</div>
              <div class="flex flex-wrap gap-6px">
                <ElTooltip v-for="r in roles" :key="r.key" :content="`${r.level} · 数据范围 ${r.data_scope} · ${r.permissions.length} 个权限点`" placement="top">
                  <ElTag size="small" :type="r.key === shotRole ? 'primary' : 'info'" effect="plain" class="cursor-pointer" @click="shotRole = r.key">{{ r.name }}</ElTag>
                </ElTooltip>
              </div>
            </div>
            <div class="rounded-8px border border-#ebeef5 p-10px">
              <div class="mb-6px text-12px text-#909399">页面（{{ current.pages.length }}）</div>
              <div class="flex flex-wrap gap-6px">
                <ElTag v-for="p in current.pages" :key="p.key" size="small" effect="plain" :type="p.in_menu ? 'info' : 'warning'">{{ p.title }}</ElTag>
              </div>
            </div>
          </div>

          <!-- 截图墙 -->
          <div v-if="shots.length" class="grid grid-cols-2 gap-10px xl:grid-cols-3">
            <div v-for="s in shots" :key="s.file" class="hs-shot rounded-8px border border-#ebeef5 overflow-hidden">
              <div class="flex items-center justify-between gap-6px px-8px py-6px text-12px">
                <span class="truncate font-500">{{ pageTitle(s.page) }}</span>
                <span class="shrink-0 text-#909399">{{ roles.find((r) => r.key === s.role)?.name ?? s.role }}</span>
                <ElTag v-if="s.score !== null" size="small" :type="scoreType(s.score)" effect="plain" class="shrink-0">{{ s.score.toFixed(2) }}</ElTag>
                <ElTag v-else-if="!s.ok" size="small" type="danger" effect="plain" class="shrink-0">未渲染</ElTag>
              </div>
              <ElImage v-if="shotUrls[s.file]" :src="shotUrls[s.file]" :preview-src-list="[shotUrls[s.file]]" fit="cover" class="hs-shot-img" preview-teleported />
              <div v-else class="hs-shot-img flex items-center justify-center bg-#f5f7fa text-12px text-#c0c4cc">{{ s.ok ? '加载中…' : (s.errors[0] || '截图失败') }}</div>
              <ul v-if="s.issues?.length" class="m-0 list-disc px-8px py-6px pl-22px text-12px text-#606266">
                <li v-for="(it, i) in s.issues.slice(0, 3)" :key="i">{{ it }}</li>
              </ul>
            </div>
          </div>
          <ElEmpty v-else-if="!liveBusy" description="这版还没有截图" :image-size="80" />
        </template>
      </div>

      <!-- 改原型 -->
      <div v-if="current && !liveBusy" class="shrink-0 border-t border-#ebeef5 p-10px">
        <div class="flex items-end gap-8px">
          <ElInput v-model="note" type="textarea" :autosize="{ minRows: 1, maxRows: 4 }" resize="none" maxlength="4000" placeholder="对这版原型的修改意见：哪一页、哪里不对、想怎么改（也可以直接在左侧对话里说）" @keydown="(e: Event) => trySend(e, revise)" />
          <ElButton type="primary" :loading="revising" :disabled="note.trim().length < 2" @click="revise">出下一版</ElButton>
        </div>
        <div class="mt-4px text-right text-12px text-#a8abb2">{{ sendKeyHint() }}</div>
      </div>
    </template>
  </div>
</template>

<style scoped>
.hs-shot-img {
  display: block;
  width: 100%;
  aspect-ratio: 16 / 10;
}
.hs-shot :deep(.el-image__inner) {
  object-position: top;
}
</style>
