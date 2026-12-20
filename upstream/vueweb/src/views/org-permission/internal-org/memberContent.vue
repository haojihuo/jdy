<script setup lang="ts">
import { ref } from 'vue';
import { useResizeObserver } from '@vueuse/core';
import { Download, Plus, Search, Upload, UserFilled } from '@element-plus/icons-vue';
import { type ColumnSettingItem, useColumnSetting } from '@/hooks/common/column-setting';
import ColumnSetting from '@/components/common/column-setting.vue';

defineOptions({ name: 'InternalOrgMemberContent' });

type MemberStatus = 'normal' | 'frozen';
type PermissionRole = 'superAdmin' | 'admin' | 'employee';

type MemberColumnKey =
  | 'member'
  | 'phone'
  | 'department'
  | 'departmentHead'
  | 'permissionRole'
  | 'status';

interface MemberColumnSetting extends ColumnSettingItem {
  key: MemberColumnKey;
}

interface MemberItem {
  id: string;
  userId?: number;
  name: string;
  jobNo: string;
  phone: string;
  email?: string;
  department: string;
  departmentId: string;
  transferDepartmentId?: string;
  isDepartmentHead?: boolean;
  permissionRole?: PermissionRole;
  orgId: string;
  status: MemberStatus;
  wechatBound: boolean;
  hasTransferHistory?: boolean;
  isCreator?: boolean;
}

interface MemberOverviewStats {
  total: number;
  activeCount: number;
  frozenCount: number;
  wechatBoundCount: number;
  roleCounts: Record<PermissionRole, number>;
}

const ROLE_DISTRIBUTION_ITEMS: Array<{ key: PermissionRole; label: string; color: string }> = [
  { key: 'employee', label: '员工', color: '#52c41a' },
  { key: 'admin', label: '管理员', color: '#409eff' },
  { key: 'superAdmin', label: '超级管理员', color: '#fa8c16' },
];

const DEFAULT_COLUMN_SETTINGS: MemberColumnSetting[] = [
  { key: 'member', label: '成员', checked: true, fixed: false },
  { key: 'phone', label: '手机号', checked: true, fixed: false },
  { key: 'department', label: '部门', checked: true, fixed: false },
  { key: 'departmentHead', label: '部门负责人', checked: true, fixed: false },
  { key: 'permissionRole', label: '角色权限配置', checked: true, fixed: false },
  { key: 'status', label: '状态', checked: true, fixed: false },
];

const PERMISSION_ROLE_SORT_ORDER: Record<PermissionRole, number> = {
  superAdmin: 1,
  admin: 2,
  employee: 3,
};

const STATUS_SORT_ORDER: Record<MemberStatus, number> = {
  frozen: 1,
  normal: 2,
};

const MEMBER_PAGE_SIZES = [10, 15, 20, 50] as const;

defineProps<{
  memberPageTitle: string;
  memberOverviewStats: MemberOverviewStats;
  memberList: MemberItem[];
  membersLoading: boolean;
  totalCount: number;
  formatPhone: (phone: string) => string;
  getPermissionRoleLabel: (role: MemberItem['permissionRole']) => string;
  getDepartmentHeadLabel: (isDepartmentHead?: boolean) => string;
  getStatusLabel: (status: MemberItem['status']) => string;
  canShowBindWechat: (row: MemberItem) => boolean;
}>();

const emit = defineEmits<{
  importMembers: [];
  exportMembers: [];
  createMember: [];
  editMember: [row: MemberItem];
  deleteMember: [row: MemberItem];
  transferRecord: [row: MemberItem];
  bindWechat: [row: MemberItem];
  resetPassword: [row: MemberItem]; // jdy2-f2: reset password emit
}>();

const searchKeyword = defineModel<string>('searchKeyword', { required: true });
const currentPage = defineModel<number>('currentPage', { required: true });
const pageSize = defineModel<number>('pageSize', { required: true });

const {
  columnSettingOpen,
  draftColumnSettingItems,
  draftShowTableBorder,
  tableBorderEnabled,
  checkAllColumns,
  visibleColumnItems,
  visibleColumnOrderKey,
  resolveColumnFixed,
  onColumnSettingShow,
  onColumnSettingHide,
  onColumnCheckedChange,
  onColumnFixedChange,
  applyColumnSetting,
  cancelColumnSetting,
} = useColumnSetting(DEFAULT_COLUMN_SETTINGS);

const tableWrapRef = ref<HTMLElement | null>(null);
const tableHeight = ref(320);

useResizeObserver(tableWrapRef, (entries) => {
  const entry = entries[0];
  if (!entry) return;
  const height = Math.floor(entry.contentRect.height);
  if (height > 0) tableHeight.value = height;
});

function sortByMemberName(a: MemberItem, b: MemberItem) {
  return a.name.localeCompare(b.name, 'zh-CN');
}

function sortByPhone(a: MemberItem, b: MemberItem) {
  return a.phone.localeCompare(b.phone, 'zh-CN');
}

function sortByDepartment(a: MemberItem, b: MemberItem) {
  return a.department.localeCompare(b.department, 'zh-CN');
}

function sortByDepartmentHead(a: MemberItem, b: MemberItem) {
  return Number(Boolean(b.isDepartmentHead)) - Number(Boolean(a.isDepartmentHead));
}

function sortByPermissionRole(a: MemberItem, b: MemberItem) {
  const roleA = PERMISSION_ROLE_SORT_ORDER[a.permissionRole || 'employee'];
  const roleB = PERMISSION_ROLE_SORT_ORDER[b.permissionRole || 'employee'];
  return roleA - roleB;
}

function sortByStatus(a: MemberItem, b: MemberItem) {
  return STATUS_SORT_ORDER[a.status] - STATUS_SORT_ORDER[b.status];
}

function getRowIndex(index: number) {
  return (currentPage.value - 1) * pageSize.value + index + 1;
}
</script>

<template>
  <section class="org-main internal-org-main">
    <h2 class="internal-org-main__title">
      <span class="internal-org-main__title-text">{{ memberPageTitle }}</span>
    </h2>

    <section class="internal-org-region internal-org-region--kpi" aria-label="成员 KPI 统计">
      <div class="member-kpi-panel">
        <div class="member-kpi-panel__summary">
          <section class="member-summary">
            <div class="member-summary__icon" aria-hidden="true">
              <ElIcon :size="18"><UserFilled /></ElIcon>
            </div>
            <div class="member-summary__body">
              <p class="member-summary__label">成员总览</p>
              <p class="member-summary__value">
                {{ memberOverviewStats.total }}
                <span class="member-summary__unit">人</span>
              </p>
              <p class="member-summary__meta">
                <span class="member-summary__meta-item">
                  活跃
                  <strong class="member-summary__meta-num member-summary__meta-num--active">
                    {{ memberOverviewStats.activeCount }}
                  </strong>
                  人
                </span>
                <span class="member-summary__meta-divider" aria-hidden="true">|</span>
                <span class="member-summary__meta-item">
                  冻结
                  <strong class="member-summary__meta-num member-summary__meta-num--frozen">
                    {{ memberOverviewStats.frozenCount }}
                  </strong>
                  人
                </span>
              </p>
            </div>
          </section>
        </div>
        <div class="member-kpi-panel__role">
          <section class="role-distribution">
            <div class="role-distribution__header">
              <span class="role-distribution__icon" aria-hidden="true">
                <SvgIcon local-icon="role-distribution" class="role-distribution__header-svg" />
              </span>
              <p class="role-distribution__label">角色分布</p>
            </div>
            <div class="role-distribution__items">
              <div
                v-for="item in ROLE_DISTRIBUTION_ITEMS"
                :key="item.key"
                class="role-distribution__item"
                :style="{ '--role-color': item.color }"
              >
                <p class="role-distribution__item-name">{{ item.label }}</p>
                <p class="role-distribution__item-count">
                  {{ memberOverviewStats.roleCounts[item.key] }}
                  <span class="role-distribution__unit">人</span>
                </p>
              </div>
            </div>
          </section>
        </div>
        <div class="member-kpi-panel__link">
          <section class="account-link">
            <div class="account-link__icon" aria-hidden="true">
              <SvgIcon local-icon="wechat" class="account-link__wechat-svg" />
            </div>
            <div class="account-link__body">
              <p class="account-link__label">账号关联</p>
              <p class="account-link__value">
                {{ memberOverviewStats.wechatBoundCount }}
                <span class="account-link__unit">人</span>
              </p>
              <p class="account-link__meta">已绑定微信</p>
            </div>
          </section>
        </div>
      </div>
    </section>

    <section class="internal-org-region internal-org-region--table" aria-label="成员列表">
      <div class="internal-org-toolbar">
        <ElInput
          v-model="searchKeyword"
          clearable
          class="internal-org-toolbar__search"
          placeholder="搜索成员姓名、手机号"
        >
          <template #prefix>
            <ElIcon><Search /></ElIcon>
          </template>
        </ElInput>

        <div class="internal-org-toolbar__actions">
          <ElButton :icon="Upload" @click="emit('importMembers')">导入</ElButton>
          <ElButton :icon="Download" @click="emit('exportMembers')">导出</ElButton>
          <ElButton type="primary" :icon="Plus" @click="emit('createMember')">新增成员</ElButton>
          <ColumnSetting
            v-model:visible="columnSettingOpen"
            v-model:border="draftShowTableBorder"
            v-model:items="draftColumnSettingItems"
            v-model:check-all="checkAllColumns"
            @show="onColumnSettingShow"
            @hide="onColumnSettingHide"
            @checked-change="
              (key, checked) => onColumnCheckedChange(key as MemberColumnKey, checked)
            "
            @fixed-change="(key, fixed) => onColumnFixedChange(key as MemberColumnKey, fixed)"
            @apply="applyColumnSetting"
            @cancel="cancelColumnSetting"
          />
        </div>
      </div>

      <div ref="tableWrapRef" class="list-table-surface">
        <ElTable
          :key="visibleColumnOrderKey"
          v-loading="membersLoading"
          :data="memberList"
          row-key="id"
          :border="tableBorderEnabled"
          stripe
          fit
          :height="tableHeight"
          class="list-table"
          :class="{ 'list-table--borderless': !tableBorderEnabled }"
          header-row-class-name="list-table__header"
        >
          <ElTableColumn
            type="index"
            label="序号"
            width="58"
            align="center"
            header-align="center"
            fixed="left"
            :index="getRowIndex"
          />

          <template v-for="col in visibleColumnItems" :key="col.key">
            <ElTableColumn
              v-if="col.key === 'member'"
              label="成员"
              min-width="132"
              sortable
              :sort-method="sortByMemberName"
              :fixed="resolveColumnFixed('member')"
              class-name="internal-org-member-column"
              align="center"
              header-align="center"
            >
              <template #default="{ row }">
                <div class="internal-org-member-cell">
                  <p class="internal-org-member-cell__name">
                    <span>{{ row.name }}</span>
                    <span v-if="row.isCreator" class="internal-org-member-cell__creator">
                      （创建者）
                    </span>
                  </p>
                </div>
              </template>
            </ElTableColumn>

            <ElTableColumn
              v-else-if="col.key === 'phone'"
              label="手机号"
              width="128"
              show-overflow-tooltip
              sortable
              :sort-method="sortByPhone"
              :fixed="resolveColumnFixed('phone')"
              align="center"
              header-align="center"
            >
              <template #default="{ row }">
                {{ formatPhone(row.phone) }}
              </template>
            </ElTableColumn>

            <ElTableColumn
              v-else-if="col.key === 'department'"
              prop="department"
              label="部门"
              min-width="108"
              show-overflow-tooltip
              sortable
              :sort-method="sortByDepartment"
              :fixed="resolveColumnFixed('department')"
              align="center"
              header-align="center"
            />

            <ElTableColumn
              v-else-if="col.key === 'departmentHead'"
              label="部门负责人"
              width="104"
              sortable
              :sort-method="sortByDepartmentHead"
              :fixed="resolveColumnFixed('departmentHead')"
              align="center"
              header-align="center"
            >
              <template #default="{ row }">
                {{ getDepartmentHeadLabel(row.isDepartmentHead) }}
              </template>
            </ElTableColumn>

            <ElTableColumn
              v-else-if="col.key === 'permissionRole'"
              label="角色权限配置"
              min-width="120"
              show-overflow-tooltip
              sortable
              :sort-method="sortByPermissionRole"
              :fixed="resolveColumnFixed('permissionRole')"
              align="center"
              header-align="center"
            >
              <template #default="{ row }">
                {{ getPermissionRoleLabel(row.permissionRole) }}
              </template>
            </ElTableColumn>

            <ElTableColumn
              v-else-if="col.key === 'status'"
              label="状态"
              width="88"
              sortable
              :sort-method="sortByStatus"
              :fixed="resolveColumnFixed('status')"
              align="center"
              header-align="center"
            >
              <template #default="{ row }">
                <span class="internal-org-status">
                  <span
                    class="internal-org-status__dot"
                    :class="
                      row.status === 'normal'
                        ? 'internal-org-status__dot--normal'
                        : 'internal-org-status__dot--frozen'
                    "
                  />
                  {{ getStatusLabel(row.status) }}
                </span>
              </template>
            </ElTableColumn>
          </template>
          <ElTableColumn
            label="操作"
            min-width="360"
            width="360"
            align="center"
            header-align="center"
            fixed="right"
          >
            <template #default="{ row }">
              <div class="internal-org-table-actions">
                <ElButton
                  v-if="canShowBindWechat(row)"
                  type="success"
                  link
                  :disabled="row.wechatBound"
                  @click="emit('bindWechat', row)"
                >
                  {{ row.wechatBound ? '已绑定' : '绑定微信' }}
                </ElButton>
                <ElButton
                  v-if="row.hasTransferHistory"
                  type="primary"
                  link
                  @click="emit('transferRecord', row)"
                >
                  转岗记录
                </ElButton>
                <ElButton type="primary" link @click="emit('editMember', row)">编辑</ElButton>
                <ElButton
                  v-if="!row.isCreator"
                  type="primary"
                  link
                  data-jdy2="jdy2-f2: reset password button"
                  @click="emit('resetPassword', row)"
                >
                  重置密码
                </ElButton>
                <ElButton
                  v-if="!row.isCreator"
                  type="danger"
                  link
                  @click="emit('deleteMember', row)"
                >
                  删除
                </ElButton>
              </div>
            </template>
          </ElTableColumn>
        </ElTable>
      </div>

      <section class="list-pager">
        <span class="list-pager__total">共 {{ totalCount }} 条</span>
        <ElPagination
          v-model:current-page="currentPage"
          v-model:page-size="pageSize"
          :total="totalCount"
          :page-sizes="[...MEMBER_PAGE_SIZES]"
          layout="sizes, prev, pager, next, jumper"
          background
          class="list-pager__control"
        />
      </section>
    </section>
  </section>
</template>

<style scoped lang="scss">
.org-main {
  flex: 1;
  min-width: 0;
  min-height: 0;
}

.internal-org-main {
  display: flex;
  min-width: 0;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  padding: 16px 20px 12px;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: #fff;
}

.internal-org-region {
  min-width: 0;
}

.internal-org-main__title {
  margin: 0 0 12px;
  min-width: 0;
  flex-shrink: 0;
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

.internal-org-region--kpi {
  container-type: inline-size;
  container-name: member-kpi;
  flex-shrink: 0;
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
  scrollbar-width: thin;
  scrollbar-color: rgb(208 213 221 / 45%) transparent;

  &::-webkit-scrollbar {
    height: 6px;
  }

  &::-webkit-scrollbar-button {
    display: none;
    width: 0;
    height: 0;
  }

  &::-webkit-scrollbar-track {
    background: transparent;
  }

  &::-webkit-scrollbar-thumb {
    border-radius: 999px;
    background: rgb(208 213 221 / 45%);
  }

  &:hover {
    scrollbar-color: rgb(208 213 221 / 80%) transparent;
  }

  &:hover::-webkit-scrollbar-thumb {
    background: rgb(208 213 221 / 80%);
  }

  &::-webkit-scrollbar-thumb:hover {
    background: #98a2b3;
  }
}

.internal-org-region--table {
  display: flex;
  min-height: 0;
  flex: 1;
  flex-direction: column;
}

.member-kpi-panel {
  --kpi-side-width: 240px;
  --kpi-role-item-min-width: 96px;
  --kpi-role-min-width: calc(var(--kpi-role-item-min-width) * 3 + 24px);
  --kpi-panel-min-width: calc(var(--kpi-side-width) * 2 + var(--kpi-role-min-width) + 96px);

  display: flex;
  align-items: stretch;
  min-width: var(--kpi-panel-min-width);
  padding: 12px 20px;
  margin-bottom: 12px;
  border: 1px solid #f0f0f0;
  border-radius: 8px;
  background: #fff;
}

.member-kpi-panel__summary,
.member-kpi-panel__link {
  flex: 0 0 var(--kpi-side-width);
  width: var(--kpi-side-width);
  min-width: var(--kpi-side-width);
}

.member-kpi-panel__summary {
  padding-right: 24px;
}

.member-kpi-panel__role {
  flex: 1 1 auto;
  min-width: var(--kpi-role-min-width);
  padding: 0 24px;
  border-right: 1px solid #f0f0f0;
  border-left: 1px solid #f0f0f0;
}

.member-kpi-panel__link {
  padding-left: 24px;
}

.member-summary,
.account-link {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  text-align: left;
}

.member-summary__icon,
.account-link__icon {
  display: flex;
  width: 40px;
  height: 40px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
}

.member-summary__icon {
  color: #1677ff;
  background: #e6f4ff;
}

.account-link__icon {
  color: #52c41a;
  background: #f6ffed;
}

.member-summary__body,
.account-link__body {
  min-width: 0;
}

.member-summary__label {
  display: flex;
  align-items: center;
  gap: 4px;
  margin: 0 0 4px;
  font-size: 12px;
  line-height: 1.4;
  color: #8c8c8c;
}

.member-summary__value,
.account-link__value {
  margin: 0;
  font-size: 28px;
  font-weight: 700;
  line-height: 1;
  color: #262626;
}

.member-summary__unit,
.role-distribution__unit,
.account-link__unit {
  margin-left: 2px;
  font-size: 14px;
  font-weight: 400;
  color: #8c8c8c;
}

.member-summary__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin: 8px 0 0;
  font-size: 12px;
  line-height: 1.4;
  color: #595959;
}

.member-summary__meta-divider {
  color: #d9d9d9;
}

.member-summary__meta-num {
  margin: 0 2px;
  font-weight: 600;

  &--active {
    color: #52c41a;
  }

  &--frozen {
    color: #909399;
  }
}

.role-distribution {
  display: flex;
  height: 100%;
  min-width: var(--kpi-role-min-width);
  flex-direction: column;
}

.role-distribution__header {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 10px;
}

.role-distribution__icon {
  display: flex;
  width: 24px;
  height: 24px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: #fafafa;
}

.role-distribution__header-svg {
  font-size: 14px;
}

.role-distribution__label {
  margin: 0;
  font-size: 12px;
  line-height: 1.4;
  color: #8c8c8c;
}

.role-distribution__items {
  display: grid;
  flex: 1;
  width: 100%;
  align-items: flex-start;
  gap: 8px 16px;
  grid-template-columns: repeat(3, minmax(var(--kpi-role-item-min-width), 1fr));
}

.role-distribution__item {
  min-width: var(--kpi-role-item-min-width);
  text-align: center;
}

.role-distribution__item-name {
  margin: 0 0 6px;
  font-size: 12px;
  line-height: 1.35;
  color: #595959;
  word-break: keep-all;
  overflow-wrap: anywhere;
}

.role-distribution__item-count {
  margin: 0;
  font-size: 22px;
  font-weight: 700;
  line-height: 1;
  color: var(--role-color);
}

.account-link__wechat-svg {
  font-size: 18px;
}

.account-link__label {
  margin: 0 0 4px;
  font-size: 12px;
  line-height: 1.4;
  color: #8c8c8c;
}

.account-link__meta {
  margin: 8px 0 0;
  font-size: 12px;
  line-height: 1.4;
  color: #595959;
}

.internal-org-toolbar {
  display: flex;
  width: 100%;
  flex-shrink: 0;
  flex-wrap: nowrap;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}

.internal-org-toolbar__search {
  width: 280px;
  flex-shrink: 0;

  :deep(.el-input__wrapper) {
    height: 36px;
    min-height: 36px;
    padding-top: 0;
    padding-bottom: 0;
  }

  :deep(.el-input__inner) {
    height: 34px;
    line-height: 34px;
  }
}

.internal-org-toolbar__actions {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 12px;
}

.internal-org-member-cell {
  display: flex;
  min-width: 0;
  max-width: 100%;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  text-align: center;
}

.internal-org-member-cell__name {
  margin: 0;
  overflow: hidden;
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
  color: var(--el-text-color-primary);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.internal-org-member-cell__creator {
  margin-left: 2px;
  font-size: 12px;
  font-weight: 400;
  color: var(--el-text-color-secondary);
}

.internal-org-member-cell__job-no {
  margin: 0;
  overflow: hidden;
  font-size: 12px;
  line-height: 18px;
  color: #909399;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.list-table :deep(td.internal-org-member-column .cell) {
  align-items: center;
  white-space: normal;
}

.internal-org-status {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  white-space: nowrap;
  color: var(--el-text-color-regular);
}

.internal-org-status__dot {
  width: 6px;
  height: 6px;
  flex-shrink: 0;
  border-radius: 50%;
}

.internal-org-status__dot--normal {
  background: #52c41a;
}

.internal-org-status__dot--frozen {
  background: #909399;
}

.internal-org-table-actions {
  display: inline-flex;
  flex-wrap: nowrap;
  align-items: center;
  justify-content: center;
  gap: 2px 6px;
  white-space: nowrap;

  :deep(.el-button.is-link) {
    padding: 0 2px;
    font-size: 13px;
  }
}

@media (max-width: 768px) {
  .internal-org-region--kpi {
    overflow-x: visible;
  }

  .internal-org-toolbar {
    flex-wrap: wrap;
    gap: 12px;
  }

  .internal-org-toolbar__search {
    width: 100%;
    max-width: 320px;
  }

  .internal-org-toolbar__actions {
    width: 100%;
    justify-content: flex-end;
  }

  .member-kpi-panel {
    flex-direction: column;
    gap: 0;
    min-width: 0;
    padding: 16px 20px;
  }

  .member-kpi-panel__summary,
  .member-kpi-panel__link {
    flex: none;
    width: 100%;
    min-width: 0;
  }

  .member-kpi-panel__role {
    min-width: 0;
  }

  .role-distribution {
    min-width: 0;
  }

  .member-kpi-panel__role,
  .member-kpi-panel__link {
    padding: 20px 0 0;
    border-top: 1px solid #f0f0f0;
    border-right: none;
    border-left: none;
  }

  .role-distribution__items {
    gap: 16px;
    max-width: none;
    margin: 0;
    grid-template-columns: 1fr;
  }

  .role-distribution__item {
    min-width: 0;
  }
}

/* jdy2-audit: Z-112 kpi container query
 * 面板 min-width 888px，而断点只按视口（768）算；1280~1500 的笔记本上左侧菜单 + 组织树占掉宽度，
 * KPI 区右侧被截断、要横向滚动。外层已声明容器 member-kpi，这里按容器宽度：不够宽时换行，角色分布单独占一行。 */
@container member-kpi (max-width: 900px) {
  .member-kpi-panel {
    flex-wrap: wrap;
    min-width: 0;
    row-gap: 16px;
  }

  .member-kpi-panel__summary,
  .member-kpi-panel__link {
    flex: 1 1 200px;
    width: auto;
    min-width: 0;
  }

  .member-kpi-panel__role {
    order: 3;
    flex: 1 1 100%;
    min-width: 0;
    padding: 16px 0 0;
    border-top: 1px solid #f0f0f0;
    border-right: none;
    border-left: none;
  }

  .role-distribution {
    min-width: 0;
  }
}
</style>
