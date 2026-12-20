<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type AdminPermAccessLevel,
  type AdminPermDomainKey,
  type AdminPermGroupDetailDto,
  type AdminPermGroupDto,
  createAdminPermGroup,
  deleteAdminPermGroup,
  fetchAdminPermDomains,
  fetchAdminPermGroupDetail,
  fetchAdminPermGroups,
  saveAdminPermBuildScope,
  saveAdminPermGroupItems,
  saveAdminPermGroupMembers,
  updateAdminPermGroup,
} from '@/service/api/admin-perm';
import {
  MemberPickerCancelledError,
  type PickerMember,
  useMemberPicker,
} from '@/features/member-picker';
import GroupTree from './GroupTree.vue';
import PermissionContent from './PermissionContent.vue';

defineOptions({ name: 'OrgPermissionAdminPermission' });

type SystemTabKey = AdminPermDomainKey;

interface AdminGroup {
  id: string;
  name: string;
  memberCount?: number;
}

interface FormDesignerColumnScope {
  systemId: number;
  columnId: number;
}

interface PermissionItemState {
  edit?: boolean;
  view?: boolean;
  mode?: string;
  columnScopes?: FormDesignerColumnScope[];
}

type PermissionStateMap = Record<string, PermissionItemState>;

interface SystemTab {
  key: SystemTabKey;
  name: string;
  icon: string;
}

const DEFAULT_TABS: SystemTab[] = [
  { key: 'cloud', name: '云平台系统', icon: 'menu-platform-manage' },
  { key: 'basic', name: '基础设置', icon: 'menu-basic-settings' },
];

/** 界面仅「编辑」复选框的权限：取消勾选应落库 none，不可残留 view */
const EDIT_ONLY_PERM_KEYS = new Set([
  'wechatService',
  'formDesignerMaintain',
  'dataFactory',
  'messagePush',
  'approvalFlow',
  'qrCodeSettings',
  'internalOrg',
  'systemConfig',
  'productCenter',
  'aiStudio', // jdy2-r1
  'aiStudioEdit', // jdy2-r1
  'aiExperts', // jdy2-r1
  'aiCubeBuild', // jdy2-r1
  'aiInsight', // jdy2-r1
  'aiInsightReport', // jdy2-r1
  'aiTools', // jdy2-r1
  'customPage', // jdy2-r1
  'survey', // jdy2-r1
  'aiGuide', // jdy2-r1
]);

function createDefaultPermissions(tab: SystemTabKey): PermissionStateMap {
  if (tab === 'basic') {
    return {
      formDesignerSystem: { mode: 'all', columnScopes: [] },
      formDesignerMaintain: { edit: false },
      dataFactory: { edit: false },
      messagePush: { edit: false },
      approvalFlow: { edit: false },
      qrCodeSettings: { edit: false },
      // jdy2-r1 AI 应用权限默认值
      aiStudio: { edit: false },
      aiStudioEdit: { edit: false },
      aiExperts: { edit: false },
      aiCubeBuild: { edit: false },
      aiInsight: { edit: false },
      aiInsightReport: { edit: false },
      aiTools: { edit: false },
      customPage: { edit: false },
      survey: { edit: false },
      aiGuide: { edit: false },
    };
  }
  return {
    internalOrg: { edit: false },
    systemConfig: { edit: false },
    productCenter: { edit: false },
    myApp: { view: false },
    enterpriseCert: { mode: 'view' },
    wechatService: { edit: false },
    messagePush: { edit: false },
  };
}

function detailToPermissions(
  detail: AdminPermGroupDetailDto,
  tab: SystemTabKey,
): PermissionStateMap {
  const next = createDefaultPermissions(tab);
  for (const item of detail.items ?? []) {
    const key = item.perm_key;
    const level = item.access_level;
    if (key === 'enterpriseCert') {
      next[key] = { mode: level === 'edit' ? 'edit' : 'view' };
    } else if (EDIT_ONLY_PERM_KEYS.has(key)) {
      // 仅编辑项：历史 view 残留按未授权展示，避免未勾选却仍保存为 view
      next[key] = { edit: level === 'edit', view: false };
    } else if (level === 'edit') {
      next[key] = { ...(next[key] ?? {}), edit: true, view: true };
    } else if (level === 'view') {
      next[key] = { ...(next[key] ?? {}), edit: false, view: true };
    } else {
      next[key] = { ...(next[key] ?? {}), edit: false, view: false };
    }
  }

  const scope = detail.build_scope;
  if (scope) {
    next.formDesignerSystem = {
      mode: scope.scope_mode === 'custom' ? 'custom' : 'all',
      columnScopes: (scope.scopes ?? [])
        .filter((s) => s.system_app_id > 0 && (s.column_id ?? 0) > 0)
        .map((s) => ({
          systemId: s.system_app_id,
          columnId: Number(s.column_id),
        })),
    };
  }

  return next;
}

function permissionsToItems(permissions: PermissionStateMap): Array<{
  perm_key: string;
  access_level: AdminPermAccessLevel;
}> {
  const items: Array<{ perm_key: string; access_level: AdminPermAccessLevel }> = [];
  for (const [key, state] of Object.entries(permissions)) {
    if (key !== 'formDesignerSystem') {
      if (key === 'enterpriseCert') {
        const mode = state.mode === 'edit' ? 'edit' : 'view';
        items.push({ perm_key: key, access_level: mode });
      } else if (EDIT_ONLY_PERM_KEYS.has(key)) {
        // 仅「编辑」项：勾选=edit，未勾选=none（忽略残留 view）
        items.push({ perm_key: key, access_level: state.edit ? 'edit' : 'none' });
      } else if (state.edit) {
        items.push({ perm_key: key, access_level: 'edit' });
      } else if (state.view) {
        items.push({ perm_key: key, access_level: 'view' });
      } else {
        items.push({ perm_key: key, access_level: 'none' });
      }
    }
  }
  return items;
}

function membersFromDetail(detail: AdminPermGroupDetailDto): PickerMember[] {
  return (detail.members ?? []).map((m) => ({
    id: String(m.iam_user_id),
    name: m.display_name || `成员${m.iam_user_id}`,
    jobNo: m.employee_no || '',
    department: '',
    orgId: '',
    permissionRole: m.permission_level === 'admin' ? 'admin' : 'employee',
    status: 'normal',
  }));
}

function mapGroupDto(g: AdminPermGroupDto): AdminGroup {
  return {
    id: String(g.id),
    name: g.name,
    memberCount: g.member_count,
  };
}

const systemTabs = ref<SystemTab[]>([...DEFAULT_TABS]);
const { open: openMemberPicker } = useMemberPicker();

const activeGroupId = ref('');
const adminListData = ref<PickerMember[]>([]);
const permissionsData = ref<PermissionStateMap>(createDefaultPermissions('cloud'));
// jdy2-r1-tab-query：从「AI 系统设置 → 权限设置」跳过来时带 ?tab=basic，直接打开基础设置
const activeSystemTab = ref<SystemTabKey>(new URLSearchParams(window.location.search).get('tab') === 'basic' ? 'basic' : 'cloud');
const groupKeyword = ref('');
const sidebarWidth = ref(330);
const minSidebarWidth = 280;
const maxSidebarWidth = 460;
const isResizing = ref(false);
const saving = ref(false);
const loading = ref(false);
const pageLoading = ref(false);

const groupsByTab = ref<Record<SystemTabKey, AdminGroup[]>>({
  cloud: [],
  basic: [],
});

const groupTreeTitle = computed(() =>
  activeSystemTab.value === 'basic' ? '基础设置管理组' : '分组列表',
);

const currentGroups = computed(() => groupsByTab.value[activeSystemTab.value] ?? []);

const groupListData = computed(() => {
  const keyword = groupKeyword.value.trim().toLowerCase();
  const groups = keyword
    ? currentGroups.value.filter((group) => group.name.toLowerCase().includes(keyword))
    : currentGroups.value;
  return groups;
});

const selectedGroup = computed(
  () => currentGroups.value.find((group) => group.id === activeGroupId.value) ?? null,
);

async function loadDomains() {
  try {
    const domains = await fetchAdminPermDomains();
    if (domains.length) {
      systemTabs.value = domains.map((d) => ({
        key: d.domain_key,
        name: d.name,
        icon: d.icon || (d.domain_key === 'basic' ? 'menu-basic-settings' : 'menu-platform-manage'),
      }));
    }
  } catch {
    // 保留默认 tabs
  }
}

async function loadGroups(tab: SystemTabKey) {
  const items = await fetchAdminPermGroups(tab);
  groupsByTab.value = {
    ...groupsByTab.value,
    [tab]: items.map(mapGroupDto),
  };
}

async function loadGroupDetail(groupId: string) {
  if (!groupId) {
    adminListData.value = [];
    permissionsData.value = createDefaultPermissions(activeSystemTab.value);
    return;
  }
  loading.value = true;
  try {
    const detail = await fetchAdminPermGroupDetail(Number(groupId));
    adminListData.value = membersFromDetail(detail);
    permissionsData.value = detailToPermissions(detail, activeSystemTab.value);
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载分组详情失败');
    adminListData.value = [];
    permissionsData.value = createDefaultPermissions(activeSystemTab.value);
  } finally {
    loading.value = false;
  }
}

async function handleSystemTabChange(tabKey: SystemTabKey) {
  if (activeSystemTab.value === tabKey) return;
  activeSystemTab.value = tabKey;
  groupKeyword.value = '';
  pageLoading.value = true;
  try {
    await loadGroups(tabKey);
    const groups = groupsByTab.value[tabKey] ?? [];
    activeGroupId.value = groups[0]?.id ?? '';
    await loadGroupDetail(activeGroupId.value);
  } finally {
    pageLoading.value = false;
  }
}

function handleSelectGroup(groupId: string) {
  if (activeGroupId.value === groupId) return;
  activeGroupId.value = groupId;
  loadGroupDetail(groupId).catch(() => undefined);
}

function validateGroupName(name: string, excludeGroupId?: string) {
  const trimmed = name.trim();
  if (!trimmed) return '分组名称不能为空';
  if (currentGroups.value.some((group) => group.name === trimmed && group.id !== excludeGroupId)) {
    return '分组名称已存在';
  }
  return true;
}

async function handleCreateGroup(name: string) {
  try {
    const created = await createAdminPermGroup(activeSystemTab.value, name.trim());
    await loadGroups(activeSystemTab.value);
    activeGroupId.value = String(created.id);
    await loadGroupDetail(activeGroupId.value);
    ElMessage.success('分组创建成功');
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '创建失败');
  }
}

async function handleUpdateGroup(groupId: string, name: string) {
  const group = currentGroups.value.find((item) => item.id === groupId);
  if (!group || name === group.name) return;
  try {
    await updateAdminPermGroup(Number(groupId), { name: name.trim() });
    await loadGroups(activeSystemTab.value);
    ElMessage.success('分组修改成功');
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '修改失败');
  }
}

async function handleDeleteGroup(groupId: string) {
  try {
    await deleteAdminPermGroup(Number(groupId));
    await loadGroups(activeSystemTab.value);
    const remaining = groupsByTab.value[activeSystemTab.value] ?? [];
    if (activeGroupId.value === groupId) {
      activeGroupId.value = remaining[0]?.id ?? '';
      await loadGroupDetail(activeGroupId.value);
    }
    ElMessage.success('分组已删除');
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '删除失败');
  }
}

async function handleAddMember() {
  if (!activeGroupId.value) {
    ElMessage.warning('请先选择管理组');
    return;
  }

  try {
    const { members } = await openMemberPicker({
      title: '选择成员',
      selectedIds: adminListData.value.map((member) => member.id),
      selectedMembers: adminListData.value,
      params: {
        scene: 'admin-permission',
        systemTab: activeSystemTab.value,
        groupId: activeGroupId.value,
        permission_level: 'admin',
      },
    });
    adminListData.value = members;
  } catch (error) {
    if (error instanceof MemberPickerCancelledError) return;
    throw error;
  }
}

function handleRemoveMember(memberId: string) {
  adminListData.value = adminListData.value.filter((member) => member.id !== memberId);
}

function handleUpdatePermissions(nextPermissions: PermissionStateMap) {
  permissionsData.value = nextPermissions;
}

async function handleSave() {
  if (!activeGroupId.value) {
    ElMessage.warning('请先选择管理组');
    return;
  }

  if (activeSystemTab.value === 'basic') {
    const formDesignerSystem = permissionsData.value.formDesignerSystem;
    if (formDesignerSystem?.mode === 'custom' && !(formDesignerSystem.columnScopes?.length ?? 0)) {
      ElMessage.warning('请选择表单设计器可维护的系统与栏目');
      return;
    }
  }

  const groupId = Number(activeGroupId.value);
  const iamUserIds = adminListData.value
    .map((m) => Number(m.id))
    .filter((id) => Number.isFinite(id) && id > 0);

  saving.value = true;
  try {
    await saveAdminPermGroupMembers(groupId, iamUserIds);
    await saveAdminPermGroupItems(groupId, permissionsToItems(permissionsData.value));

    if (activeSystemTab.value === 'basic') {
      const fds = permissionsData.value.formDesignerSystem;
      const mode = fds?.mode === 'custom' ? 'custom' : 'all';
      const scopes =
        mode === 'custom'
          ? (fds?.columnScopes ?? []).map((s) => ({
              system_app_id: s.systemId,
              column_id: s.columnId,
            }))
          : [];
      await saveAdminPermBuildScope(groupId, mode, scopes);
    }

    await loadGroups(activeSystemTab.value);
    await loadGroupDetail(activeGroupId.value);
    ElMessage.success('保存成功');
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '保存失败');
  } finally {
    saving.value = false;
  }
}

function handleResizeStart(event: MouseEvent) {
  event.preventDefault();
  isResizing.value = true;
  const startX = event.clientX;
  const startWidth = sidebarWidth.value;
  const handleMouseMove = (moveEvent: MouseEvent) => {
    const nextWidth = startWidth + moveEvent.clientX - startX;
    sidebarWidth.value = Math.min(maxSidebarWidth, Math.max(minSidebarWidth, nextWidth));
  };
  const handleMouseUp = () => {
    isResizing.value = false;
    document.removeEventListener('mousemove', handleMouseMove);
    document.removeEventListener('mouseup', handleMouseUp);
    document.body.style.cursor = '';
    document.body.style.userSelect = '';
  };
  document.body.style.cursor = 'col-resize';
  document.body.style.userSelect = 'none';
  document.addEventListener('mousemove', handleMouseMove);
  document.addEventListener('mouseup', handleMouseUp);
}

onMounted(async () => {
  pageLoading.value = true;
  try {
    await loadDomains();
    await loadGroups(activeSystemTab.value);
    const groups = groupsByTab.value[activeSystemTab.value] ?? [];
    activeGroupId.value = groups[0]?.id ?? '';
    await loadGroupDetail(activeGroupId.value);
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '加载管理员权限失败');
  } finally {
    pageLoading.value = false;
  }
});
</script>

<template>
  <div v-loading="pageLoading" class="admin-permission-page">
    <div class="admin-permission-page__tabs-panel">
      <div class="admin-permission-page__tabs">
        <button
          v-for="tab in systemTabs"
          :key="tab.key"
          type="button"
          class="admin-permission-page__tab"
          :class="{ 'is-active': activeSystemTab === tab.key }"
          @click="handleSystemTabChange(tab.key)"
        >
          <span class="admin-permission-page__tab-icon-wrap">
            <SvgIcon :local-icon="tab.icon" class="admin-permission-page__tab-icon" />
          </span>
          <span>{{ tab.name }}</span>
        </button>
      </div>
    </div>

    <div class="org-page admin-permission-page__body">
      <GroupTree
        class="org-sidebar admin-permission-sidebar"
        :style="{ width: `${sidebarWidth}px` }"
        :groups="groupListData"
        :selected-id="activeGroupId"
        :keyword="groupKeyword"
        :title="groupTreeTitle"
        :validate-name="validateGroupName"
        @update:keyword="groupKeyword = $event"
        @select="handleSelectGroup"
        @create="handleCreateGroup"
        @update-group="handleUpdateGroup"
        @delete="handleDeleteGroup"
      />

      <div
        class="org-sidebar-resizer"
        :class="{ 'is-resizing': isResizing }"
        @mousedown="handleResizeStart"
      >
        <SvgIcon local-icon="sidebar-resize-grip" class="org-sidebar-resizer__grip" />
      </div>

      <section v-loading="loading" class="org-main internal-org-main admin-permission-main">
        <PermissionContent
          v-if="selectedGroup"
          :system-tab="activeSystemTab"
          :group-name="selectedGroup.name"
          :members="adminListData"
          :permissions="permissionsData"
          :saving="saving"
          @add-member="handleAddMember"
          @remove-member="handleRemoveMember"
          @update:permissions="handleUpdatePermissions"
          @save="handleSave"
        />
        <div v-else class="admin-permission-page__placeholder">
          <ElEmpty description="请选择或新建管理组" />
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped lang="scss">
.admin-permission-page {
  --admin-perm-gap: 10px;
  display: flex;
  width: 100%;
  height: 100%;
  min-height: 0;
  flex-direction: column;
  overflow: hidden;
}

.admin-permission-page__tabs-panel {
  flex-shrink: 0;
  margin-bottom: var(--admin-perm-gap);
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: #fff;
}

.admin-permission-page__tabs {
  display: flex;
  gap: var(--admin-perm-gap);
  padding: 0 var(--admin-perm-gap);
}

.admin-permission-page__tab {
  display: inline-flex;
  align-items: center;
  gap: var(--admin-perm-gap);
  padding: var(--admin-perm-gap);
  border: none;
  border-bottom: 2px solid transparent;
  background: transparent;
  color: #64748b;
  font-size: 14px;
  line-height: 1.4;
  cursor: pointer;
  transition:
    color 0.15s ease,
    border-color 0.15s ease;

  &:hover:not(.is-active) {
    color: #334155;
  }

  &.is-active {
    color: #1677ff;
    border-bottom-color: #1677ff;
    font-weight: 500;

    .admin-permission-page__tab-icon {
      color: #1677ff;
    }
  }
}

.admin-permission-page__tab-icon-wrap {
  display: inline-flex;
}

.admin-permission-page__tab-icon {
  font-size: 18px;
  color: #64748b;
  transition: color 0.15s ease;
}

.admin-permission-page__body {
  flex: 1;
  min-height: 0;
}

.org-page {
  display: flex;
  width: 100%;
  height: 100%;
  min-height: 0;
  overflow: hidden;
}

.org-sidebar {
  position: relative;
  display: flex;
  height: 100%;
  flex-shrink: 0;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-right: 1px solid #eef0f5;
  border-radius: 8px;
  background: #fff;
}

.org-sidebar-resizer {
  position: relative;
  display: flex;
  flex-shrink: 0;
  width: 10px;
  align-items: center;
  justify-content: center;
  cursor: col-resize;
  background: transparent;

  &::after {
    content: '';
    position: absolute;
    top: 0;
    left: 50%;
    width: 1px;
    height: 100%;
    background: transparent;
    transform: translateX(-50%);
    transition: background 0.15s ease;
  }

  &:hover,
  &.is-resizing {
    background: rgb(22 119 255 / 6%);
  }

  &:hover::after,
  &.is-resizing::after {
    background: #1677ff;
  }

  :deep(.org-sidebar-resizer__grip) {
    position: relative;
    z-index: 1;
    display: block;
    width: 10px !important;
    height: 24px !important;
    flex-shrink: 0;
    color: #c0c4cc;
    opacity: 0.45;
    pointer-events: none;
    transition:
      opacity 0.15s ease,
      color 0.15s ease;
  }

  &:hover :deep(.org-sidebar-resizer__grip),
  &.is-resizing :deep(.org-sidebar-resizer__grip) {
    color: #1677ff;
    opacity: 1;
  }
}

.org-main {
  flex: 1;
  min-width: 0;
}

.internal-org-main {
  display: flex;
  min-width: 0;
  flex: 1;
  flex-direction: column;
  padding: var(--admin-perm-gap);
  overflow-y: auto;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: #fff;
}

.admin-permission-main {
  min-height: 0;
}

.admin-permission-page__placeholder {
  display: flex;
  min-height: 0;
  flex: 1;
  align-items: center;
  justify-content: center;
}

@media (max-width: 768px) {
  .admin-permission-sidebar {
    width: 100% !important;
    max-height: 320px;
  }
}
</style>
