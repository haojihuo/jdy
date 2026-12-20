<script setup lang="ts">
import { type Component, computed, defineAsyncComponent, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElEmpty,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElResult,
  ElTable,
  ElTableColumn,
  ElTag
} from 'element-plus';
import {
  type DelegateGrant,
  STATUS_TEXT,
  cancelPublishRequest,
  delegateErrorText,
  delegatePublish,
  enterDelegateEditing,
  fetchProject,
  fetchProjects,
  leaveDelegateEditing,
  leaveProject,
  setAssignees,
  toDelegateError
} from '@/service/api/site-delegate';

/**
 * Q3 伙伴中心「官网代建」（routeKey partner-center_site-projects；契约 product/29 J5）。
 *
 * 列表：企业授给本服务商的官网代建项目（管理员看全部；普通员工只看被指派的）。
 * 编辑：?grant=SD… 进入代建模式——顶部常驻横幅「你正在代 XX 企业编辑官网」，下面直接复用 S3 的编辑器（views/website/editor）。
 *       进入时在全局 axios 上把 /api/v1/website/* 改写到网关 /api/v1/website-delegate/{grant}/*，并清空 S3 的站点缓存；
 *       离开（切路由 / 退出 / 卸载）时卸掉改写、再清一次缓存，避免客户站点数据留在服务商自己的「官网」页面里。
 * 权限全部由服务端判：授权过期 / 撤销后下一个请求就 403，这里只把错误翻成人话并退回列表。
 */
defineOptions({ name: 'PartnerCenterSiteProjects' });

const route = useRoute();
const router = useRouter();

const loading = ref(false);
const disabled = ref(false);
const items = ref<DelegateGrant[]>([]);
const current = ref<DelegateGrant | null>(null);
const editing = ref(false);
const editor = shallowRef<Component | null>(null);
const editorMissing = ref(false);

/** S3 编辑器与站点状态（懒加载：S3 没交付时只显示提示，不影响构建） */
const editorModules = import.meta.glob('../../website/editor/index.vue');
const stateModules = import.meta.glob('../../website/components/use-website.ts');

type WebsiteStateModule = { useWebsite: () => { state: Record<string, unknown>; refresh: (force?: boolean) => Promise<void> } };

async function resetWebsiteState(): Promise<void> {
  const loader = Object.values(stateModules)[0];
  if (!loader) return;
  try {
    const mod = (await loader()) as WebsiteStateModule;
    const { state } = mod.useWebsite();
    Object.assign(state, {
      phase: 'idle',
      error: '',
      site: null,
      config: null,
      catalog: { sections: [], themes: [] },
      catalogLoaded: false,
      loadedAt: 0,
      dirtySincePublish: false
    });
  } catch {
    // S3 状态模块改了形状：最坏是编辑器第一次显示 15 秒内的旧缓存，服务端照样按授权判权限
  }
}

async function load(): Promise<void> {
  loading.value = true;
  try {
    items.value = (await fetchProjects()).items;
  } catch (e) {
    const err = toDelegateError(e);
    if (err.status === 404 || err.code === 'SITE_DELEGATE_DISABLED') disabled.value = true;
    else ElMessage.error(delegateErrorText(err));
  } finally {
    loading.value = false;
  }
}

async function enter(grantNo: string): Promise<void> {
  try {
    const { project } = await fetchProject(grantNo);
    if (project.effective_status !== 'active') {
      ElMessage.warning(delegateErrorText({ response: { status: 403, data: { code: 'SITE_DELEGATE_INACTIVE' } } }));
      await exit();
      return;
    }
    current.value = project;
    const loader = Object.values(editorModules)[0];
    if (!loader) {
      editorMissing.value = true;
      return;
    }
    enterDelegateEditing(project.grant_no);
    await resetWebsiteState();
    editor.value = defineAsyncComponent(loader as () => Promise<Component>);
    editing.value = true;
  } catch (e) {
    ElMessage.error(delegateErrorText(e));
    await exit();
  }
}

async function stopEditing(): Promise<void> {
  leaveDelegateEditing();
  editing.value = false;
  editor.value = null;
  editorMissing.value = false;
  await resetWebsiteState();
}

async function exit(): Promise<void> {
  await stopEditing();
  current.value = null;
  const { grant: _g, page: _p, section: _s, ...rest } = route.query;
  await router.replace({ query: rest }).catch(() => undefined);
  await load();
}

function open(g: DelegateGrant): void {
  router.push({ query: { grant: g.grant_no } }).catch(() => undefined);
  enter(g.grant_no);
}

const companyName = computed(() => current.value?.company_name || `企业 #${current.value?.company_id ?? ''}`);
const pendingRequest = computed(() => (current.value?.publish_requests || []).find((r) => r.status === 'pending') || null);

async function submitPublish(): Promise<void> {
  if (!current.value) return;
  try {
    const { value } = await ElMessageBox.prompt(
      current.value.allow_direct_publish ? '企业允许你直接发布：确定把当前草稿发布上线？可写一句说明：' : '提交后由企业确认发布。可写一句说明（企业能看到）：',
      current.value.allow_direct_publish ? '发布上线' : '提交发布申请',
      { inputValue: '' }
    );
    const r = await delegatePublish(current.value.grant_no, value || '');
    ElMessage.success(r.pending ? '已提交，等企业确认后上线' : '已发布上线');
    current.value = (await fetchProject(current.value.grant_no)).project;
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    await onDelegateError(e);
  }
}

async function cancelRequest(): Promise<void> {
  if (!current.value || !pendingRequest.value) return;
  try {
    await cancelPublishRequest(current.value.grant_no, pendingRequest.value.request_no);
    current.value = (await fetchProject(current.value.grant_no)).project;
    ElMessage.success('已撤回发布申请');
  } catch (e) {
    await onDelegateError(e);
  }
}

/** 授权失效类错误：提示并退回列表 */
async function onDelegateError(e: unknown): Promise<void> {
  const err = toDelegateError(e);
  ElMessage.error(delegateErrorText(err));
  if (['SITE_DELEGATE_INACTIVE', 'SITE_DELEGATE_INVALID', 'SITE_DELEGATE_NOT_ASSIGNED', 'SITE_DELEGATE_PARTNER_INVALID', 'SITE_DELEGATE_DISABLED'].includes(err.code)) {
    await exit();
  }
}

// ------------------------------------------------------------------ 指派 / 结束
const assignOpen = ref(false);
const assignTarget = ref<DelegateGrant | null>(null);
const assignText = ref('');

function openAssign(g: DelegateGrant): void {
  assignTarget.value = g;
  assignText.value = (g.assignee_user_ids || []).join(', ');
  assignOpen.value = true;
}

async function saveAssign(): Promise<void> {
  if (!assignTarget.value) return;
  const ids = assignText.value
    .split(/[\s,，]+/)
    .map((s) => Number(s))
    .filter((n) => Number.isInteger(n) && n > 0);
  try {
    await setAssignees(assignTarget.value.grant_no, ids);
    ElMessage.success('已保存');
    assignOpen.value = false;
    await load();
  } catch (e) {
    ElMessage.error(delegateErrorText(e));
  }
}

async function leave(g: DelegateGrant): Promise<void> {
  try {
    const { value } = await ElMessageBox.prompt('结束后本服务商不能再编辑这家企业的官网（企业可以重新授权）。原因（选填）：', '结束代建', {
      confirmButtonText: '结束',
      confirmButtonClass: 'el-button--danger'
    });
    await leaveProject(g.grant_no, value || '');
    ElMessage.success('已结束');
    await load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') ElMessage.error(delegateErrorText(e));
  }
}

function fmt(t: string | null | undefined): string {
  return t ? t.replace('T', ' ').slice(0, 16) : '—';
}

function statusType(s: string): 'success' | 'info' | 'warning' | 'danger' {
  if (s === 'active') return 'success';
  if (s === 'revoked') return 'danger';
  return 'info';
}

onBeforeRouteLeave(async () => {
  await stopEditing();
});

onBeforeUnmount(() => {
  leaveDelegateEditing();
  resetWebsiteState();
});

onMounted(async () => {
  await load();
  const g = typeof route.query.grant === 'string' ? route.query.grant : '';
  if (g) await enter(g);
});
</script>

<template>
  <div class="site-projects" :class="{ 'site-projects--editing': editing }">
    <template v-if="current">
      <ElAlert class="site-projects__banner" type="warning" :closable="false" show-icon>
        <template #title>
          <div class="flex flex-wrap items-center gap-8px">
            <b>你正在代「{{ companyName }}」编辑官网</b>
            <span class="text-12px">授权至 {{ fmt(current.expires_at) }}；所有操作企业都能在访问记录里看到。数据来源只能用企业已选好的。</span>
            <span class="flex-1" />
            <ElTag v-if="pendingRequest" type="warning">发布申请待企业确认</ElTag>
            <ElButton v-if="pendingRequest" size="small" @click="cancelRequest">撤回申请</ElButton>
            <ElButton size="small" type="primary" @click="submitPublish">{{ current.allow_direct_publish ? '发布上线' : '提交发布申请' }}</ElButton>
            <ElButton size="small" @click="exit">退出代建</ElButton>
          </div>
        </template>
      </ElAlert>
      <div v-if="editing && editor" class="site-projects__editor">
        <component :is="editor" />
      </div>
      <ElResult v-else-if="editorMissing" icon="info" title="官网编辑器还没上线" sub-title="请稍后再试" />
    </template>

    <div v-else class="p-16px">
      <ElCard shadow="never">
        <template #header>
          <div class="flex items-center gap-12px">
            <b>官网代建</b>
            <span class="text-12px text-gray-500">企业授权后在这里代为编辑官网；发布默认需要企业确认</span>
            <span class="flex-1" />
            <ElButton @click="load">刷新</ElButton>
          </div>
        </template>
        <ElAlert v-if="disabled" type="info" :closable="false" title="官网代建暂未开放" />
        <ElTable v-else v-loading="loading" :data="items" border>
          <ElTableColumn label="企业" min-width="160">
            <template #default="{ row }">
              <div>{{ row.company_name }}</div>
              <div class="text-12px text-gray-500">服务单 {{ row.work_order_no }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="官网" width="140">
            <template #default="{ row }">{{ row.site ? row.site.slug : '未开通' }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="100">
            <template #default="{ row }">
              <ElTag :type="statusType(row.effective_status)">{{ STATUS_TEXT[row.effective_status] || row.effective_status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="有效期至" width="150">
            <template #default="{ row }">{{ fmt(row.expires_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="发布" width="110">
            <template #default="{ row }">{{ row.allow_direct_publish ? '可直接发布' : '需企业确认' }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="220" fixed="right">
            <template #default="{ row }">
              <template v-if="row.effective_status === 'active'">
                <ElButton link type="primary" :disabled="!row.site" @click="open(row)">进入编辑</ElButton>
                <ElButton link type="primary" @click="openAssign(row)">指派员工</ElButton>
                <ElButton link type="danger" @click="leave(row)">结束</ElButton>
              </template>
              <span v-else class="text-12px text-gray-500">{{ row.revoke_reason || '' }}</span>
            </template>
          </ElTableColumn>
          <template #empty>
            <ElEmpty description="还没有企业授权给你代建官网" />
          </template>
        </ElTable>
      </ElCard>
    </div>

    <ElDialog v-model="assignOpen" title="指派员工" width="460px">
      <p class="mb-8px text-12px text-gray-500">填本企业员工的用户 ID（逗号分隔，最多 20 人）。管理员不用指派也能进入。</p>
      <ElInput v-model="assignText" type="textarea" :rows="3" placeholder="例如：1203, 1204" />
      <template #footer>
        <ElButton @click="assignOpen = false">取消</ElButton>
        <ElButton type="primary" @click="saveAssign">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.site-projects--editing {
  display: flex;
  flex-direction: column;
  height: 100%;
}
.site-projects__banner {
  flex: none;
  border-radius: 0;
}
.site-projects__editor {
  flex: 1;
  min-height: 0;
}
</style>
