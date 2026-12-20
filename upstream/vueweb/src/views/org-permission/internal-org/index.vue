<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { bindWechatByOAuthCode } from '@/service/api/auth';
import {
  type OrgDeptNodeDto,
  type OrgMemberDto,
  createOrgDept,
  createOrgMember,
  deleteOrgDept,
  deleteOrgMember,
  exportOrgMembers,
  extractOrgErrorMessage,
  fetchOrgDeptTree,
  fetchOrgMemberStats,
  fetchOrgMembers,
  fromApiPermissionLevel,
  toApiPermissionLevel,
  updateOrgDept,
  updateOrgMember,
} from '@/service/api/org';
import { useAuthStore } from '@/store/modules/auth';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import WechatBindDialog from '@/views/user-center/personal-center/components/profile/WechatBindDialog.vue';
import Dialog from './dialog.vue';
import MemberContent from './memberContent.vue';
import MemberWechatBindDialog from './components/MemberWechatBindDialog.vue';
import Jdy2ResetPasswordDialog from './components/jdy2-reset-password-dialog.vue'; // jdy2-f2: reset password import
import { jdy2MemberGuard } from './jdy2-member-guard'; // jdy2-audit: R3-09 import
import OrgTree from './orgTree.vue';

defineOptions({ name: 'OrgPermissionInternalOrg' });

type MemberStatus = 'normal' | 'frozen';
type PermissionRole = 'superAdmin' | 'admin' | 'employee';

interface OrgTreeNode {
  id: string;
  parentId?: string;
  name: string;
  count?: number;
  sortOrder?: number;
  children?: OrgTreeNode[];
}

interface OrgFormModel {
  id?: string;
  name: string;
}

interface MemberFormModel {
  id?: string;
  name: string;
  jobNo: string;
  phone: string;
  email: string;
  departmentId: string;
  transferDepartmentId: string;
  isDepartmentHead: boolean;
  permissionRole: PermissionRole;
  status: MemberStatus;
}

interface MemberItem {
  id: string;
  userId: number;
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

function mapDeptNode(dto: OrgDeptNodeDto): OrgTreeNode {
  return {
    id: String(dto.id),
    parentId: dto.parent_id !== null ? String(dto.parent_id) : undefined,
    name: dto.name,
    count: dto.member_count,
    sortOrder: dto.sort_order,
    children: dto.children?.map(mapDeptNode),
  };
}

function mapMemberDto(dto: OrgMemberDto, viewDeptId?: number): MemberItem {
  const primary =
    dto.departments.find((item) => item.is_primary) ||
    dto.departments[0] ||
    (dto.primary_dept_id
      ? {
          dept_id: dto.primary_dept_id,
          dept_name: dto.primary_department_name || '',
          is_primary: true,
          is_dept_head: false,
        }
      : undefined);

  const viewDept =
    viewDeptId !== undefined
      ? dto.departments.find((item) => item.dept_id === viewDeptId) || primary
      : primary;

  let orgId = '';
  if (viewDept) {
    orgId = String(viewDept.dept_id);
  } else if (primary) {
    orgId = String(primary.dept_id);
  }

  return {
    id: String(dto.id),
    userId: dto.user_id,
    name: dto.display_name,
    jobNo: dto.employee_no || '',
    phone: dto.mobile || '',
    email: dto.email || '',
    department: viewDept?.dept_name || dto.primary_department_name || '',
    departmentId: primary ? String(primary.dept_id) : '',
    orgId,
    isDepartmentHead: viewDept?.is_dept_head ?? false,
    permissionRole: fromApiPermissionLevel(dto.permission_level),
    status: dto.member_status === 'frozen' ? 'frozen' : 'normal',
    wechatBound: Boolean(dto.wechat_bound),
    hasTransferHistory: Boolean(dto.has_transfer_history),
    isCreator: Boolean(dto.is_creator),
    // jdy2-audit: R3-09 flags —— 后端可选返回的两个标记（没返回时为 undefined，规则见 jdy2-member-guard.ts）
    jdy2MobileEditable: (dto as { mobile_editable?: boolean }).mobile_editable,
    jdy2CanDelegateBind: (dto as { can_delegate_bind?: boolean }).can_delegate_bind,
  };
}

const orgTreeData = ref<OrgTreeNode[]>([]);
const memberList = ref<MemberItem[]>([]);
const memberStats = ref<MemberOverviewStats>({
  total: 0,
  activeCount: 0,
  frozenCount: 0,
  wechatBoundCount: 0,
  roleCounts: { superAdmin: 0, admin: 0, employee: 0 },
});
const selectedOrgId = ref('');
const searchKeyword = ref('');
const currentPage = ref(1);
const pageSize = ref(10);
const totalCount = ref(0);
const treeLoading = ref(false);
const membersLoading = ref(false);
const treeRef = ref();
const expandedKeys = ref<string[]>([]);
const orgTreeSearchKeyword = ref('');
const orgTreeSearchActive = ref(false);
const orgTreeSearchInputRef = ref<InstanceType<(typeof import('element-plus'))['ElInput']>>();

const sidebarWidth = ref(300);
const minSidebarWidth = 280;
const maxSidebarWidth = 460;
const isResizing = ref(false);

const memberDialogVisible = ref(false);
const memberImportDialogVisible = ref(false);
const memberTransferDialogVisible = ref(false);
const memberWechatBindDialogVisible = ref(false);
const selfWechatBindDialogVisible = ref(false);
const bindingWechatSelf = ref(false);
const wechatBindTarget = ref<MemberItem | null>(null);
const transferMember = ref<MemberItem | null>(null);
const memberDialogMode = ref<'create' | 'edit'>('create');
const editingMember = ref<MemberFormModel | null>(null);

const orgDialogVisible = ref(false);
const orgDialogMode = ref<'create' | 'edit'>('create');
const orgDialogParentId = ref('');
const orgDialogParentName = ref('');
const orgEditRecord = ref<OrgTreeNode | null>(null);

const authStore = useAuthStore();
const operatorPermissionRole = ref<PermissionRole>('employee');

const rootOrgId = computed(() => orgTreeData.value[0]?.id || '');

function getExpandableNodeIds(nodes: OrgTreeNode[] = orgTreeData.value): string[] {
  const ids: string[] = [];
  function walk(list: OrgTreeNode[]) {
    list.forEach((node) => {
      if (node.children?.length) {
        ids.push(node.id);
        walk(node.children);
      }
    });
  }
  walk(nodes);
  return ids;
}

function syncTreeExpanded() {
  nextTick(() => {
    const nodes = treeRef.value?.store?.nodesMap;
    if (!nodes) return;
    Object.values(nodes).forEach((node: any) => {
      node.expanded = expandedKeys.value.includes(node.data.id);
    });
  });
}

function findOrgNode(nodeId: string, nodes: OrgTreeNode[]): OrgTreeNode | null {
  for (const node of nodes) {
    if (node.id === nodeId) return node;
    if (node.children?.length) {
      const found = findOrgNode(nodeId, node.children);
      if (found) return found;
    }
  }
  return null;
}

function isRootOrgNode(node: OrgTreeNode) {
  return node.id === rootOrgId.value;
}

function getOrgMemberCount(nodeId: string) {
  return findOrgNode(nodeId, orgTreeData.value)?.count ?? 0;
}

function selectedDeptIdForApi(): number | undefined {
  if (!selectedOrgId.value || selectedOrgId.value === rootOrgId.value) {
    return undefined;
  }
  const parsed = Number(selectedOrgId.value);
  return Number.isFinite(parsed) && parsed > 0 ? parsed : undefined;
}

async function loadOrgTree() {
  treeLoading.value = true;
  try {
    const items = await fetchOrgDeptTree(true);
    orgTreeData.value = items.map(mapDeptNode);
    if (!selectedOrgId.value && rootOrgId.value) {
      selectedOrgId.value = rootOrgId.value;
    }
    expandedKeys.value = getExpandableNodeIds();
    syncTreeExpanded();
  } catch (error) {
    ElMessage.error(extractOrgErrorMessage(error));
  } finally {
    treeLoading.value = false;
  }
}

async function loadMembers() {
  membersLoading.value = true;
  try {
    const keyword = searchKeyword.value.trim();
    const result = await fetchOrgMembers({
      dept_id: selectedDeptIdForApi(),
      keyword: keyword || undefined,
      page: currentPage.value,
      page_size: pageSize.value,
    });
    const viewDeptId = selectedDeptIdForApi();
    memberList.value = result.items.map((item) => mapMemberDto(item, viewDeptId));
    totalCount.value = result.total;
    applyOperatorPermissionFromMemberList();
  } catch (error) {
    ElMessage.error(extractOrgErrorMessage(error));
  } finally {
    membersLoading.value = false;
  }
}

function applyOperatorPermissionFromMemberList() {
  const userId = Number(authStore.userInfo.userId);
  if (!userId) return;
  const self = memberList.value.find((row) => row.userId === userId);
  if (self?.permissionRole) {
    operatorPermissionRole.value = self.permissionRole;
  }
}

async function loadOperatorPermission() {
  const userId = Number(authStore.userInfo.userId);
  const mobile = authStore.userInfo.mobile?.trim();
  if (!userId || !mobile) {
    operatorPermissionRole.value = 'employee';
    return;
  }

  try {
    const result = await fetchOrgMembers({ keyword: mobile, page_size: 50 });
    const self = result.items.find((item) => item.user_id === userId);
    operatorPermissionRole.value = self
      ? fromApiPermissionLevel(self.permission_level)
      : 'employee';
  } catch {
    operatorPermissionRole.value = 'employee';
  }
}

function isOrgManagerRole(role: PermissionRole) {
  return role === 'superAdmin' || role === 'admin';
}

const isOrgManager = computed(() => isOrgManagerRole(operatorPermissionRole.value));
// jdy2-audit: R3-09 operator —— 把当前操作人的角色同步给成员弹窗（它据此决定角色下拉能不能动）
watch(
  operatorPermissionRole,
  (role) => {
    jdy2MemberGuard.operatorRole = role;
    jdy2MemberGuard.operatorUserId = Number(authStore.userInfo.userId) || 0;
  },
  { immediate: true },
);

function canShowBindWechat(row: MemberItem) {
  // jdy2-audit: R3-09 bind —— 后端明确说这个成员不能代绑时，不给别人显示「绑定微信」（本人给自己绑不受影响）
  if (
    (row as { jdy2CanDelegateBind?: boolean }).jdy2CanDelegateBind === false &&
    row.userId !== Number(authStore.userInfo.userId)
  ) {
    return false;
  }
  if (isOrgManager.value) {
    return true;
  }
  return row.userId === Number(authStore.userInfo.userId);
}

function extractWechatBindError(error: unknown, fallback: string): string {
  const err = error as {
    response?: { data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return err?.message || fallback;
}

async function loadMemberStats() {
  try {
    const keyword = searchKeyword.value.trim();
    const result = await fetchOrgMemberStats({
      dept_id: selectedDeptIdForApi(),
      keyword: keyword || undefined,
    });
    memberStats.value = {
      total: result.total,
      activeCount: result.active_count,
      frozenCount: result.frozen_count,
      wechatBoundCount: result.wechat_bound_count,
      roleCounts: {
        superAdmin: result.role_counts.super_admin,
        admin: result.role_counts.admin,
        employee: result.role_counts.employee,
      },
    };
  } catch {
    memberStats.value = {
      total: 0,
      activeCount: 0,
      frozenCount: 0,
      wechatBoundCount: 0,
      roleCounts: { superAdmin: 0, admin: 0, employee: 0 },
    };
  }
}

async function refreshPageData() {
  await Promise.all([loadOrgTree(), loadMembers(), loadMemberStats(), loadOperatorPermission()]);
}

const memberOverviewStats = computed(() => memberStats.value);

const memberPageTitle = computed(() => {
  const suffix = '成员管理';
  const currentNode = findOrgNode(selectedOrgId.value, orgTreeData.value);
  if (!currentNode || currentNode.id === rootOrgId.value) {
    return suffix;
  }
  return `${currentNode.name}-${suffix}`;
});

const memberDefaultDepartmentId = computed(() => {
  if (selectedOrgId.value === rootOrgId.value) return '';
  return selectedOrgId.value;
});

watch([selectedOrgId, searchKeyword], () => {
  currentPage.value = 1;
});

watch([selectedOrgId, searchKeyword, currentPage, pageSize], () => {
  loadMembers();
});

watch([selectedOrgId, searchKeyword], () => {
  loadMemberStats();
});

function onTreeNodeClick(data: OrgTreeNode) {
  selectedOrgId.value = data.id;
}

function handleNodeExpand(data: OrgTreeNode) {
  if (!expandedKeys.value.includes(data.id)) {
    expandedKeys.value.push(data.id);
  }
}

function handleNodeCollapse(data: OrgTreeNode) {
  expandedKeys.value = expandedKeys.value.filter((id) => id !== data.id);
}

function filterOrgTreeNode(value: string, data: Record<string, unknown>, node: any) {
  if (!value) return true;
  const keyword = value.toLowerCase();
  const nodeName = String(data?.name || '');
  if (nodeName.toLowerCase().includes(keyword)) return true;
  const matchNode = (current: any): boolean => {
    if (
      String(current.data?.name || '')
        .toLowerCase()
        .includes(keyword)
    )
      return true;
    return current.childNodes?.some((child: any) => matchNode(child)) ?? false;
  };
  return matchNode(node);
}

function handleOrgTreeSearch() {
  treeRef.value?.filter(orgTreeSearchKeyword.value.trim());
}

function openOrgTreeSearch() {
  orgTreeSearchActive.value = true;
  nextTick(() => {
    orgTreeSearchInputRef.value?.focus();
  });
}

function closeOrgTreeSearchIfIdle() {
  if (!orgTreeSearchKeyword.value.trim()) {
    orgTreeSearchActive.value = false;
  }
}

function handleOrgSearchBlur() {
  window.setTimeout(() => {
    closeOrgTreeSearchIfIdle();
  }, 150);
}

watch(orgTreeSearchKeyword, () => {
  handleOrgTreeSearch();
});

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

function getOrgNodeName(nodeId: string) {
  return findOrgNode(nodeId, orgTreeData.value)?.name || '';
}

function openOrgCreateDialog(parentId: string) {
  orgDialogMode.value = 'create';
  orgDialogParentId.value = parentId;
  orgDialogParentName.value = getOrgNodeName(parentId);
  orgEditRecord.value = null;
  orgDialogVisible.value = true;
}

function openOrgEditDialog(node: OrgTreeNode) {
  orgDialogMode.value = 'edit';
  orgDialogParentId.value = node.parentId || '';
  orgDialogParentName.value = node.parentId ? getOrgNodeName(node.parentId) : '';
  orgEditRecord.value = node;
  orgDialogVisible.value = true;
}

async function handleSaveOrg(payload: OrgFormModel) {
  try {
    if (orgDialogMode.value === 'create') {
      const parentId = Number(orgDialogParentId.value);
      await createOrgDept({
        parent_id: Number.isFinite(parentId) && parentId > 0 ? parentId : null,
        name: payload.name.trim(),
      });
      ElMessage.success('新增组织成功');
    } else if (payload.id) {
      await updateOrgDept(Number(payload.id), { name: payload.name.trim() });
      ElMessage.success('编辑组织成功');
    }
    orgDialogVisible.value = false;
    await refreshPageData();
  } catch (error) {
    ElMessage.error(extractOrgErrorMessage(error));
  }
}

async function handleDeleteOrg(node: OrgTreeNode) {
  if (isRootOrgNode(node)) return;
  if (node.children?.length) {
    const childNames = node.children.map((item) => item.name);
    ElMessage.warning(`该组织下存在下级组织，无法删除：${childNames.join('、')}`);
    return;
  }
  const accepted = await confirmDelete({
    title: '删除组织',
    message: `确认删除组织【${node.name}】？`,
  });
  if (!accepted) return;
  try {
    await deleteOrgDept(Number(node.id));
    if (selectedOrgId.value === node.id) {
      selectedOrgId.value = node.parentId || rootOrgId.value;
    }
    ElMessage.success('删除成功');
    await refreshPageData();
  } catch (error) {
    ElMessage.error(extractOrgErrorMessage(error));
  }
}

function handleOrgMore(command: string) {
  if (command === 'expand') {
    expandedKeys.value = getExpandableNodeIds();
    syncTreeExpanded();
    return;
  }
  if (command === 'collapse') {
    expandedKeys.value = [];
    syncTreeExpanded();
    return;
  }
  if (command === 'refresh') {
    refreshPageData().catch((error) => {
      ElMessage.error(extractOrgErrorMessage(error));
    });
  }
}

function normalizeDeptId(value?: string | number | null): number | null {
  if (value === undefined || value === null || value === '') return null;
  const text = String(value).trim();
  if (!text) return null;
  const parsed = Number(text);
  return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
}

function resolveTargetDeptId(
  departmentId: string,
  transferDepartmentId?: string | number | null,
): number | null {
  return normalizeDeptId(transferDepartmentId) ?? normalizeDeptId(departmentId);
}

function buildDepartmentsPayload(
  departmentId: string,
  isDepartmentHead: boolean,
  transferDepartmentId?: string | number | null,
) {
  const targetDeptId = resolveTargetDeptId(departmentId, transferDepartmentId);
  if (targetDeptId === null) {
    throw new Error('请选择部门');
  }
  return {
    departments: [{ dept_id: targetDeptId, is_dept_head: isDepartmentHead }],
    primary_dept_id: targetDeptId,
  };
}

function isMemberDeptChanged(payload: MemberFormModel, previousDeptId?: string) {
  const targetDeptId = resolveTargetDeptId(payload.departmentId, payload.transferDepartmentId);
  const prevDeptId = normalizeDeptId(previousDeptId);
  return targetDeptId !== null && targetDeptId !== prevDeptId;
}

async function handleSaveMember(payload: MemberFormModel) {
  try {
    if (memberDialogMode.value === 'create') {
      await createOrgMember({
        mobile: payload.phone.trim(),
        display_name: payload.name.trim(),
        employee_no: payload.jobNo.trim() || undefined,
        email: payload.email.trim() || undefined,
        permission_level: toApiPermissionLevel(payload.permissionRole),
        ...buildDepartmentsPayload(
          payload.departmentId,
          payload.isDepartmentHead,
          payload.transferDepartmentId,
        ),
      });
      ElMessage.success({ message: '新增成员成功。新开的账号用手机号和初始密码 123456 登录，首次登录须改密', duration: 6000 }); // jdy2-f2: created hint
    } else if (payload.id) {
      const deptChanged = isMemberDeptChanged(payload, editingMember.value?.departmentId);
      // 只改「部门负责人」不转岗时同样要提交部门信息，否则该改动会被丢弃
      const headChanged =
        payload.isDepartmentHead !== (editingMember.value?.isDepartmentHead ?? false);
      const targetDeptId = resolveTargetDeptId(payload.departmentId, payload.transferDepartmentId);
      const updatePayload: Parameters<typeof updateOrgMember>[1] = {
        mobile: payload.phone.trim(),
        display_name: payload.name.trim(),
        employee_no: payload.jobNo.trim() || null,
        email: payload.email.trim() || null,
        permission_level: toApiPermissionLevel(payload.permissionRole),
        member_status: payload.status === 'frozen' ? 'frozen' : 'active',
      };

      if (deptChanged || headChanged) {
        Object.assign(
          updatePayload,
          buildDepartmentsPayload(
            payload.departmentId,
            payload.isDepartmentHead,
            payload.transferDepartmentId,
          ),
        );
        if (deptChanged) updatePayload.transfer_reason = '部门调整';
      }

      const updated = await updateOrgMember(Number(payload.id), updatePayload);

      if (
        deptChanged &&
        targetDeptId !== null &&
        selectedDeptIdForApi() !== undefined &&
        selectedDeptIdForApi() !== targetDeptId
      ) {
        selectedOrgId.value = rootOrgId.value;
      }

      memberDialogVisible.value = false;
      await refreshPageData();

      if (deptChanged) {
        memberList.value = memberList.value.map((row) =>
          row.id === payload.id
            ? {
                ...row,
                hasTransferHistory: Boolean(updated.has_transfer_history ?? true),
              }
            : row,
        );
      }

      ElMessage.success('编辑成员成功');
      return;
    }
    memberDialogVisible.value = false;
    await refreshPageData();
  } catch (error) {
    ElMessage.error(extractOrgErrorMessage(error));
  }
}

async function handleDeleteMember(row: MemberItem) {
  const accepted = await confirmDelete({
    title: '删除',
    message: `确定删除成员「${row.name}（工号：${row.jobNo}）」吗？`,
  });
  if (!accepted) return;
  try {
    await deleteOrgMember(Number(row.id));
    ElMessage.success('删除成功');
    await refreshPageData();
  } catch (error) {
    ElMessage.error(extractOrgErrorMessage(error));
  }
}

function toMemberFormModel(row: MemberItem): MemberFormModel {
  return {
    id: row.id,
    name: row.name,
    phone: row.phone,
    jobNo: row.jobNo,
    email: row.email || '',
    departmentId: row.departmentId,
    transferDepartmentId: row.transferDepartmentId || '',
    isDepartmentHead: row.isDepartmentHead ?? false,
    permissionRole: row.permissionRole || 'employee',
    status: row.status,
  };
}

// jdy2-f2: reset password ref
const jdy2ResetDialog = ref<InstanceType<typeof Jdy2ResetPasswordDialog> | null>(null);
function jdy2OpenResetPassword(row: { id: string; name: string }) {
  jdy2ResetDialog.value?.open({ id: row.id, name: row.name });
}

function openCreateMemberDialog() {
  memberDialogMode.value = 'create';
  editingMember.value = null;
  memberDialogVisible.value = true;
}

function openEditMemberDialog(row: MemberItem) {
  // jdy2-audit: R3-05 target —— 告诉成员弹窗这次编辑的是谁（手机号 / 角色能不能改取决于它）
  jdy2MemberGuard.target = {
    userId: Number(row.userId) || 0,
    isCreator: Boolean((row as { isCreator?: boolean }).isCreator),
    mobileEditable: (row as { jdy2MobileEditable?: boolean }).jdy2MobileEditable === true,
  };
  memberDialogMode.value = 'edit';
  editingMember.value = toMemberFormModel(row);
  memberDialogVisible.value = true;
}

function openTransferRecordDialog(row: MemberItem) {
  transferMember.value = row;
  memberTransferDialogVisible.value = true;
}

async function handleBindWechat(row: MemberItem) {
  if (row.wechatBound) {
    ElMessage.info('该成员已绑定微信');
    return;
  }

  if (row.status === 'frozen') {
    ElMessage.warning('该成员已冻结，无法绑定微信');
    return;
  }

  if (!row.userId || row.userId <= 0) {
    ElMessage.error('成员平台账号无效，无法发起绑定');
    return;
  }

  if (isOrgManager.value) {
    wechatBindTarget.value = row;
    memberWechatBindDialogVisible.value = true;
    return;
  }

  if (row.userId === Number(authStore.userInfo.userId)) {
    selfWechatBindDialogVisible.value = true;
  }
}

async function completeSelfWechatBind(code: string) {
  bindingWechatSelf.value = true;
  try {
    await bindWechatByOAuthCode(code, 'open_platform');
    ElMessage.success('微信绑定成功');
    selfWechatBindDialogVisible.value = false;
    await refreshPageData();
  } catch (error) {
    ElMessage.error(extractWechatBindError(error, '微信绑定失败'));
  } finally {
    bindingWechatSelf.value = false;
  }
}

async function handleMemberWechatBindSuccess() {
  await refreshPageData();
}

function handleImport() {
  memberImportDialogVisible.value = true;
}

async function handleExport() {
  try {
    await exportOrgMembers({
      dept_id: selectedDeptIdForApi(),
      keyword: searchKeyword.value.trim() || undefined,
    });
    ElMessage.success('导出成功');
  } catch (error) {
    ElMessage.error(extractOrgErrorMessage(error));
  }
}

function formatPhone(phone: string) {
  const digits = phone.replace(/\D/g, '');
  if (digits.length === 11) {
    return `${digits.slice(0, 3)} ${digits.slice(3, 7)} ${digits.slice(7)}`;
  }
  return phone;
}

const permissionRoleLabelMap: Record<PermissionRole, string> = {
  superAdmin: '超级管理员',
  admin: '管理员',
  employee: '员工',
};

function getPermissionRoleLabel(role?: PermissionRole) {
  return role ? permissionRoleLabelMap[role] : '员工';
}

function getDepartmentHeadLabel(isDepartmentHead?: boolean) {
  return isDepartmentHead ? '是' : '否';
}

function getStatusLabel(status: MemberStatus) {
  return status === 'normal' ? '正常' : '冻结';
}

onMounted(async () => {
  await refreshPageData();
  syncTreeExpanded();
});
</script>

<template>
  <div class="org-page">
    <OrgTree
      v-model:tree-ref="treeRef"
      v-model:search-input-ref="orgTreeSearchInputRef"
      v-model:search-keyword="orgTreeSearchKeyword"
      v-model:search-active="orgTreeSearchActive"
      :org-tree-data="orgTreeData"
      :selected-org-id="selectedOrgId"
      :tree-loading="treeLoading"
      :sidebar-width="sidebarWidth"
      :is-resizing="isResizing"
      :is-root-org-node="isRootOrgNode"
      :get-org-member-count="getOrgMemberCount"
      :filter-org-tree-node="filterOrgTreeNode"
      @tree-node-click="onTreeNodeClick"
      @node-expand="handleNodeExpand"
      @node-collapse="handleNodeCollapse"
      @open-search="openOrgTreeSearch"
      @search-blur="handleOrgSearchBlur"
      @resize-start="handleResizeStart"
      @create-org="openOrgCreateDialog"
      @edit-org="openOrgEditDialog"
      @delete-org="handleDeleteOrg"
      @more="handleOrgMore"
    />

    <MemberContent
      v-model:search-keyword="searchKeyword"
      v-model:current-page="currentPage"
      v-model:page-size="pageSize"
      :member-page-title="memberPageTitle"
      :member-overview-stats="memberOverviewStats"
      :member-list="memberList"
      :members-loading="membersLoading"
      :total-count="totalCount"
      :format-phone="formatPhone"
      :get-permission-role-label="getPermissionRoleLabel"
      :get-department-head-label="getDepartmentHeadLabel"
      :get-status-label="getStatusLabel"
      :can-show-bind-wechat="canShowBindWechat"
      @import-members="handleImport"
      @export-members="handleExport"
      @create-member="openCreateMemberDialog"
      @edit-member="openEditMemberDialog"
      @delete-member="handleDeleteMember"
      @transfer-record="openTransferRecordDialog"
      @bind-wechat="handleBindWechat"
      @reset-password="jdy2OpenResetPassword" data-jdy2="jdy2-f2: reset password listener"
    />

    <Dialog
      v-model:member-visible="memberDialogVisible"
      v-model:import-visible="memberImportDialogVisible"
      v-model:transfer-visible="memberTransferDialogVisible"
      v-model:org-visible="orgDialogVisible"
      :member-mode="memberDialogMode"
      :editing-member="editingMember"
      :org-tree-data="orgTreeData"
      :member-default-department-id="memberDefaultDepartmentId"
      :transfer-member="transferMember"
      :org-mode="orgDialogMode"
      :org-parent-id="orgDialogParentId"
      :org-parent-name="orgDialogParentName"
      :root-org-id="rootOrgId"
      :org-edit-record="orgEditRecord"
      @save-member="handleSaveMember"
      @save-org="handleSaveOrg"
      @import-success="refreshPageData"
    />

    <Jdy2ResetPasswordDialog ref="jdy2ResetDialog" data-jdy2="jdy2-f2: reset password dialog" />

    <MemberWechatBindDialog
      v-if="wechatBindTarget"
      v-model:visible="memberWechatBindDialogVisible"
      :target-user-id="wechatBindTarget.userId"
      :target-name="wechatBindTarget.name"
      :target-phone="formatPhone(wechatBindTarget.phone)"
      @success="handleMemberWechatBindSuccess"
    />

    <WechatBindDialog
      v-model:visible="selfWechatBindDialogVisible"
      :loading="bindingWechatSelf"
      @success="completeSelfWechatBind"
    />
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

@media (max-width: 768px) {
  .org-page {
    flex-direction: column;
  }
}
</style>
