<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElButton,
  ElCard,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElProgress,
  ElTable,
  ElTableColumn,
  ElTabPane,
  ElTabs,
  ElTag,
  ElTooltip,
} from 'element-plus';
import type { FormInstance, FormRules } from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import {
  type HsQuota,
  type HsSystem,
  createHsSystem,
  fetchHsMe,
  fetchHsSystems,
  undeployHsSystem,
} from '@/service/api/hardsys';
import { useHardsysStore } from '@/store/modules/hardsys';
// 审计 Z-178：错误提示统一走公共层，不把英文原文 / 异常信息直接给用户
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import ModelSettings from '@/views/hardsys-studio/modules/model-settings.vue';
import SystemDrawer from './modules/system-drawer.vue';

/**
 * 基础设置 → 写死系统设置。
 *
 * Tab「系统」：列表 + 新建（走工作台新建页）+ 右侧抽屉（概览 / 部署、可见性、平台权限、角色映射、审计）。
 * Tab「AI 模型」：阶段路由与评测基线（第 2 批）。
 * 只有企业超管 / 管理员能进（后端 hs.admin），普通成员打开直接提示。
 */
defineOptions({ name: 'BasicSettingsHardsysSettings' });

const route = useRoute();
const router = useRouter();
const hardsysStore = useHardsysStore();
const activeTab = ref<'systems' | 'models'>('systems');

const loading = ref(false);
const forbidden = ref(false);
const items = ref<HsSystem[]>([]);
const quota = ref<HsQuota | null>(null);

const drawerId = ref<number | null>(null);
const drawerVisible = ref(false);

async function load() {
  loading.value = true;
  try {
    const me = await fetchHsMe();
    if (!me.can_manage) {
      forbidden.value = true;
      return;
    }
    const data = await fetchHsSystems();
    items.value = data.items;
    quota.value = data.quota;
  } catch (err) {
    const status = (err as { response?: { status?: number } })?.response?.status;
    if (status === 403) {
      forbidden.value = true;
    } else {
      ElMessage.error(jdy2ErrorMessage(err, '加载失败'));
    }
  } finally {
    loading.value = false;
  }
}

onMounted(async () => {
  await load();
  // 从工作台「管理 / 部署」跳回来：直接打开对应抽屉
  const q = Number(Array.isArray(route.query.systemId) ? route.query.systemId[0] : route.query.systemId);
  if (Number.isFinite(q) && q > 0 && items.value.some((s) => s.id === q)) openDrawer(q);
});

// ---------- 新建 ----------

/** 新建走工作台新建页（名称 / 一句话需求 / 上传材料 / 参考系统 → 直接启动 AI 产品经理） */
function openStudioNew() {
  router.push({ name: 'hardsys-studio' });
}

function openStudio(row: HsSystem) {
  router.push({ name: 'hardsys-studio', query: { systemId: String(row.id) } });
}

/** 保留的「只建壳不启动 PM」对话框（给手工部署现成代码用） */
const createVisible = ref(false);
const createFormRef = ref<FormInstance>();
const createForm = reactive({ slug: '', name: '', description: '' });
const creating = ref(false);
const createRules: FormRules = {
  slug: [
    { required: true, message: '请填写标识', trigger: 'blur' },
    { pattern: /^[a-z][a-z0-9-]{1,19}$/, message: '小写字母开头，仅含小写字母 / 数字 / 短横线，2～20 位', trigger: 'blur' },
  ],
  name: [{ required: true, message: '请填写名称', trigger: 'blur' }],
};

function openCreate() {
  createForm.slug = '';
  createForm.name = '';
  createForm.description = '';
  createVisible.value = true;
}

async function submitCreate() {
  if (!createFormRef.value) return;
  const ok = await createFormRef.value.validate().catch(() => false);
  if (!ok) return;
  creating.value = true;
  try {
    const created = await createHsSystem({
      slug: createForm.slug,
      name: createForm.name,
      description: createForm.description || null,
    });
    ElMessage.success('已创建，接下来可以部署');
    createVisible.value = false;
    await load();
    openDrawer(created.id);
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '创建失败'));
  } finally {
    creating.value = false;
  }
}

// ---------- 行操作 ----------

function openDrawer(id: number) {
  drawerId.value = id;
  drawerVisible.value = true;
}

function openSystem(row: HsSystem) {
  router.push({
    name: 'hardsys_view',
    query: { systemId: String(row.id), tabTitle: encodeURIComponent(row.name) },
  });
}

async function undeploy(row: HsSystem) {
  try {
    await ElMessageBox.confirm(`停掉「${row.name}」的沙箱？成员将无法再打开，数据保留，可随时重新部署。`, '确认下线', {
      type: 'warning',
      confirmButtonText: '下线',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  try {
    await undeployHsSystem(row.id);
    ElMessage.success('已下线');
    await Promise.all([load(), hardsysStore.load()]);
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '下线失败'));
  }
}

async function onDrawerChanged() {
  await Promise.all([load(), hardsysStore.load()]);
}

// ---------- 展示 ----------

const statusTag = (s: HsSystem): { type: 'success' | 'info' | 'warning' | 'danger'; text: string } => {
  if (s.deployed) return { type: 'success', text: '运行中' };
  if (s.status === 'failed') return { type: 'danger', text: '部署失败' };
  if (s.status === 'deploying') return { type: 'warning', text: '部署中' };
  if (s.status === 'stopped') return { type: 'info', text: '已下线' };
  return { type: 'info', text: '未部署' };
};

function visibilityText(s: HsSystem) {
  const v = s.visibility;
  if (v.all) return '全员';
  const parts: string[] = [];
  const levelNames: Record<string, string> = { super_admin: '超管', admin: '管理员', employee: '员工' };
  if (v.levels.length) parts.push(v.levels.map((l) => levelNames[l] ?? l).join('/'));
  if (v.dept_ids.length) parts.push(`${v.dept_ids.length} 个部门`);
  if (v.user_ids.length) parts.push(`${v.user_ids.length} 人`);
  return parts.length ? parts.join(' + ') : '仅超管';
}

const cpuPercent = computed(() =>
  quota.value && quota.value.cpu_total > 0 ? Math.min(100, Math.round((quota.value.cpu_used / quota.value.cpu_total) * 100)) : 0,
);
const memPercent = computed(() =>
  quota.value && quota.value.mem_total_mb > 0
    ? Math.min(100, Math.round((quota.value.mem_used_mb / quota.value.mem_total_mb) * 100))
    : 0,
);
</script>

<template>
  <div class="hs-settings h-full flex flex-col gap-12px overflow-auto p-12px">
    <ElCard v-if="forbidden" shadow="never">
      <ElEmpty description="只有企业超级管理员 / 管理员可以管理写死系统" />
    </ElCard>

    <template v-else>
      <ElCard shadow="never" class="shrink-0" body-class="pt-6px! pb-0!">
        <ElTabs v-model="activeTab">
          <ElTabPane label="系统" name="systems" />
          <ElTabPane label="AI 模型" name="models" />
        </ElTabs>
      </ElCard>

      <ElCard v-if="activeTab === 'models'" shadow="never" class="flex-1">
        <ModelSettings />
      </ElCard>

      <ElCard v-if="activeTab === 'systems'" shadow="never" class="shrink-0">
        <div class="flex flex-wrap items-center gap-16px">
          <div class="flex-1 min-w-240px">
            <div class="text-16px font-600">写死系统</div>
            <div class="mt-4px text-12px text-#909399">
              AI 产品经理先联网研究、挖需求、出计划书，再生成原型与代码；每套系统独立运行在无网沙箱里，由平台网关统一登录与授权。
            </div>
          </div>
          <div v-if="quota" class="w-220px">
            <div class="flex items-center justify-between text-12px text-#606266">
              <span>CPU</span>
              <span>{{ quota.cpu_used }} / {{ quota.cpu_total }} 核</span>
            </div>
            <ElProgress :percentage="cpuPercent" :show-text="false" :stroke-width="6" />
            <div class="mt-6px flex items-center justify-between text-12px text-#606266">
              <span>内存</span>
              <span>{{ quota.mem_used_mb }} / {{ quota.mem_total_mb }} MB</span>
            </div>
            <ElProgress :percentage="memPercent" :show-text="false" :stroke-width="6" />
          </div>
          <div class="flex items-center gap-8px">
            <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
            <ElTooltip content="只建壳、不启动 AI 产品经理（手工部署现成代码时用）" placement="bottom">
              <ElButton @click="openCreate">仅建壳</ElButton>
            </ElTooltip>
            <ElButton type="primary" :icon="Plus" @click="openStudioNew">新建系统</ElButton>
          </div>
        </div>
      </ElCard>

      <ElCard v-if="activeTab === 'systems'" shadow="never" class="flex-1" body-class="p-0!">
        <ElTable v-loading="loading" :data="items" stripe style="width: 100%">
          <ElTableColumn label="名称" min-width="200">
            <template #default="{ row }">
              <div class="flex flex-col">
                <span class="font-500">{{ row.name }}</span>
                <span class="text-12px text-#909399">{{ row.slug }} · {{ row.entry_path }}</span>
              </div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">
              <ElTag :type="statusTag(row).type" size="small" effect="light">{{ statusTag(row).text }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="可见范围" min-width="150">
            <template #default="{ row }">{{ visibilityText(row) }}</template>
          </ElTableColumn>
          <ElTableColumn label="资源" width="140">
            <template #default="{ row }">
              <span v-if="row.deployment">{{ row.deployment.cpus }} 核 / {{ row.deployment.memory_mb }} MB</span>
              <span v-else class="text-#c0c4cc">-</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="最近部署" width="170">
            <template #default="{ row }">
              <ElTooltip v-if="row.deployment" :content="row.deployment.label || ''" :disabled="!row.deployment.label">
                <span>{{ row.deployment.deployed_at ? String(row.deployment.deployed_at).slice(0, 16).replace('T', ' ') : '-' }}</span>
              </ElTooltip>
              <span v-else class="text-#c0c4cc">-</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="260" fixed="right">
            <template #default="{ row }">
              <ElButton link type="primary" @click="openStudio(row)">工作台</ElButton>
              <ElButton link type="primary" @click="openDrawer(row.id)">管理</ElButton>
              <ElButton v-if="row.deployed" link type="primary" @click="openSystem(row)">打开</ElButton>
              <ElButton v-if="row.deployed" link type="danger" @click="undeploy(row)">下线</ElButton>
            </template>
          </ElTableColumn>
          <template #empty>
            <ElEmpty description="还没有写死系统，点「新建系统」让 AI 产品经理开始">
              <ElButton type="primary" @click="openStudioNew">新建系统</ElButton>
            </ElEmpty>
          </template>
        </ElTable>
      </ElCard>
    </template>

    <ElDialog v-model="createVisible" title="新建写死系统" width="480px" destroy-on-close>
      <ElForm ref="createFormRef" :model="createForm" :rules="createRules" label-width="72px">
        <ElFormItem label="标识" prop="slug">
          <ElInput v-model="createForm.slug" placeholder="如 safety；决定入口地址 /hs/{标识}/，建后不可改" maxlength="20" />
        </ElFormItem>
        <ElFormItem label="名称" prop="name">
          <ElInput v-model="createForm.name" placeholder="左侧栏显示的名字，如 安全管理系统" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="说明" prop="description">
          <ElInput v-model="createForm.description" type="textarea" :rows="3" maxlength="2000" placeholder="选填" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="createVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="creating" @click="submitCreate">创建</ElButton>
      </template>
    </ElDialog>

    <SystemDrawer v-model="drawerVisible" :system-id="drawerId" @changed="onDrawerChanged" />
  </div>
</template>
