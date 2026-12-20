<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElResult,
  ElSkeleton,
  ElTag,
  ElTooltip,
} from 'element-plus';
import type { FormInstance, FormRules } from 'element-plus';
import { ArrowLeft, Setting, VideoPause, VideoPlay } from '@element-plus/icons-vue';
import {
  type HsResearchCardView,
  createHsSystem,
  fetchHsMe,
  hsErrorMessage,
  hsNotifyError,
  resumeHsPm,
  startHsPm,
  stopHsPm,
  uploadHsMaterial,
} from '@/service/api/hardsys';
import { fetchSystemAppList } from '@/service/api/system-app';
import { useHardsysStore } from '@/store/modules/hardsys';
import { usePm } from './composables/use-pm';
import ChatPanel from './modules/chat-panel.vue';
import StageNav from './modules/stage-nav.vue';
import PlanTab from './modules/plan-tab.vue';
import PreviewTab from './modules/preview-tab.vue';
import DevelopTab from './modules/develop-tab.vue';
import OutputTab from './modules/output-tab.vue';
import ResearchTab from './modules/research-tab.vue';
import RequirementsTab from './modules/requirements-tab.vue';
import ConsoleTab from './modules/console-tab.vue';
import ModelSettings from './modules/model-settings.vue';
import MaterialUploader, { type PendingMaterial } from './modules/material-uploader.vue';
import AiQuotaBadge from '@/views/ai-studio/modules/quota-badge.vue';

/**
 * 写死系统工作台（扣子风格，blank 布局全屏）。
 *
 *  /hardsys-studio                → 新建页：名称 / 一句话需求 / 上传材料 / 参考已有系统 → 创建系统 + 启动 AI 产品经理
 *  /hardsys-studio?systemId=N     → 工作台：左对话流 + 阶段卡片 | 中阶段导航 + 研究卡 + 统计 | 右 Tab 计划书 / 研究 / 需求 / 控制台 / 预览 / 开发 / 输出 / 部署
 *
 * 进度靠轮询 /pm/events（不改 nginx），长任务在控制面的队列里跑，关页面不影响。
 */
defineOptions({ name: 'HardsysStudio' });

const route = useRoute();
const router = useRouter();
const hardsysStore = useHardsysStore();

const systemId = computed(() => {
  const raw = route.query.systemId;
  const n = Number(Array.isArray(raw) ? raw[0] : raw);
  return Number.isFinite(n) && n > 0 ? n : 0;
});

const forbidden = ref(false);
const checking = ref(true);

const pm = usePm(() => systemId.value);

// ---------- 新建页 ----------

const createRef = ref<FormInstance>();
const form = reactive({ slug: '', name: '', brief: '', reference: [] as number[] });
const materials = ref<PendingMaterial[]>([]);
const creating = ref(false);
const apps = ref<Array<{ id: number; name: string }>>([]);
const rules: FormRules = {
  slug: [
    { required: true, message: '请填写标识', trigger: 'blur' },
    { pattern: /^[a-z][a-z0-9-]{1,19}$/, message: '小写字母开头，仅含小写字母 / 数字 / 短横线，2～20 位', trigger: 'blur' },
  ],
  name: [{ required: true, message: '请填写名称', trigger: 'blur' }],
  brief: [{ required: true, min: 4, message: '至少写一句话：要什么系统、给谁用、按什么标准', trigger: 'blur' }],
};

async function loadApps() {
  try {
    const list = await fetchSystemAppList();
    apps.value = (list ?? []).map((a) => ({ id: a.id, name: a.name }));
  } catch {
    apps.value = [];
  }
}

async function create() {
  if (!createRef.value) return;
  const ok = await createRef.value.validate().catch(() => false);
  if (!ok) return;
  creating.value = true;
  try {
    const sys = await createHsSystem({ slug: form.slug, name: form.name, description: form.brief });
    // 先传材料（PM 第一步就能读到），失败的只提示不阻塞
    for (const m of materials.value) {
      m.status = 'uploading';
      try {
        await uploadHsMaterial(sys.id, m.kind === 'image' ? { filename: m.filename, mime: m.mime, size: m.size, image: m.image } : { filename: m.filename, mime: m.mime, size: m.size, text: m.text });
        m.status = 'done';
      } catch (err) {
        m.status = 'failed';
        m.error = hsErrorMessage(err);
        ElMessage.warning(`${m.filename} 上传失败：${m.error}`);
      }
    }
    await startHsPm(sys.id, { brief: form.brief, reference_system_apps: form.reference });
    hardsysStore.load().catch(() => undefined);
    await router.replace({ name: route.name as string, query: { systemId: String(sys.id) } });
  } catch (err) {
    hsNotifyError(err, '创建失败');
  } finally {
    creating.value = false;
  }
}

// ---------- 工作台 ----------

type RightTab = 'plan' | 'research' | 'requirements' | 'console' | 'preview' | 'develop' | 'output' | 'deploy';
const TABS: Array<[RightTab, string]> = [
  ['plan', '计划书'],
  ['research', '研究'],
  ['requirements', '需求清单'],
  ['console', '控制台'],
  ['preview', '预览'],
  ['develop', '开发'],
  ['output', '输出'],
  ['deploy', '部署'],
];
const rightTab = ref<RightTab>('requirements');
const focusCard = ref<HsResearchCardView | null>(null);
const focusReq = ref<string | null>(null);
const settingsVisible = ref(false);
const restartVisible = ref(false);
const restartBrief = ref('');
const acting = ref(false);

const system = computed(() => pm.overview.value?.system ?? null);
const status = computed(() => pm.status.value);
const busy = computed(() => pm.busy.value);

function openTab(tab: string) {
  rightTab.value = tab as typeof rightTab.value;
}
function openCard(c: HsResearchCardView) {
  focusCard.value = c;
  rightTab.value = 'research';
}
function gotoRequirement(id: string) {
  rightTab.value = 'requirements';
  focusReq.value = null;
  setTimeout(() => {
    focusReq.value = id;
  }, 0);
}

// 自动切 Tab：出报告看研究，出计划书看计划书
watch(
  () => pm.signals.report,
  (v, old) => {
    if (old !== undefined && v > old && pm.messages.value.length) rightTab.value = 'research';
  },
);
watch(
  () => pm.signals.plan,
  (v, old) => {
    if (old !== undefined && v > old) rightTab.value = 'plan';
  },
);
watch(status, (s, old) => {
  if (s === 'plan_ready' && old && old !== 'plan_ready') rightTab.value = 'plan';
});
// 第 3 批：原型开始生成 / 就绪时切到「预览」
watch(
  () => pm.proto.status,
  (s, old) => {
    if (s && s !== old && (s === 'generating' || s === 'ready') && old !== undefined) rightTab.value = 'preview';
  },
);
// 第 4 批：开发开始时切到「开发」，交付时切到「输出」
watch(
  () => pm.pipeline.status,
  (s, old) => {
    if (old === undefined || s === old) return;
    if (s === 'queued' || s === 'running') rightTab.value = 'develop';
    else if (s === 'succeeded') rightTab.value = 'output';
  },
);
// ?tab=preview 直达（预览页「回工作台」用）
watch(
  () => route.query.tab,
  (t) => {
    const v = Array.isArray(t) ? t[0] : t;
    if (v && TABS.some((x) => x[0] === v)) rightTab.value = v as RightTab;
  },
  { immediate: true },
);

async function stop() {
  try {
    await ElMessageBox.confirm('停止后 PM 不再研究 / 提问，已有结果保留，可随时「继续」。', '停止 AI 产品经理', { type: 'warning', confirmButtonText: '停止', cancelButtonText: '取消' });
  } catch {
    return;
  }
  acting.value = true;
  try {
    await stopHsPm(systemId.value);
    await pm.nudge();
  } catch (err) {
    hsNotifyError(err, '操作失败');
  } finally {
    acting.value = false;
  }
}

async function resume() {
  acting.value = true;
  try {
    await resumeHsPm(systemId.value);
    await pm.nudge();
  } catch (err) {
    hsNotifyError(err, '操作失败');
  } finally {
    acting.value = false;
  }
}

function openRestart() {
  restartBrief.value = pm.session.value?.brief || system.value?.description || '';
  restartVisible.value = true;
}

async function restart() {
  if (restartBrief.value.trim().length < 4) {
    ElMessage.warning('至少写一句话');
    return;
  }
  acting.value = true;
  try {
    await startHsPm(systemId.value, { brief: restartBrief.value.trim(), reference_system_apps: pm.session.value?.context?.reference_system_apps ?? [] });
    restartVisible.value = false;
    await pm.loadAll();
    rightTab.value = 'requirements';
  } catch (err) {
    hsNotifyError(err, '启动失败');
  } finally {
    acting.value = false;
  }
}

function back() {
  router.push({ name: 'basic-settings_hardsys-settings' });
}

function openSettingsPage() {
  router.push({ name: 'basic-settings_hardsys-settings', query: { systemId: String(systemId.value) } });
}

const statusTag = computed(() => {
  const map: Record<string, { text: string; type: 'success' | 'info' | 'warning' | 'danger' | 'primary' }> = {
    idle: { text: '排队中', type: 'info' },
    researching: { text: '联网研究中', type: 'primary' },
    thinking: { text: 'PM 思考中', type: 'primary' },
    asking: { text: '等您回答', type: 'warning' },
    reporting: { text: '写研究报告', type: 'primary' },
    planning: { text: '写计划书', type: 'primary' },
    plan_ready: { text: '计划书待批准', type: 'warning' },
    approved: {
      text: pm.pipelineBusy.value
        ? `开发中 v${pm.pipeline.version}`
        : pm.pipeline.status === 'succeeded' || system.value?.status === 'deployed'
          ? `已交付${pm.pipeline.version ? ` v${pm.pipeline.version}` : ''}`
          : pm.pipeline.status === 'failed' || pm.pipeline.status === 'stuck'
            ? '开发失败'
            : system.value?.status === 'developing'
              ? '原型已批准 · 待开发'
              : pm.proto.status === 'ready'
                ? '原型待批准'
                : '计划书已批准',
      type: pm.pipeline.status === 'failed' || pm.pipeline.status === 'stuck' ? 'danger' : pm.pipelineBusy.value ? 'primary' : 'success',
    },
    prototyping: { text: '原型生成中', type: 'primary' },
    failed: { text: '出错', type: 'danger' },
    stopped: { text: '已停止', type: 'info' },
  };
  return status.value ? map[status.value] ?? { text: status.value, type: 'info' } : null;
});

async function boot() {
  checking.value = true;
  try {
    const me = await fetchHsMe();
    if (!me.can_manage) {
      forbidden.value = true;
      return;
    }
  } catch (err) {
    const st = (err as { response?: { status?: number } })?.response?.status;
    if (st === 403) {
      forbidden.value = true;
      return;
    }
  } finally {
    checking.value = false;
  }
  if (systemId.value) {
    await pm.loadAll();
    pm.start();
  } else {
    loadApps();
  }
}

onMounted(boot);
watch(systemId, async (v, old) => {
  if (v !== old) {
    pm.stop();
    if (v) {
      await pm.loadAll();
      pm.start();
    } else {
      loadApps();
    }
  }
});
</script>

<template>
  <div class="hs-studio h-screen w-screen flex flex-col overflow-hidden bg-#f5f6f8">
    <!-- 顶栏 -->
    <header class="shrink-0 h-48px flex items-center gap-10px border-b border-#e4e7ed bg-#fff px-12px">
      <ElButton :icon="ArrowLeft" text @click="back">写死系统设置</ElButton>
      <span class="text-#dcdfe6">|</span>
      <template v-if="system">
        <span class="text-15px font-600">{{ system.name }}</span>
        <span class="text-12px text-#909399">{{ system.slug }}</span>
        <ElTag v-if="statusTag" size="small" :type="statusTag.type" effect="light">{{ statusTag.text }}</ElTag>
      </template>
      <span v-else class="text-15px font-600">新建写死系统</span>
      <span class="flex-1" />
      <AiQuotaBadge class="mr-4px" />
      <template v-if="system && pm.hasSession.value">
        <ElTooltip content="停止 PM（结果保留）" placement="bottom">
          <ElButton v-if="busy || status === 'asking'" :icon="VideoPause" size="small" :loading="acting" @click="stop">停止</ElButton>
        </ElTooltip>
        <ElButton v-if="status === 'stopped' || status === 'failed'" :icon="VideoPlay" size="small" type="primary" :loading="acting" @click="resume">继续</ElButton>
        <ElButton v-if="!busy" size="small" @click="openRestart">重新开始</ElButton>
      </template>
      <ElButton v-if="system && !pm.hasSession.value" size="small" type="primary" @click="openRestart">启动 AI 产品经理</ElButton>
      <ElButton v-if="system" size="small" @click="openSettingsPage">管理 / 部署</ElButton>
      <ElButton :icon="Setting" size="small" @click="settingsVisible = true">模型</ElButton>
    </header>

    <ElResult v-if="forbidden" icon="warning" title="没有权限" sub-title="只有企业超级管理员 / 管理员可以使用写死系统工作台" class="m-auto" />
    <div v-else-if="checking" class="p-24px"><ElSkeleton :rows="6" animated /></div>

    <!-- 新建页 -->
    <div v-else-if="!systemId" class="min-h-0 flex-1 overflow-y-auto">
      <div class="mx-auto my-24px max-w-760px rounded-12px bg-#fff p-24px shadow-sm">
        <div class="mb-4px text-18px font-600">告诉 AI 产品经理你要什么</div>
        <div class="mb-16px text-13px text-#909399">
          一句话就够。PM 会先联网查标准、法规、竞品和行业做法，再只问你那些它查不到的问题；答不上来的点「你看着办」，它按推荐默认写进计划书。
        </div>
        <ElForm ref="createRef" :model="form" :rules="rules" label-position="top">
          <div class="grid grid-cols-2 gap-x-16px">
            <ElFormItem label="系统名称" prop="name">
              <ElInput v-model="form.name" maxlength="64" placeholder="左侧栏显示的名字，如 安全管理系统" />
            </ElFormItem>
            <ElFormItem label="标识（决定入口地址 /hs/{标识}/，建后不可改）" prop="slug">
              <ElInput v-model="form.slug" maxlength="20" placeholder="如 safety" />
            </ElFormItem>
          </div>
          <ElFormItem label="一句话需求（要什么系统、给谁用、按什么标准 / 法规、现在怎么做的）" prop="brief">
            <ElInput
              v-model="form.brief"
              type="textarea"
              :autosize="{ minRows: 4, maxRows: 10 }"
              maxlength="20000"
              placeholder="例：我要一个安全管理系统，按 GB/T 33000 做，能上报隐患、整改、复查、统计。制造企业，总公司 + 3 个厂区，约 800 人。"
            />
          </ElFormItem>
          <ElFormItem label="需求材料（选填）">
            <MaterialUploader v-model="materials" :disabled="creating" />
          </ElFormItem>
          <ElFormItem v-if="apps.length" label="参考平台里已有的系统（选填，PM 会读它们的表单结构当参考）">
            <ElCheckboxGroup v-model="form.reference">
              <ElCheckbox v-for="a in apps" :key="a.id" :value="a.id" :label="a.id">{{ a.name }}</ElCheckbox>
            </ElCheckboxGroup>
          </ElFormItem>
        </ElForm>
        <div class="mt-8px flex items-center justify-end gap-8px">
          <ElButton @click="back">取消</ElButton>
          <ElButton type="primary" :loading="creating" @click="create">创建并开始</ElButton>
        </div>
      </div>
    </div>

    <!-- 工作台 -->
    <div v-else-if="pm.loading.value && !pm.overview.value" class="p-24px"><ElSkeleton :rows="8" animated /></div>
    <div v-else-if="pm.error.value" class="m-auto"><ElResult icon="error" title="加载失败" :sub-title="pm.error.value"><template #extra><ElButton @click="pm.loadAll()">重试</ElButton></template></ElResult></div>
    <div v-else-if="!pm.hasSession.value" class="m-auto">
      <ElEmpty description="这套系统还没有启动 AI 产品经理">
        <ElButton type="primary" @click="openRestart">启动 AI 产品经理</ElButton>
      </ElEmpty>
    </div>
    <main v-else class="min-h-0 flex-1 flex gap-10px p-10px">
      <section class="hs-col w-420px shrink-0"><ChatPanel :system-id="systemId" :pm="pm" @open-tab="openTab" /></section>
      <section class="hs-col w-250px shrink-0"><StageNav :pm="pm" :system-status="system?.status || ''" @open-tab="openTab" @open-card="openCard" /></section>
      <section class="hs-col min-w-0 flex-1 flex flex-col">
        <div class="shrink-0 flex items-center gap-2px border-b border-#ebeef5 px-8px pt-6px">
          <button v-for="t in TABS" :key="t[0]" type="button" class="hs-tab" :class="{ 'is-active': rightTab === t[0] }" @click="openTab(t[0])">
            {{ t[1] }}
            <span v-if="t[0] === 'develop' && pm.pipelineBusy.value" class="hs-tab-dot" />
          </button>
        </div>
        <div class="min-h-0 flex-1">
          <KeepAlive>
            <PlanTab v-if="rightTab === 'plan'" :system-id="systemId" :pm="pm" @goto-requirement="gotoRequirement" />
            <ResearchTab v-else-if="rightTab === 'research'" :system-id="systemId" :pm="pm" :focus-card="focusCard" />
            <RequirementsTab v-else-if="rightTab === 'requirements'" :system-id="systemId" :pm="pm" :focus-id="focusReq" />
            <ConsoleTab v-else-if="rightTab === 'console'" :system-id="systemId" :pm="pm" />
            <PreviewTab v-else-if="rightTab === 'preview'" :system-id="systemId" :pm="pm" />
            <DevelopTab v-else-if="rightTab === 'develop'" :system-id="systemId" :pm="pm" @open-tab="openTab" />
            <OutputTab v-else-if="rightTab === 'output'" :system-id="systemId" :pm="pm" @open-tab="openTab" />
            <div v-else class="h-full flex items-center justify-center">
              <ElEmpty description="部署：沙箱构建与上线在「管理 / 部署」里操作；一键部署将在第 5 批接到这里">
                <ElButton @click="openSettingsPage">去管理 / 部署</ElButton>
              </ElEmpty>
            </div>
          </KeepAlive>
        </div>
      </section>
    </main>

    <ElDialog v-model="settingsVisible" title="设置 → 模型路由" width="1080px" destroy-on-close top="5vh">
      <ModelSettings />
    </ElDialog>

    <ElDialog v-model="restartVisible" :title="pm.hasSession.value ? '重新开始（新开一轮会话，旧的保留）' : '启动 AI 产品经理'" width="640px" destroy-on-close>
      <ElInput v-model="restartBrief" type="textarea" :autosize="{ minRows: 4, maxRows: 10 }" maxlength="20000" placeholder="一句话需求" />
      <template #footer>
        <ElButton @click="restartVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="acting" @click="restart">开始</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.hs-col {
  background: #fff;
  border: 1px solid #e4e7ed;
  border-radius: 10px;
  overflow: hidden;
}
.hs-tab {
  padding: 6px 12px;
  font-size: 13px;
  color: #606266;
  border: none;
  border-bottom: 2px solid transparent;
  background: transparent;
  cursor: pointer;
}
.hs-tab:hover {
  color: #409eff;
}
.hs-tab.is-active {
  color: #409eff;
  border-bottom-color: #409eff;
  font-weight: 600;
}
.hs-tab-dot {
  display: inline-block;
  width: 6px;
  height: 6px;
  margin-left: 4px;
  vertical-align: middle;
  border-radius: 50%;
  background: #409eff;
  animation: hs-blink 1.2s ease-in-out infinite;
}
@keyframes hs-blink {
  50% {
    opacity: 0.2;
  }
}
</style>
