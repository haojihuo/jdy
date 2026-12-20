<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
// jdy2-audit: Z-110 import
import { jdy2ConfirmDiscard, useJdy2UnsavedGuard } from '@/components/jdy2-ui/use-unsaved-guard';
import type { InputInstance } from 'element-plus';
import { ArrowDown, Close, MoreFilled, Plus, Search } from '@element-plus/icons-vue';
import {
  type SysAppAccessMemberDto,
  extractSystemAppErrorMessage,
  fetchSystemAppAccessMembers,
  isSystemAppAuthError,
  saveSystemAppAccessMembers,
} from '@/service/api/system-app';
import { type SystemConfigItem, getSystemConfigList } from '@/service/mock/system-config';
import { useAuthStore } from '@/store/modules/auth';
import { useSystemConfigListStore } from '@/store/modules/system-config-list';
import {
  MEMBER_ROLE_LABEL,
  MemberPickerCancelledError,
  type PickerMember,
  useMemberPicker,
} from '@/features/member-picker';

defineOptions({ name: 'OrgPermissionSystemManage' });

interface MenuGroup {
  key: string;
  title: string;
  items: SystemConfigItem[];
}

const authStore = useAuthStore();
const systemListStore = useSystemConfigListStore();
const { open: openMemberPicker } = useMemberPicker();

const menuSearchKeyword = ref('');
const menuSearchActive = ref(false);
const menuSearchInputRef = ref<InputInstance | null>(null);
const sidebarWidth = ref(300);
const minSidebarWidth = 280;
const maxSidebarWidth = 460;
const isResizing = ref(false);
const listLoading = ref(false);
const membersLoading = ref(false);
const saving = ref(false);
const systems = ref<SystemConfigItem[]>([]);
const selectedSystemId = ref<number | null>(null);
const expandedGroups = ref<Record<string, boolean>>({
  formApp: true,
  other: true,
});

const draftMembers = ref<PickerMember[]>([]);

// jdy2-audit: Z-110 members baseline
// 切换系统时 watch 会直接用接口结果覆盖草稿，没点保存的勾选被静默丢掉。记一份基线，切换 / 离开前比较。
const jdy2MembersBaseline = ref<string | null>(null);
function jdy2MembersSnapshot(): string {
  return draftMembers.value
    .map((member) => member.id)
    .sort()
    .join(',');
}
function jdy2CaptureMembersBaseline(): void {
  jdy2MembersBaseline.value = jdy2MembersSnapshot();
}
function jdy2MembersDirty(): boolean {
  return (
    selectedSystemId.value !== null &&
    !membersLoading.value &&
    jdy2MembersBaseline.value !== null &&
    jdy2MembersSnapshot() !== jdy2MembersBaseline.value
  );
}
useJdy2UnsavedGuard(jdy2MembersDirty, {
  message: '当前系统的授权成员还没有保存，离开后将丢失，是否继续？',
});

function mapAccessMember(m: SysAppAccessMemberDto): PickerMember {
  const level = m.permission_level;
  let permissionRole: PickerMember['permissionRole'] = 'employee';
  if (level === 'super_admin') permissionRole = 'superAdmin';
  else if (level === 'admin') permissionRole = 'admin';

  return {
    id: String(m.iam_user_id),
    name: m.display_name || `成员${m.iam_user_id}`,
    jobNo: m.employee_no || '',
    department: m.primary_department_name || '',
    orgId: '',
    permissionRole,
    status: m.member_status === 'frozen' ? 'frozen' : 'normal',
    email: m.email ?? undefined,
    phone: m.mobile || undefined,
  };
}

const filteredSystems = computed(() => {
  const k = menuSearchKeyword.value.trim().toLowerCase();
  if (!k) return systems.value;
  return systems.value.filter(
    (item) => item.name.toLowerCase().includes(k) || item.code.toLowerCase().includes(k),
  );
});

const menuGroups = computed<MenuGroup[]>(() => [
  {
    key: 'formApp',
    title: '表单应用',
    items: filteredSystems.value,
  },
]);

const selectedSystem = computed(
  () => systems.value.find((item) => item.id === selectedSystemId.value) ?? null,
);

const memberCount = computed(() => draftMembers.value.length);

const memberPageTitle = computed(() => {
  const name = selectedSystem.value?.name?.trim();
  return name ? `${name}-权限成员` : '权限成员';
});

function memberMeta(member: PickerMember) {
  const phone = member.phone?.trim() || member.jobNo || '--';
  const role = MEMBER_ROLE_LABEL[member.permissionRole];
  const statusLabel = member.status === 'frozen' ? '冻结' : '';
  return [phone, member.department?.trim(), role, statusLabel].filter(Boolean).join(' / ');
}

function memberInitial(name: string) {
  return name.trim().charAt(0) || '?';
}

function isManagerRole(member: PickerMember) {
  return member.permissionRole === 'superAdmin' || member.permissionRole === 'admin';
}

async function loadMembersForSystem(systemId: number | null) {
  if (systemId === null) {
    draftMembers.value = [];
    return;
  }

  membersLoading.value = true;
  try {
    const items = await fetchSystemAppAccessMembers(systemId);
    draftMembers.value = items.map(mapAccessMember);
  } catch (error) {
    draftMembers.value = [];
    if (isSystemAppAuthError(error)) {
      ElMessage.warning('登录已失效，请重新登录');
      await authStore.resetStore();
      return;
    }
    ElMessage.error(extractSystemAppErrorMessage(error));
  } finally {
    membersLoading.value = false;
    jdy2CaptureMembersBaseline(); // jdy2-audit: Z-110 baseline after load
  }
}

function toggleGroup(key: string) {
  expandedGroups.value[key] = !expandedGroups.value[key];
}

function expandAllGroups() {
  menuGroups.value.forEach((group) => {
    expandedGroups.value[group.key] = true;
  });
}

function collapseAllGroups() {
  menuGroups.value.forEach((group) => {
    expandedGroups.value[group.key] = false;
  });
}

function handleMenuMore(command: string) {
  if (command === 'expand') {
    expandAllGroups();
    return;
  }
  if (command === 'collapse') {
    collapseAllGroups();
  }
}

function openMenuSearch() {
  menuSearchActive.value = true;
  nextTick(() => {
    menuSearchInputRef.value?.focus();
  });
}

function closeMenuSearchIfIdle() {
  if (!menuSearchKeyword.value.trim()) {
    menuSearchActive.value = false;
  }
}

function handleMenuSearchBlur() {
  window.setTimeout(() => {
    closeMenuSearchIfIdle();
  }, 150);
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

function selectSystem(system: SystemConfigItem) {
  // jdy2-audit: Z-110 confirm switch system
  if (system.id !== selectedSystemId.value && jdy2MembersDirty()) {
    jdy2ConfirmDiscard(true, '当前系统的授权成员还没有保存，切换后将丢失，是否继续？').then((ok) => {
      if (ok) selectedSystemId.value = system.id;
    });
    return;
  }
  selectedSystemId.value = system.id;
}

function removeMember(memberId: string) {
  draftMembers.value = draftMembers.value.filter((member) => member.id !== memberId);
}

async function handleAddMembers() {
  if (selectedSystemId.value === null) return;

  try {
    const { members } = await openMemberPicker({
      title: '添加权限成员',
      selectedIds: draftMembers.value.map((member) => member.id),
      selectedMembers: draftMembers.value,
      blockFrozenSelection: true,
      params: {
        scene: 'system-manage',
        systemId: selectedSystemId.value,
        permission_level: 'admin,employee',
      },
    });
    draftMembers.value = members;
  } catch (error) {
    if (error instanceof MemberPickerCancelledError) return;
    throw error;
  }
}

async function handleSave() {
  if (selectedSystemId.value === null) {
    ElMessage.warning('请先选择系统');
    return;
  }

  const iamUserIds = draftMembers.value
    .map((m) => Number(m.id))
    .filter((id) => Number.isFinite(id) && id > 0);

  saving.value = true;
  try {
    const items = await saveSystemAppAccessMembers(selectedSystemId.value, iamUserIds);
    draftMembers.value = items.map(mapAccessMember);
    jdy2CaptureMembersBaseline(); // jdy2-audit: Z-110 baseline after save
    // 保存后刷新当前用户 CUBE 可见系统（若把自己加入/移出）
    try {
      await systemListStore.fetchAccessibleList();
    } catch {
      // 侧栏刷新失败不影响保存成功提示
    }
    ElMessage.success('保存成功');
  } catch (error) {
    if (isSystemAppAuthError(error)) {
      ElMessage.warning('登录已失效，请重新登录');
      await authStore.resetStore();
      return;
    }
    ElMessage.error(extractSystemAppErrorMessage(error));
  } finally {
    saving.value = false;
  }
}

async function loadSystems() {
  listLoading.value = true;
  try {
    systems.value = await getSystemConfigList();
    if (!systems.value.length) {
      selectedSystemId.value = null;
      draftMembers.value = [];
      return;
    }
    const stillExists = systems.value.some((item) => item.id === selectedSystemId.value);
    if (!stillExists) {
      selectedSystemId.value = systems.value[0].id;
    } else {
      await loadMembersForSystem(selectedSystemId.value);
    }
  } catch (error) {
    if (isSystemAppAuthError(error)) {
      ElMessage.warning('登录已失效，请重新登录');
      await authStore.resetStore();
      return;
    }
    ElMessage.error(extractSystemAppErrorMessage(error));
  } finally {
    listLoading.value = false;
  }
}

watch(selectedSystemId, (systemId) => {
  loadMembersForSystem(systemId).catch(() => undefined);
});

onMounted(async () => {
  await loadSystems();
});
</script>

<template>
  <div class="org-page">
    <aside class="org-sidebar system-manage-sidebar" :style="{ width: `${sidebarWidth}px` }">
      <div class="org-sidebar-header">
        <h3 class="org-sidebar-title">系统配置</h3>
        <div class="org-sidebar-actions">
          <div class="org-sidebar-search" :class="{ 'is-active': menuSearchActive }">
            <ElInput
              v-show="menuSearchActive"
              ref="menuSearchInputRef"
              v-model="menuSearchKeyword"
              clearable
              class="org-sidebar-search__input"
              placeholder="搜索系统"
              @blur="handleMenuSearchBlur"
            />
            <ElButton
              v-show="!menuSearchActive"
              class="org-sidebar-search__trigger org-sidebar-action-btn"
              text
              :icon="Search"
              aria-label="搜索系统"
              @mouseenter="openMenuSearch"
              @click="openMenuSearch"
            />
          </div>
          <ElDropdown trigger="click" @command="handleMenuMore">
            <ElButton
              class="org-sidebar-action-btn"
              text
              :icon="MoreFilled"
              aria-label="更多操作"
            />
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem command="expand">展开全部</ElDropdownItem>
                <ElDropdownItem command="collapse">收起全部</ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
        </div>
      </div>

      <div v-loading="listLoading" class="org-tree-wrap system-manage-menu">
        <section v-for="group in menuGroups" :key="group.key" class="system-manage-menu__group">
          <button
            type="button"
            class="system-manage-menu__group-title"
            @click="toggleGroup(group.key)"
          >
            <ElIcon
              class="system-manage-menu__group-arrow"
              :class="{ 'is-expanded': expandedGroups[group.key] }"
            >
              <ArrowDown />
            </ElIcon>
            <span>{{ group.title }}</span>
          </button>

          <ul v-show="expandedGroups[group.key]" class="system-manage-menu__list">
            <li
              v-for="item in group.items"
              :key="item.id"
              class="system-manage-menu__item"
              :class="{ 'is-active': selectedSystemId === item.id }"
              @click="selectSystem(item)"
            >
              {{ item.name }}
            </li>
            <li v-if="!group.items.length" class="system-manage-menu__empty">暂无系统</li>
          </ul>
        </section>
      </div>
    </aside>

    <div
      class="org-sidebar-resizer"
      :class="{ 'is-resizing': isResizing }"
      @mousedown="handleResizeStart"
    >
      <SvgIcon local-icon="sidebar-resize-grip" class="org-sidebar-resizer__grip" />
    </div>

    <section class="org-main internal-org-main system-manage-main">
      <template v-if="selectedSystem">
        <h2 class="internal-org-main__title">
          <span class="internal-org-main__title-text">{{ memberPageTitle }}</span>
        </h2>

        <section class="internal-org-region system-manage-intro">
          <p class="system-manage-intro__desc">
            为系统菜单分配可访问人员，未授权的人员将无法查看该菜单及其功能。
          </p>
          <div class="internal-org-toolbar__actions">
            <ElButton type="primary" :icon="Plus" @click="handleAddMembers">添加权限成员</ElButton>
          </div>
        </section>

        <section
          v-loading="membersLoading"
          class="internal-org-region internal-org-region--table system-manage-panel"
        >
          <h4 class="system-manage-panel__title">已授权人员（{{ memberCount }}）</h4>

          <div v-if="draftMembers.length" class="system-manage-member-grid">
            <article
              v-for="member in draftMembers"
              :key="member.id"
              class="system-manage-member-card"
            >
              <button
                type="button"
                class="system-manage-member-card__remove"
                aria-label="移除成员"
                @click="removeMember(member.id)"
              >
                <ElIcon><Close /></ElIcon>
              </button>

              <div class="system-manage-member-card__avatar-wrap">
                <div class="system-manage-member-card__avatar">
                  {{ memberInitial(member.name) }}
                </div>
                <span v-if="isManagerRole(member)" class="system-manage-member-card__badge">
                  管
                </span>
              </div>

              <div class="system-manage-member-card__name">{{ member.name }}</div>
              <div class="system-manage-member-card__meta">{{ memberMeta(member) }}</div>
            </article>
          </div>

          <ElEmpty v-else description="暂未配置权限成员" />
        </section>

        <section class="internal-org-region internal-org-region--footer">
          <div class="list-pager system-manage-footer">
            <span />
            <ElButton type="primary" :loading="saving" @click="handleSave">保存</ElButton>
          </div>
        </section>
      </template>

      <div v-else class="system-manage-placeholder">
        <ElEmpty description="请从左侧选择系统" />
      </div>
    </section>
  </div>
</template>

<style scoped lang="scss">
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

.org-sidebar-header {
  display: flex;
  height: 48px;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 0 14px 0 16px;
  border-bottom: 1px solid #f0f2f5;
}

.org-sidebar-title {
  margin: 0;
  flex-shrink: 0;
  font-size: 15px;
  font-weight: 600;
  color: #1f2937;
}

.org-sidebar-actions {
  display: flex;
  min-width: 0;
  flex: 1;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
}

.org-sidebar-search {
  position: relative;
  width: 24px;
  height: 28px;
  flex-shrink: 0;
  transition: width 0.25s cubic-bezier(0.4, 0, 0.2, 1);

  &.is-active {
    width: 132px;
  }

  &__trigger {
    position: absolute;
    top: 50%;
    right: 0;
    transform: translateY(-50%);
  }

  &__input {
    position: absolute;
    top: 0;
    right: 0;
    width: 132px;

    :deep(.el-input__wrapper) {
      height: 28px;
      min-height: 28px;
      padding-top: 0;
      padding-bottom: 0;
      box-shadow: 0 0 0 1px var(--el-border-color) inset;
    }

    :deep(.el-input__inner) {
      height: 26px;
      line-height: 26px;
      font-size: 12px;
    }
  }
}

.org-sidebar-action-btn {
  width: 24px;
  height: 24px;
  padding: 0;
  border-radius: 6px;
  color: #64748b;

  &:hover {
    background: #f5f7fb;
    color: #1677ff;
  }
}

.org-tree-wrap {
  height: calc(100% - 48px);
  padding: 12px 10px;
  overflow: auto;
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
    shape-rendering: geometricPrecision;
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
  padding: 20px;
  overflow-y: auto;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: #fff;
}

.internal-org-region {
  min-width: 0;
}

.internal-org-main__title {
  margin: 0 0 16px;
  min-width: 0;
  font-size: 18px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.internal-org-main__title-text {
  display: inline-block;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  vertical-align: bottom;
}

.internal-org-toolbar__actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

.internal-org-region--table {
  flex: 1;
  min-height: 0;
  overflow: auto;
}

.internal-org-region--footer {
  flex-shrink: 0;
}

.list-pager.system-manage-footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-top: 16px;
}

.system-manage-menu {
  height: calc(100% - 48px);
}

.system-manage-menu__group + .system-manage-menu__group {
  margin-top: 4px;
}

.system-manage-menu__group-title {
  display: flex;
  width: 100%;
  align-items: center;
  gap: 6px;
  padding: 8px 6px;
  border: none;
  border-radius: 6px;
  background: transparent;
  color: #334155;
  font-size: 13px;
  font-weight: 600;
  text-align: left;
  cursor: pointer;

  &:hover {
    background: #f5f7fb;
  }
}

.system-manage-menu__group-arrow {
  font-size: 12px;
  color: #64748b;
  transition: transform 0.2s;

  &.is-expanded {
    transform: rotate(0deg);
  }

  &:not(.is-expanded) {
    transform: rotate(-90deg);
  }
}

.system-manage-menu__list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.system-manage-menu__item {
  height: 34px;
  padding: 0 10px 0 28px;
  overflow: hidden;
  border-radius: 6px;
  color: #334155;
  font-size: 13px;
  line-height: 34px;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
  transition:
    background 0.15s,
    color 0.15s;

  &:hover {
    background: #f5f7fb;
  }

  &.is-active {
    background: #edf4ff;
    color: #1677ff;
    font-weight: 600;
  }
}

.system-manage-menu__empty {
  padding: 8px 10px 8px 28px;
  color: #94a3b8;
  font-size: 12px;
}

.system-manage-main {
  display: flex;
  min-height: 0;
  flex-direction: column;
}

.system-manage-intro {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 16px;
}

.system-manage-intro__desc {
  max-width: 720px;
  margin: 0;
  font-size: 13px;
  line-height: 1.6;
  color: #8c8c8c;
}

.system-manage-panel {
  display: flex;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  padding: 20px 24px;
  border: 1px solid #f0f0f0;
  border-radius: 8px;
  background: #fff;
}

.system-manage-panel__title {
  margin: 0 0 16px;
  font-size: 14px;
  font-weight: 600;
  color: #1f2937;
}

.system-manage-member-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: 16px;
}

.system-manage-member-card {
  position: relative;
  display: flex;
  min-height: 148px;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 20px 16px 16px;
  border: 1px solid #f0f0f0;
  border-radius: 8px;
  background: #fff;
}

.system-manage-member-card__remove {
  position: absolute;
  top: 8px;
  right: 8px;
  display: inline-flex;
  width: 22px;
  height: 22px;
  align-items: center;
  justify-content: center;
  padding: 0;
  border: none;
  border-radius: 4px;
  background: transparent;
  color: #64748b;
  cursor: pointer;
  transition: all 0.2s;

  &:hover {
    color: #f56c6c;
    background: #fef0f0;
  }
}

.system-manage-member-card__avatar-wrap {
  position: relative;
  margin-bottom: 12px;
}

.system-manage-member-card__avatar {
  display: flex;
  width: 48px;
  height: 48px;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: #e6f4ff;
  color: #1677ff;
  font-size: 20px;
  font-weight: 600;
}

.system-manage-member-card__badge {
  position: absolute;
  right: -4px;
  bottom: -2px;
  display: inline-flex;
  min-width: 18px;
  height: 18px;
  align-items: center;
  justify-content: center;
  padding: 0 4px;
  border: 2px solid #fff;
  border-radius: 999px;
  background: #1677ff;
  color: #fff;
  font-size: 10px;
  line-height: 1;
}

.system-manage-member-card__name {
  margin-bottom: 8px;
  color: #262626;
  font-size: 14px;
  font-weight: 600;
}

.system-manage-member-card__meta {
  max-width: 100%;
  color: #8c8c8c;
  font-size: 12px;
  line-height: 1.5;
  text-align: center;
  word-break: break-all;
}

.system-manage-footer {
  margin-top: 0;
  padding: 12px 16px 8px 0;
}

.system-manage-placeholder {
  display: flex;
  min-height: 0;
  flex: 1;
  align-items: center;
  justify-content: center;
}

@media (max-width: 768px) {
  .system-manage-sidebar {
    width: 100% !important;
    max-height: 320px;
  }

  .system-manage-menu {
    height: calc(320px - 48px);
  }

  .system-manage-intro {
    flex-direction: column;
    gap: 12px;
  }

  .system-manage-intro .internal-org-toolbar__actions {
    width: 100%;
    justify-content: flex-end;
  }
}
</style>
