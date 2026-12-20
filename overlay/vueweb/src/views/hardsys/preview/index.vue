<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElButton, ElMessage, ElMessageBox, ElOption, ElResult, ElSelect, ElSkeleton, ElTag, ElTooltip } from 'element-plus';
import { ArrowLeft, Check, Refresh, User } from '@element-plus/icons-vue';
import {
  type HsProtoPage,
  type HsProtoRole,
  approveHsPrototype,
  createHsPrototypeSession,
  fetchHsPrototype,
  hsErrorMessage,
} from '@/service/api/hardsys';
import { useThemeStore } from '@/store/modules/theme';
import { useTabStore } from '@/store/modules/tab';
import { useHardsysStore } from '@/store/modules/hardsys';
import { createHsFrameChannel, hsFrameSandbox } from '../frame-sandbox';

/**
 * 原型预览页（第 3 批）：跑在平台真实布局（左侧栏 + 顶栏）里，和部署后一模一样的位置；
 * 原型本体是 /hs/{slug}/_proto/ 的静态站，iframe 进来。顶部一条黄横幅：这是原型 + 角色切换 + 页面跳转 + 批准。
 *
 *  /hardsys-preview?systemId=N&prototypeId=M
 *  - 侧栏：hardsys store 把这个系统临时当成一个菜单项（previewItem），高亮在它应该出现的位置，其它菜单灰显
 *  - 角色：postMessage hs:role → base-kit 原型模式重拉身份（权限 / 菜单随之变化）
 *  - 页面：postMessage hs:navigate → 路由跳转
 */
defineOptions({ name: 'HardsysPreview' });

const route = useRoute();
const router = useRouter();
const themeStore = useThemeStore();
const tabStore = useTabStore();
const hardsysStore = useHardsysStore();

function num(q: unknown) {
  const n = Number(Array.isArray(q) ? q[0] : q);
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : 0;
}
const systemId = computed(() => num(route.query.systemId));
const prototypeId = computed(() => num(route.query.prototypeId));

const frameRef = ref<HTMLIFrameElement | null>(null);
// jdy2-audit: Z-025 沙箱开关和消息源判断见 ../frame-sandbox.ts
const frameChannel = createHsFrameChannel(frameRef);
const src = ref('');
const loading = ref(false);
const error = ref<string | null>(null);
const roles = ref<HsProtoRole[]>([]);
const pages = ref<HsProtoPage[]>([]);
const role = ref('');
const page = ref('');
const systemName = ref('');
const version = ref(0);
const status = ref('');
const avg = ref<number | null>(null);
const approving = ref(false);
let reissuing = false;

const menuPages = computed(() => pages.value.filter((p) => p.in_menu));
const currentRole = computed(() => roles.value.find((r) => r.key === role.value) ?? null);

async function load() {
  if (!systemId.value || !prototypeId.value) {
    error.value = '缺少 systemId / prototypeId';
    return;
  }
  loading.value = true;
  error.value = null;
  try {
    const { prototype } = await fetchHsPrototype(systemId.value, prototypeId.value);
    version.value = prototype.version;
    status.value = prototype.status;
    avg.value = prototype.avg;
    roles.value = prototype.roles;
    pages.value = prototype.pages;
    if (!role.value) role.value = roles.value[0]?.key ?? '';
    const item = hardsysStore.byId(systemId.value);
    systemName.value = item?.name ?? hardsysStore.previewItem?.name ?? '';
    hardsysStore.setPreview({ id: systemId.value, name: systemName.value || `原型 v${prototype.version}`, prototypeId: prototypeId.value });
    tabStore.setTabLabel(`${systemName.value || '原型'} · 预览 v${prototype.version}`);
    await enter();
  } catch (err) {
    error.value = hsErrorMessage(err, '加载原型失败');
  } finally {
    loading.value = false;
  }
}

async function enter() {
  const session = await createHsPrototypeSession(systemId.value, prototypeId.value);
  if (!systemName.value && session.pages.length) systemName.value = systemName.value || '';
  // enter_url 已带 next=/hs/{slug}/_proto/；再带 ?role= 让首屏就是选中的角色
  const next = `${session.base_path}?role=${encodeURIComponent(role.value)}`;
  const u = session.enter_url.replace(/&next=[^&]*/, `&next=${encodeURIComponent(next)}`);
  src.value = `${u}&_t=${Date.now()}`;
}

function postToFrame(msg: Record<string, unknown>) {
  frameChannel.post(msg);
}
function sendTheme() {
  postToFrame({ type: 'hs:theme', theme: { primary: themeStore.themeColors.primary, dark: themeStore.darkMode } });
}
function switchRole(key: string) {
  role.value = key;
  postToFrame({ type: 'hs:role', role: key });
}
function gotoPage(path: string) {
  page.value = path;
  postToFrame({ type: 'hs:navigate', path });
}

async function onMessage(ev: MessageEvent) {
  if (!frameChannel.accepts(ev)) return;
  const data = ev.data as { type?: string; title?: string; path?: string } | undefined;
  if (!data || typeof data.type !== 'string' || !data.type.startsWith('hs:')) return;
  switch (data.type) {
    case 'hs:ready':
      sendTheme();
      break;
    case 'hs:route':
      if (data.path) {
        const p = data.path.split('?')[0];
        if (menuPages.value.some((x) => x.path === p)) page.value = p;
      }
      break;
    case 'hs:session-expired':
      if (!reissuing) {
        reissuing = true;
        try {
          await enter();
        } catch (err) {
          error.value = hsErrorMessage(err, '会话重建失败');
        } finally {
          reissuing = false;
        }
      }
      break;
    default:
      break;
  }
}

async function approve() {
  try {
    await ElMessageBox.confirm(`批准原型 v${version.value} 后进入开发阶段（第 4 批）。之后改需求要重新走原型。`, '批准原型', { type: 'warning', confirmButtonText: '批准', cancelButtonText: '再看看' });
  } catch {
    return;
  }
  approving.value = true;
  try {
    await approveHsPrototype(systemId.value, prototypeId.value);
    status.value = 'approved';
    ElMessage.success('原型已批准');
    hardsysStore.load().catch(() => undefined);
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '批准失败'));
  } finally {
    approving.value = false;
  }
}

function backToStudio() {
  router.push({ name: 'hardsys-studio', query: { systemId: String(systemId.value), tab: 'preview' } });
}

onMounted(() => {
  window.addEventListener('message', onMessage);
  document.body.classList.add('hs-previewing');
  void load();
});
onBeforeUnmount(() => {
  window.removeEventListener('message', onMessage);
  document.body.classList.remove('hs-previewing');
  hardsysStore.setPreview(null);
});
watch([systemId, prototypeId], () => {
  src.value = '';
  role.value = '';
  void load();
});
watch(
  () => [themeStore.themeColors.primary, themeStore.darkMode],
  () => {
    if (src.value) sendTheme();
  },
);
</script>

<template>
  <div class="hs-preview h-full w-full flex flex-col overflow-hidden bg-white">
    <!-- 横幅：这是原型 -->
    <div class="hs-banner shrink-0 flex items-center gap-10px px-12px py-6px">
      <ElButton :icon="ArrowLeft" text size="small" @click="backToStudio">工作台</ElButton>
      <span class="hs-banner-badge">原型预览</span>
      <span class="text-13px font-600">{{ systemName }}</span>
      <span class="text-12px text-#8a6d3b">v{{ version }} · 假数据、不连后端，看布局和流程</span>
      <ElTag v-if="avg !== null" size="small" effect="plain" :type="avg >= 0.75 ? 'success' : 'warning'">评审 {{ avg.toFixed(2) }}</ElTag>
      <span class="flex-1" />
      <template v-if="roles.length">
        <ElTooltip :content="currentRole ? `${currentRole.level} · 数据范围 ${currentRole.data_scope} · ${currentRole.permissions.length} 个权限点` : ''" placement="bottom" :disabled="!currentRole">
          <ElSelect :model-value="role" size="small" style="width: 180px" @change="switchRole">
            <template #prefix><ElButton :icon="User" text size="small" class="pointer-events-none" /></template>
            <ElOption v-for="r in roles" :key="r.key" :value="r.key" :label="`以 ${r.name} 身份看`" />
          </ElSelect>
        </ElTooltip>
      </template>
      <ElSelect v-if="menuPages.length" :model-value="page" size="small" placeholder="跳到页面" style="width: 160px" @change="gotoPage">
        <ElOption v-for="p in menuPages" :key="p.key" :value="p.path" :label="p.title" />
      </ElSelect>
      <ElButton :icon="Refresh" size="small" @click="enter">重载</ElButton>
      <ElButton v-if="status === 'ready'" :icon="Check" size="small" type="primary" :loading="approving" @click="approve">批准原型</ElButton>
      <ElTag v-else-if="status === 'approved'" size="small" type="success">已批准</ElTag>
    </div>

    <div v-if="error" class="min-h-0 flex-1 flex items-center justify-center">
      <ElResult icon="error" title="打不开原型" :sub-title="error">
        <template #extra><ElButton type="primary" @click="load">重试</ElButton></template>
      </ElResult>
    </div>
    <template v-else>
      <div v-if="loading && !src" class="p-24px"><ElSkeleton :rows="8" animated /></div>
      <iframe v-if="src" ref="frameRef" class="hs-frame min-h-0 flex-1 w-full border-0" :src="src" :sandbox="hsFrameSandbox" :title="`${systemName} 原型`" referrerpolicy="same-origin" />
    </template>
  </div>
</template>

<style scoped>
.hs-banner {
  background: #fff8e1;
  border-bottom: 1px solid #ffe0a3;
  color: #6b4f00;
}
.hs-banner-badge {
  padding: 1px 8px;
  border-radius: 999px;
  background: #ffb300;
  color: #fff;
  font-size: 12px;
  font-weight: 600;
}
.hs-frame {
  display: block;
}
</style>

<style>
/* 预览时：侧栏里除当前预览系统以外的菜单灰显（提醒这不是真系统） */
body.hs-previewing .el-menu .el-menu-item:not(.is-active),
body.hs-previewing .el-menu .el-sub-menu:not(.is-active) > .el-sub-menu__title {
  opacity: 0.45;
  filter: grayscale(1);
}
body.hs-previewing .el-menu .el-sub-menu.is-active > .el-sub-menu__title,
body.hs-previewing .el-menu .el-menu-item.is-active {
  opacity: 1;
  filter: none;
}
</style>
