<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElMessage,
  ElMessageBox,
  ElRadio,
  ElRadioGroup,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import {
  fetchAdminCapabilities,
  fetchAdminRoleTypes,
  fetchFlowOptions,
  fetchRoleTypePublishImpact,
  offlineAdminRoleType,
  publishAdminRoleType,
} from '@/service/api/partner-core';
import { CAPABILITIES, SUBJECT_TYPES, capabilityName, handlePartnerError } from '@/components/partner';
import RoleEditor from './modules/role-editor.vue';

/**
 * 平台管理 → 伙伴角色类型（P1 §2.3、§6.5；契约 §8 J 行）。
 *
 * 编辑只存草稿；「发布」前先拉影响预览（新增 / 减少了哪些能力、影响多少存量身份），
 * 减少能力时选择生效方式：默认各身份下次续费时生效；「合规强制」立即生效，需要另一位平台管理员复核（服务端返回待复核）。
 * 下线后不能新申请，已有身份不受影响；被引用过的角色只能下线不能删除，所以页面上没有删除按钮。
 */
defineOptions({ name: 'PlatformManagePartnerRoles' });

const STATUS: Record<string, { label: string; type: 'success' | 'warning' | 'info' | 'danger' }> = {
  DRAFT: { label: '草稿', type: 'info' },
  PUBLISHED: { label: '已发布', type: 'success' },
  OFFLINE: { label: '已下线', type: 'warning' },
};

const loading = ref(false);
const roles = ref<Api.PartnerCore.RoleType[]>([]);
const capabilities = ref<Api.PartnerCore.Capability[]>(CAPABILITIES);
const flowOptions = ref<Api.PartnerCore.FlowOption[] | null>(null);

const editorOpen = ref(false);
const editing = ref<Api.PartnerCore.RoleType | null>(null);

const sorted = computed(() => [...roles.value].sort((a, b) => (a.sort ?? 0) - (b.sort ?? 0) || a.id - b.id));

async function load() {
  loading.value = true;
  try {
    roles.value = await fetchAdminRoleTypes();
  } catch (e) {
    handlePartnerError(e, '角色类型加载失败');
  } finally {
    loading.value = false;
  }
}

async function loadDicts() {
  // 能力字典接口失败时用前端兜底清单（P1 §2.2），不影响编辑
  try {
    const list = await fetchAdminCapabilities();
    if (list.length) capabilities.value = list;
  } catch {
    capabilities.value = CAPABILITIES;
  }
  flowOptions.value = await fetchFlowOptions();
}

onMounted(() => {
  load();
  loadDicts();
});

function openCreate() {
  editing.value = null;
  editorOpen.value = true;
}

function openEdit(r: Api.PartnerCore.RoleType) {
  editing.value = r;
  editorOpen.value = true;
}

function onSaved() {
  ElMessage.success('已保存草稿，发布后对存量身份生效');
  load();
}

function capNames(r: Api.PartnerCore.RoleType) {
  return (r.capabilities ?? []).map((c) => capabilityName(c.code, capabilities.value));
}

// ---------------- 发布 ----------------

const publishOpen = ref(false);
const publishRole = ref<Api.PartnerCore.RoleType | null>(null);
const impact = ref<Api.PartnerCore.PublishImpact | null>(null);
const impactLoading = ref(false);
const removalMode = ref<'NEXT_RENEWAL' | 'IMMEDIATE'>('NEXT_RENEWAL');
const publishing = ref(false);

async function openPublish(r: Api.PartnerCore.RoleType) {
  publishRole.value = r;
  impact.value = null;
  removalMode.value = 'NEXT_RENEWAL';
  publishOpen.value = true;
  impactLoading.value = true;
  try {
    impact.value = await fetchRoleTypePublishImpact(r.id);
  } catch (e) {
    handlePartnerError(e, '影响预览失败');
    publishOpen.value = false;
  } finally {
    impactLoading.value = false;
  }
}

const hasRemoval = computed(() => (impact.value?.removed_capabilities?.length ?? 0) > 0);

async function confirmPublish() {
  if (!publishRole.value) return;
  let reason = '';
  if (hasRemoval.value && removalMode.value === 'IMMEDIATE') {
    try {
      const r = await ElMessageBox.prompt('合规强制会立即收回能力并通知伙伴，需要另一位平台管理员复核。请填写原因：', '合规强制', {
        inputValidator: (v) => (v && v.trim().length >= 4) || '请填写至少 4 个字的原因',
        confirmButtonText: '提交复核',
        cancelButtonText: '取消',
      });
      reason = r.value.trim();
    } catch {
      return;
    }
  }
  publishing.value = true;
  try {
    await publishAdminRoleType(publishRole.value.id, {
      removal_mode: hasRemoval.value ? removalMode.value : undefined,
      reason: reason || undefined,
    });
    ElMessage.success(hasRemoval.value && removalMode.value === 'IMMEDIATE' ? '已提交，等待另一位管理员复核' : '已发布');
    publishOpen.value = false;
    load();
  } catch (e) {
    handlePartnerError(e, '发布失败');
  } finally {
    publishing.value = false;
  }
}

async function offline(r: Api.PartnerCore.RoleType) {
  let reason = '';
  try {
    const res = await ElMessageBox.prompt(
      `下线「${r.name}」后不能再新申请，已有身份可以用到期，之后按平台原因转入退出（年费按天退、保证金冻结期为 0）。请填写原因：`,
      '下线角色类型',
      {
        inputValidator: (v) => (v && v.trim().length >= 4) || '请填写至少 4 个字的原因',
        confirmButtonText: '确认下线',
        cancelButtonText: '取消',
        type: 'warning',
      },
    );
    reason = res.value.trim();
  } catch {
    return;
  }
  try {
    await offlineAdminRoleType(r.id, reason);
    ElMessage.success('已下线');
    load();
  } catch (e) {
    handlePartnerError(e, '下线失败');
  }
}
</script>

<template>
  <div class="partner-admin-page">
    <ElCard class="card-wrapper" shadow="never">
      <div class="page-head">
        <div>
          <h1 class="page-title">伙伴角色类型</h1>
          <p class="page-subtitle">每个角色能做什么（能力）、谁能申请（入驻资质）、和其他角色的关系。改动先存草稿，发布后生效。</p>
        </div>
        <div class="head-actions">
          <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
          <ElButton type="primary" :icon="Plus" @click="openCreate">新建角色类型</ElButton>
        </div>
      </div>

      <ElTable v-loading="loading" :data="sorted" border stripe>
        <ElTableColumn label="角色" min-width="180">
          <template #default="{ row }">
            <div class="cell-main">{{ row.name }}</div>
            <div class="muted mono">{{ row.code }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="130">
          <template #default="{ row }">
            <ElTag size="small" :type="STATUS[row.status]?.type ?? 'info'">{{ STATUS[row.status]?.label ?? row.status }}</ElTag>
            <ElTag v-if="row.has_draft_changes" size="small" type="warning" effect="plain" class="ml-4px">有未发布改动</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="允许主体" min-width="160">
          <template #default="{ row }">
            {{ (row.subject_types ?? []).map((t: Api.PartnerCore.SubjectType) => SUBJECT_TYPES[t] ?? t).join('、') || '—' }}
          </template>
        </ElTableColumn>
        <ElTableColumn label="能力" min-width="260">
          <template #default="{ row }">
            <span class="muted">{{ capNames(row).length }} 项：</span>{{ capNames(row).slice(0, 4).join('、') }}<span v-if="capNames(row).length > 4">…</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="自助申请" width="90" align="center">
          <template #default="{ row }">{{ row.self_apply ? '是' : '否' }}</template>
        </ElTableColumn>
        <ElTableColumn label="版本 / 身份数" width="120" align="center">
          <template #default="{ row }">v{{ row.version ?? 1 }} / {{ row.membership_count ?? '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="200" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="openEdit(row)">编辑</ElButton>
            <ElButton
              v-if="row.status !== 'PUBLISHED' || row.has_draft_changes"
              link
              type="success"
              @click="openPublish(row)"
            >
              发布
            </ElButton>
            <ElButton v-if="row.status === 'PUBLISHED'" link type="danger" @click="offline(row)">下线</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <RoleEditor
      v-model="editorOpen"
      :role="editing"
      :capabilities="capabilities"
      :roles="roles"
      :flow-options="flowOptions"
      @saved="onSaved"
    />

    <ElDialog v-model="publishOpen" :title="`发布 · ${publishRole?.name ?? ''}`" width="560px" align-center>
      <div v-loading="impactLoading" class="impact">
        <template v-if="impact">
          <p>
            影响存量身份 <strong>{{ impact.affected_memberships }}</strong> 个。
          </p>
          <div v-if="impact.added_capabilities.length" class="impact-row">
            <span class="impact-label">新增能力（立即生效）</span>
            <ElTag v-for="c in impact.added_capabilities" :key="c" type="success" size="small">{{ capabilityName(c, capabilities) }}</ElTag>
          </div>
          <div v-if="impact.removed_capabilities.length" class="impact-row">
            <span class="impact-label">减少能力</span>
            <ElTag v-for="c in impact.removed_capabilities" :key="c" type="danger" size="small">{{ capabilityName(c, capabilities) }}</ElTag>
          </div>
          <p v-if="!impact.added_capabilities.length && !impact.removed_capabilities.length" class="muted">能力没有变化，只更新基本信息、资质或关系。</p>
          <template v-if="hasRemoval">
            <ElRadioGroup v-model="removalMode" class="removal">
              <ElRadio value="NEXT_RENEWAL">各身份下次续费时生效（默认）</ElRadio>
              <ElRadio value="IMMEDIATE">合规强制：立即生效（需双人复核，并通知伙伴）</ElRadio>
            </ElRadioGroup>
          </template>
          <ElAlert v-for="n in impact.notes ?? []" :key="n" type="info" :closable="false" :title="n" class="mt-8px" />
        </template>
      </div>
      <template #footer>
        <ElButton @click="publishOpen = false">取消</ElButton>
        <ElButton type="primary" :disabled="!impact" :loading="publishing" @click="confirmPublish">确认发布</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.page-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.head-actions {
  display: flex;
  gap: 8px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.page-subtitle {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.cell-main {
  font-weight: 500;
}

.muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}

.impact {
  min-height: 80px;

  p {
    margin: 0 0 10px;
  }
}

.impact-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-bottom: 10px;
}

.impact-label {
  margin-right: 4px;
  font-size: 13px;
  color: var(--el-text-color-regular);
}

.removal {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 6px;
  margin-top: 6px;
}
</style>
