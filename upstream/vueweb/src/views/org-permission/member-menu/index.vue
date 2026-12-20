<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
// jdy2-audit: Z-110 import
import { jdy2ConfirmDiscard, useJdy2UnsavedGuard } from '@/components/jdy2-ui/use-unsaved-guard';
import type { InputInstance } from 'element-plus';
import { Search } from '@element-plus/icons-vue';
import {
  type MemberMenuCatalogItemDto,
  extractMemberMenuErrorMessage,
  fetchMemberMenuCatalog,
  fetchMemberMenuGrants,
  isMemberMenuAuthError,
  saveMemberMenuGrants,
} from '@/service/api/member-menu-grant';
import { type OrgMemberDto, extractOrgErrorMessage, fetchOrgMembers } from '@/service/api/org';
import { useAuthStore } from '@/store/modules/auth';

defineOptions({ name: 'OrgPermissionMemberMenu' });

interface EmployeeRow {
  id: number;
  name: string;
  jobNo: string;
  department: string;
}

const authStore = useAuthStore();

const sidebarWidth = ref(320);
const minSidebarWidth = 260;
const maxSidebarWidth = 460;
const isResizing = ref(false);

const memberKeyword = ref('');
const memberSearchActive = ref(false);
const memberSearchInputRef = ref<InputInstance | null>(null);

const listLoading = ref(false);
const detailLoading = ref(false);
const saving = ref(false);

const employees = ref<EmployeeRow[]>([]);
const selectedIamUserId = ref<number | null>(null);

const catalog = ref<MemberMenuCatalogItemDto[]>([]);
const checkedRouteKeys = ref<string[]>([]);

// jdy2-audit: Z-110 grants baseline
// 切换员工时 watch 会直接覆盖勾选，没点保存的修改被静默丢掉。记一份基线，切换 / 离开前比较。
const jdy2GrantsBaseline = ref<string | null>(null);
function jdy2GrantsSnapshot(): string {
  return [...checkedRouteKeys.value].sort().join(',');
}
function jdy2CaptureGrantsBaseline(): void {
  jdy2GrantsBaseline.value = jdy2GrantsSnapshot();
}
function jdy2GrantsDirty(): boolean {
  return (
    selectedIamUserId.value !== null &&
    !detailLoading.value &&
    jdy2GrantsBaseline.value !== null &&
    jdy2GrantsSnapshot() !== jdy2GrantsBaseline.value
  );
}
useJdy2UnsavedGuard(jdy2GrantsDirty, {
  message: '当前员工的菜单授权还没有保存，离开后将丢失，是否继续？',
});

const filteredEmployees = computed(() => {
  const k = memberKeyword.value.trim().toLowerCase();
  if (!k) return employees.value;
  return employees.value.filter(
    (item) =>
      item.name.toLowerCase().includes(k) ||
      item.jobNo.toLowerCase().includes(k) ||
      item.department.toLowerCase().includes(k),
  );
});

const selectedEmployee = computed(
  () => employees.value.find((item) => item.id === selectedIamUserId.value) ?? null,
);

const catalogByDomain = computed(() => {
  const groups: Array<{ key: string; title: string; items: MemberMenuCatalogItemDto[] }> = [
    { key: 'cloud', title: '平台系统', items: [] },
    { key: 'basic', title: '基础设置', items: [] },
    { key: 'other', title: '其他', items: [] },
  ];
  for (const item of catalog.value) {
    if (item.domain === 'cloud') groups[0].items.push(item);
    else if (item.domain === 'basic') groups[1].items.push(item);
    else groups[2].items.push(item);
  }
  return groups.filter((g) => g.items.length > 0);
});

function mapEmployee(m: OrgMemberDto): EmployeeRow {
  return {
    id: m.id,
    name: m.display_name || `成员${m.id}`,
    jobNo: m.employee_no || '',
    department: m.primary_department_name || '',
  };
}

function openMemberSearch() {
  memberSearchActive.value = true;
  nextTick(() => memberSearchInputRef.value?.focus());
}

function closeMemberSearchIfIdle() {
  if (!memberKeyword.value.trim()) memberSearchActive.value = false;
}

function handleMemberSearchBlur() {
  window.setTimeout(() => closeMemberSearchIfIdle(), 150);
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

function selectEmployee(row: EmployeeRow) {
  // jdy2-audit: Z-110 confirm switch employee
  if (row.id !== selectedIamUserId.value && jdy2GrantsDirty()) {
    jdy2ConfirmDiscard(true, '当前员工的菜单授权还没有保存，切换后将丢失，是否继续？').then((ok) => {
      if (ok) selectedIamUserId.value = row.id;
    });
    return;
  }
  selectedIamUserId.value = row.id;
}

function toggleRouteKey(routeKey: string, checked: boolean) {
  if (checked) {
    if (!checkedRouteKeys.value.includes(routeKey)) {
      checkedRouteKeys.value = [...checkedRouteKeys.value, routeKey];
    }
    return;
  }
  checkedRouteKeys.value = checkedRouteKeys.value.filter((key) => key !== routeKey);
}

function checkAll() {
  checkedRouteKeys.value = catalog.value.map((item) => item.route_key);
}

function uncheckAll() {
  checkedRouteKeys.value = [];
}

async function loadEmployees() {
  listLoading.value = true;
  try {
    const result = await fetchOrgMembers({
      permission_level: 'employee',
      page: 1,
      page_size: 500,
    });
    employees.value = (result.items ?? []).map(mapEmployee);
    if (!employees.value.length) {
      selectedIamUserId.value = null;
      checkedRouteKeys.value = [];
      return;
    }
    const stillExists = employees.value.some((item) => item.id === selectedIamUserId.value);
    if (!stillExists) {
      selectedIamUserId.value = employees.value[0].id;
    }
  } catch (error) {
    if (isMemberMenuAuthError(error)) {
      ElMessage.warning('登录已失效，请重新登录');
      await authStore.resetStore();
      return;
    }
    ElMessage.error(extractOrgErrorMessage(error));
  } finally {
    listLoading.value = false;
  }
}

async function loadCatalog() {
  try {
    catalog.value = await fetchMemberMenuCatalog();
  } catch (error) {
    if (isMemberMenuAuthError(error)) {
      ElMessage.warning('登录已失效，请重新登录');
      await authStore.resetStore();
      return;
    }
    ElMessage.error(extractMemberMenuErrorMessage(error));
  }
}

async function loadGrants(iamUserId: number | null) {
  if (iamUserId === null) {
    checkedRouteKeys.value = [];
    return;
  }
  detailLoading.value = true;
  try {
    const data = await fetchMemberMenuGrants(iamUserId);
    checkedRouteKeys.value = [...(data.route_keys ?? [])];
  } catch (error) {
    checkedRouteKeys.value = [];
    if (isMemberMenuAuthError(error)) {
      ElMessage.warning('登录已失效，请重新登录');
      await authStore.resetStore();
      return;
    }
    ElMessage.error(extractMemberMenuErrorMessage(error));
  } finally {
    detailLoading.value = false;
    jdy2CaptureGrantsBaseline(); // jdy2-audit: Z-110 baseline after load
  }
}

async function handleSave() {
  if (selectedIamUserId.value === null) {
    ElMessage.warning('请先选择员工');
    return;
  }
  saving.value = true;
  try {
    const data = await saveMemberMenuGrants(selectedIamUserId.value, checkedRouteKeys.value);
    checkedRouteKeys.value = [...(data.route_keys ?? [])];
    jdy2CaptureGrantsBaseline(); // jdy2-audit: Z-110 baseline after save
    ElMessage.success('保存成功');
  } catch (error) {
    if (isMemberMenuAuthError(error)) {
      ElMessage.warning('登录已失效，请重新登录');
      await authStore.resetStore();
      return;
    }
    ElMessage.error(extractMemberMenuErrorMessage(error));
  } finally {
    saving.value = false;
  }
}

watch(selectedIamUserId, (id) => {
  loadGrants(id).catch(() => undefined);
});

onMounted(async () => {
  await Promise.all([loadCatalog(), loadEmployees()]);
});
</script>

<template>
  <div class="org-page">
    <aside class="org-sidebar" :style="{ width: `${sidebarWidth}px` }">
      <div class="org-sidebar-header">
        <h3 class="org-sidebar-title">员工列表</h3>
        <div class="org-sidebar-actions">
          <div class="org-sidebar-search" :class="{ 'is-active': memberSearchActive }">
            <ElInput
              v-show="memberSearchActive"
              ref="memberSearchInputRef"
              v-model="memberKeyword"
              clearable
              placeholder="搜索姓名/工号"
              @blur="handleMemberSearchBlur"
            />
            <button
              v-show="!memberSearchActive"
              type="button"
              class="org-sidebar-icon-btn"
              aria-label="搜索"
              @click="openMemberSearch"
            >
              <ElIcon><Search /></ElIcon>
            </button>
          </div>
        </div>
      </div>

      <div v-loading="listLoading" class="org-tree-wrap">
        <button
          v-for="row in filteredEmployees"
          :key="row.id"
          type="button"
          class="employee-item"
          :class="{ 'is-active': row.id === selectedIamUserId }"
          @click="selectEmployee(row)"
        >
          <span class="employee-item__name">{{ row.name }}</span>
          <span class="employee-item__meta">
            {{ row.jobNo || '--' }}
            <template v-if="row.department">/ {{ row.department }}</template>
          </span>
        </button>
        <ElEmpty v-if="!listLoading && !filteredEmployees.length" description="暂无员工" />
      </div>
    </aside>

    <div
      class="org-sidebar-resizer"
      :class="{ 'is-resizing': isResizing }"
      @mousedown="handleResizeStart"
    >
      <SvgIcon local-icon="sidebar-resize-grip" class="org-sidebar-resizer__grip" />
    </div>

    <section class="org-main">
      <template v-if="selectedEmployee">
        <h2 class="org-main__title">{{ selectedEmployee.name }} - 菜单授权</h2>
        <p class="org-main__hint">
          勾选后该员工可在侧栏看到对应菜单（仍受企业菜单启用状态约束）。首页与 CUBE
          默认可见，无需在此授权。
        </p>

        <div v-loading="detailLoading" class="grant-panel">
          <div class="grant-panel__actions">
            <ElButton link type="primary" @click="checkAll">全选</ElButton>
            <span class="grant-panel__divider">|</span>
            <ElButton link type="primary" @click="uncheckAll">全不选</ElButton>
          </div>

          <section v-for="group in catalogByDomain" :key="group.key" class="grant-group">
            <h4 class="grant-group__title">{{ group.title }}</h4>
            <div class="grant-group__list">
              <label v-for="item in group.items" :key="item.route_key" class="grant-check">
                <ElCheckbox
                  :model-value="checkedRouteKeys.includes(item.route_key)"
                  @change="
                    (val: boolean | string | number) => toggleRouteKey(item.route_key, Boolean(val))
                  "
                >
                  {{ item.title }}
                </ElCheckbox>
              </label>
            </div>
          </section>

          <ElEmpty v-if="!catalog.length" description="暂无可授权菜单" />
        </div>

        <footer class="org-main__footer">
          <ElButton type="primary" :loading="saving" @click="handleSave">保存</ElButton>
        </footer>
      </template>

      <div v-else class="org-main__placeholder">
        <ElEmpty description="请从左侧选择员工" />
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
  display: flex;
  flex-direction: column;
  flex-shrink: 0;
  min-height: 0;
  background: var(--el-bg-color);
  border-right: 1px solid var(--el-border-color-lighter);
}

.org-sidebar-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 16px 16px 12px;
}

.org-sidebar-title {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
}

.org-sidebar-actions {
  display: flex;
  align-items: center;
}

.org-sidebar-search {
  display: flex;
  align-items: center;

  &.is-active {
    width: 160px;
  }
}

.org-sidebar-icon-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  border: none;
  border-radius: 6px;
  background: transparent;
  color: var(--el-text-color-secondary);
  cursor: pointer;

  &:hover {
    background: var(--el-fill-color-light);
    color: var(--el-color-primary);
  }
}

.org-tree-wrap {
  flex: 1;
  min-height: 0;
  overflow: auto;
  padding: 0 8px 16px;
}

.employee-item {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;
  width: 100%;
  margin-bottom: 4px;
  padding: 10px 12px;
  border: none;
  border-radius: 8px;
  background: transparent;
  text-align: left;
  cursor: pointer;

  &:hover {
    background: var(--el-fill-color-light);
  }

  &.is-active {
    background: var(--el-color-primary-light-9);
  }
}

.employee-item__name {
  font-size: 14px;
  font-weight: 500;
  color: var(--el-text-color-primary);
}

.employee-item__meta {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.org-sidebar-resizer {
  position: relative;
  flex-shrink: 0;
  width: 6px;
  cursor: col-resize;
  background: transparent;

  &.is-resizing,
  &:hover {
    background: var(--el-color-primary-light-8);
  }
}

.org-sidebar-resizer__grip {
  position: absolute;
  top: 50%;
  left: 50%;
  width: 12px;
  height: 24px;
  transform: translate(-50%, -50%);
  opacity: 0.45;
}

.org-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  padding: 20px 24px;
  overflow: auto;
}

.org-main__title {
  margin: 0 0 8px;
  font-size: 18px;
  font-weight: 600;
}

.org-main__hint {
  margin: 0 0 16px;
  font-size: 13px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.grant-panel {
  flex: 1;
  min-height: 120px;
}

.grant-panel__actions {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
}

.grant-panel__divider {
  color: var(--el-border-color);
}

.grant-group {
  margin-bottom: 20px;
}

.grant-group__title {
  margin: 0 0 10px;
  font-size: 14px;
  font-weight: 600;
}

.grant-group__list {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
  gap: 8px 16px;
}

.grant-check {
  display: flex;
  align-items: center;
}

.org-main__footer {
  display: flex;
  justify-content: flex-end;
  margin-top: 20px;
  padding-top: 16px;
  border-top: 1px solid var(--el-border-color-lighter);
}

.org-main__placeholder {
  display: flex;
  flex: 1;
  align-items: center;
  justify-content: center;
}
</style>
