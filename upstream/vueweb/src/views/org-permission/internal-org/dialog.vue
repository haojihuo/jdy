<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { useResizeObserver } from '@vueuse/core';
import { ElMessage, ElTreeSelect } from 'element-plus';
import type { FormInstance, FormRules } from 'element-plus';
import { Download, UploadFilled } from '@element-plus/icons-vue';
import * as XLSX from 'xlsx';
import { JDY2_PHONE_LOCK_HINT, jdy2PhoneLocked, jdy2RoleLockReason } from './jdy2-member-guard'; // jdy2-audit: R3-05 import
import {
  type ApiPermissionLevel,
  type OrgMemberImportResult,
  type OrgTransferLogDto,
  downloadOrgMemberImportTemplate,
  extractOrgErrorMessage,
  fetchOrgMemberTransfers,
  getApiPermissionLevelLabel,
  importOrgMembers,
} from '@/service/api/org';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'InternalOrgDialog' });

const ORG_MEMBER_IMPORT_BATCH_LIMIT = 300;
const ORG_MEMBER_IMPORT_LIMIT_MESSAGE = '单次最多导入 300 条数据，请将文件拆分后分多次导入。';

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
}

const props = withDefaults(
  defineProps<{
    memberMode: 'create' | 'edit';
    editingMember?: MemberFormModel | null;
    orgTreeData?: OrgTreeNode[];
    memberDefaultDepartmentId?: string;
    transferMember?: MemberItem | null;
    orgMode: 'create' | 'edit';
    orgParentId?: string;
    orgParentName?: string;
    rootOrgId?: string;
    orgEditRecord?: OrgTreeNode | null;
  }>(),
  {
    editingMember: null,
    orgTreeData: () => [],
    memberDefaultDepartmentId: '',
    transferMember: null,
    orgParentId: '',
    orgParentName: '',
    rootOrgId: '',
    orgEditRecord: null,
  },
);

const emit = defineEmits<{
  saveMember: [payload: MemberFormModel];
  saveOrg: [payload: OrgFormModel];
  importSuccess: [];
}>();

const memberVisible = defineModel<boolean>('memberVisible', { required: true });
const importVisible = defineModel<boolean>('importVisible', { required: true });
const transferVisible = defineModel<boolean>('transferVisible', { required: true });
const orgVisible = defineModel<boolean>('orgVisible', { required: true });

const permissionRoleOptions: { value: PermissionRole; label: string }[] = [
  { value: 'superAdmin', label: '超级管理员' },
  { value: 'admin', label: '管理员' },
  { value: 'employee', label: '员工' },
];

const TEMPLATE_HEADERS = [
  '姓名',
  '手机号',
  '工号',
  '邮箱',
  '部门',
  '是否部门负责人',
  '角色权限',
] as const;

type OrgMemberImportRow = Record<string, string>;

const treeSelectProps = {
  value: 'id',
  label: 'name',
  children: 'children',
};

const memberFormRef = ref<FormInstance>();
// jdy2-audit: R3-05 locks —— 手机号 / 角色不可改时置灰并说明原因（规则见 ./jdy2-member-guard.ts）
const jdy2PhoneIsLocked = computed(() => jdy2PhoneLocked(props.memberMode));
const jdy2RoleLock = computed(() => jdy2RoleLockReason(props.memberMode));
const memberFormModel = reactive<MemberFormModel>({
  name: '',
  jobNo: '',
  phone: '',
  email: '',
  departmentId: '',
  transferDepartmentId: '',
  isDepartmentHead: false,
  permissionRole: 'employee',
  status: 'normal',
});

const memberDialogTitle = computed(() => (props.memberMode === 'create' ? '新增员工' : '编辑员工'));

const departmentTreeData = computed(() => props.orgTreeData);

const memberFormRules: FormRules<MemberFormModel> = {
  name: [{ required: true, message: '请输入姓名', trigger: 'blur' }],
  phone: [
    { required: true, message: '请输入手机号', trigger: 'blur' },
    { pattern: /^1\d{10}$/, message: '请输入正确的手机号', trigger: 'blur' },
  ],
  email: [{ type: 'email', message: '请输入正确的邮箱', trigger: 'blur' }],
  departmentId: [{ required: true, message: '请选择部门', trigger: 'change' }],
  status: [{ required: true, message: '请选择账号状态', trigger: 'change' }],
};

function resetMemberForm() {
  memberFormModel.id = undefined;
  memberFormModel.name = '';
  memberFormModel.jobNo = '';
  memberFormModel.phone = '';
  memberFormModel.email = '';
  memberFormModel.departmentId = props.memberDefaultDepartmentId || '';
  memberFormModel.transferDepartmentId = '';
  memberFormModel.isDepartmentHead = false;
  memberFormModel.permissionRole = 'employee';
  memberFormModel.status = 'normal';
  memberFormRef.value?.clearValidate();
}

function fillMemberForm(data: MemberFormModel) {
  memberFormModel.id = data.id;
  memberFormModel.name = data.name;
  memberFormModel.jobNo = data.jobNo;
  memberFormModel.phone = data.phone;
  memberFormModel.email = data.email;
  memberFormModel.departmentId = data.departmentId;
  memberFormModel.transferDepartmentId = data.transferDepartmentId;
  memberFormModel.isDepartmentHead = data.isDepartmentHead;
  memberFormModel.permissionRole = data.permissionRole;
  memberFormModel.status = data.status;
}

watch(memberVisible, (isVisible) => {
  if (!isVisible) {
    resetMemberForm();
    return;
  }
  if (props.memberMode === 'edit' && props.editingMember) {
    fillMemberForm(props.editingMember);
    return;
  }
  resetMemberForm();
});

function closeMemberDialog() {
  memberVisible.value = false;
}

async function saveMember() {
  if (!memberFormRef.value) return;
  const valid = await memberFormRef.value.validate().catch(() => false);
  if (!valid) return;
  emit('saveMember', {
    id: memberFormModel.id,
    name: memberFormModel.name.trim(),
    jobNo: memberFormModel.jobNo.trim(),
    phone: memberFormModel.phone.trim(),
    email: memberFormModel.email.trim(),
    departmentId: memberFormModel.departmentId,
    transferDepartmentId: memberFormModel.transferDepartmentId,
    isDepartmentHead: memberFormModel.isDepartmentHead,
    permissionRole: memberFormModel.permissionRole,
    status: memberFormModel.status,
  });
}

const uploading = ref(false);
const importing = ref(false);
const selectedFile = ref<File | null>(null);
const parsedRows = ref<OrgMemberImportRow[]>([]);
const importResult = ref<OrgMemberImportResult | null>(null);

function normalizeHeader(value: unknown): string {
  return String(value ?? '')
    .trim()
    .replace(/\s+/g, '');
}

function rowToObject(headers: string[], values: unknown[]): OrgMemberImportRow | null {
  const row: OrgMemberImportRow = {};
  let hasValue = false;

  headers.forEach((header, index) => {
    if (!header) return;
    const cell = String(values[index] ?? '').trim();
    if (cell !== '') {
      hasValue = true;
    }
    row[header] = cell;
  });

  return hasValue ? row : null;
}

function sheetToRows(matrix: unknown[][]): OrgMemberImportRow[] {
  if (matrix.length === 0) return [];

  const headerRow = matrix[0] ?? [];
  const headers = headerRow.map((cell) => normalizeHeader(cell));

  const rows: OrgMemberImportRow[] = [];
  for (let i = 1; i < matrix.length; i += 1) {
    const parsed = rowToObject(headers, matrix[i] ?? []);
    if (parsed) {
      rows.push(parsed);
    }
  }

  return rows;
}

function parseCsvText(text: string): OrgMemberImportRow[] {
  const normalized = text.replace(/^\uFEFF/, '');
  const lines = normalized.split(/\r?\n/).filter((line) => line.trim() !== '');
  if (lines.length === 0) return [];

  const matrix = lines.map((line) => {
    const cells: string[] = [];
    let current = '';
    let inQuotes = false;

    for (let i = 0; i < line.length; i += 1) {
      const ch = line[i];
      if (ch === '"') {
        if (inQuotes && line[i + 1] === '"') {
          current += '"';
          i += 1;
        } else {
          inQuotes = !inQuotes;
        }
      } else if (ch === ',' && !inQuotes) {
        cells.push(current);
        current = '';
      } else {
        current += ch;
      }
    }
    cells.push(current);

    return cells;
  });

  return sheetToRows(matrix);
}

async function parseOrgMemberImportFile(file: File): Promise<OrgMemberImportRow[]> {
  const lowerName = file.name.toLowerCase();

  if (lowerName.endsWith('.csv')) {
    const text = await file.text();
    return parseCsvText(text);
  }

  if (lowerName.endsWith('.xlsx') || lowerName.endsWith('.xls')) {
    const buffer = await file.arrayBuffer();
    const workbook = XLSX.read(buffer, { type: 'array' });
    const sheetName = workbook.SheetNames[0];
    if (!sheetName) return [];
    const sheet = workbook.Sheets[sheetName];
    const matrix = XLSX.utils.sheet_to_json<unknown[]>(sheet, { header: 1, defval: '' });
    return sheetToRows(matrix);
  }

  throw new Error('仅支持 .csv、.xlsx、.xls 文件');
}

function validateImportHeaders(rows: OrgMemberImportRow[]): void {
  if (rows.length === 0) {
    throw new Error('文件中没有可导入的数据行');
  }

  const first = rows[0];
  const keys = Object.keys(first);
  const missing = TEMPLATE_HEADERS.filter((header) => !keys.includes(header));
  if (missing.length > 0) {
    throw new Error(`缺少必填列：${missing.join('、')}`);
  }
}

function resetImportState() {
  selectedFile.value = null;
  parsedRows.value = [];
  importResult.value = null;
  uploading.value = false;
  importing.value = false;
}

function closeImportDialog() {
  importVisible.value = false;
  resetImportState();
}

async function downloadImportTemplate() {
  try {
    await downloadOrgMemberImportTemplate();
    ElMessage.success('模板已下载');
  } catch {
    ElMessage.error('模板下载失败');
  }
}

async function handleFileChange(uploadFile: { raw?: File }) {
  const file = uploadFile.raw;
  if (!file) return;

  uploading.value = true;
  importResult.value = null;
  try {
    const rows = await parseOrgMemberImportFile(file);
    validateImportHeaders(rows);
    if (rows.length > ORG_MEMBER_IMPORT_BATCH_LIMIT) {
      throw new Error(ORG_MEMBER_IMPORT_LIMIT_MESSAGE);
    }
    selectedFile.value = file;
    parsedRows.value = rows;
  } catch (error) {
    selectedFile.value = null;
    parsedRows.value = [];
    ElMessage.error(error instanceof Error ? error.message : '文件解析失败');
  } finally {
    uploading.value = false;
  }
}

async function importMembers() {
  if (importing.value) return;
  if (parsedRows.value.length === 0) {
    ElMessage.warning('请先选择导入文件');
    return;
  }
  if (parsedRows.value.length > ORG_MEMBER_IMPORT_BATCH_LIMIT) {
    ElMessage.error(ORG_MEMBER_IMPORT_LIMIT_MESSAGE);
    return;
  }

  importing.value = true;
  try {
    const result = await importOrgMembers(parsedRows.value);
    importResult.value = result;
    if (result.failed === 0) {
      ElMessage.success(`导入成功，共 ${result.success} 条`);
      emit('importSuccess');
      closeImportDialog();
      return;
    }
    ElMessage.warning(`导入完成：成功 ${result.success} 条，失败 ${result.failed} 条`);
    if (result.success > 0) {
      emit('importSuccess');
    }
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : '导入失败');
  } finally {
    importing.value = false;
  }
}

const transferLoading = ref(false);
const transferRecords = ref<OrgTransferLogDto[]>([]);
const transferTotal = ref(0);
const transferPage = ref(1);
const transferPageSize = ref(10);
const transferTableWrapRef = ref<HTMLElement | null>(null);
const transferTableHeight = ref(360);
const TRANSFER_PAGE_SIZES = [10, 15, 20, 50] as const;

useResizeObserver(transferTableWrapRef, (entries) => {
  const entry = entries[0];
  if (!entry) return;
  const height = Math.floor(entry.contentRect.height);
  if (height > 0) transferTableHeight.value = height;
});

const TRANSFER_PERMISSION_SORT_ORDER: Record<ApiPermissionLevel, number> = {
  super_admin: 1,
  admin: 2,
  employee: 3,
};

function getTransferRowIndex(index: number) {
  return (transferPage.value - 1) * transferPageSize.value + index + 1;
}

function getTransferSortName(row: OrgTransferLogDto) {
  return getTransferDisplayRow(row)?.display_name || props.transferMember?.name || '';
}

function getTransferSortPhone(row: OrgTransferLogDto) {
  const phone = getTransferDisplayRow(row)?.mobile || props.transferMember?.phone || '';
  return phone.replace(/\D/g, '');
}

function getTransferSortDepartment(row: OrgTransferLogDto) {
  return getTransferDisplayRow(row)?.department_path || '';
}

function getTransferSortPermissionLevel(row: OrgTransferLogDto) {
  const level = getTransferDisplayRow(row)?.permission_level;
  return level ? TRANSFER_PERMISSION_SORT_ORDER[level] : Number.MAX_SAFE_INTEGER;
}

function getTransferSortOperatedAt(row: OrgTransferLogDto) {
  const value = getTransferDisplayRow(row)?.operated_at || row.effective_at || row.created_at || '';
  const time = new Date(value).getTime();
  return Number.isNaN(time) ? 0 : time;
}

function sortTransferByName(a: OrgTransferLogDto, b: OrgTransferLogDto) {
  return getTransferSortName(a).localeCompare(getTransferSortName(b), 'zh-CN');
}

function sortTransferByPhone(a: OrgTransferLogDto, b: OrgTransferLogDto) {
  return getTransferSortPhone(a).localeCompare(getTransferSortPhone(b), 'zh-CN');
}

function sortTransferByDepartment(a: OrgTransferLogDto, b: OrgTransferLogDto) {
  return getTransferSortDepartment(a).localeCompare(getTransferSortDepartment(b), 'zh-CN');
}

function sortTransferByPermissionLevel(a: OrgTransferLogDto, b: OrgTransferLogDto) {
  return getTransferSortPermissionLevel(a) - getTransferSortPermissionLevel(b);
}

function sortTransferByOperatedAt(a: OrgTransferLogDto, b: OrgTransferLogDto) {
  return getTransferSortOperatedAt(a) - getTransferSortOperatedAt(b);
}

function formatDateTime(value: string | null) {
  if (!value) return '-';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleString('zh-CN', { hour12: false });
}

function formatTransferPhone(phone: string | null | undefined) {
  if (!phone) return '-';
  const digits = phone.replace(/\D/g, '');
  if (digits.length === 11) {
    return `${digits.slice(0, 3)} ${digits.slice(3, 7)} ${digits.slice(7)}`;
  }
  return phone;
}

function getTransferDisplayRow(log: OrgTransferLogDto) {
  return log.display_row;
}

async function loadTransferRecords() {
  const memberId = props.transferMember?.id?.trim();
  if (!memberId) {
    transferRecords.value = [];
    transferTotal.value = 0;
    return;
  }

  transferLoading.value = true;
  try {
    const result = await fetchOrgMemberTransfers(
      Number(memberId),
      transferPage.value,
      transferPageSize.value,
    );
    transferRecords.value = result.items;
    transferTotal.value = result.total;
  } catch (error) {
    ElMessage.error(extractOrgErrorMessage(error));
    transferRecords.value = [];
    transferTotal.value = 0;
  } finally {
    transferLoading.value = false;
  }
}

watch(
  () => transferVisible.value,
  (open) => {
    if (!open) {
      return;
    }
    transferPage.value = 1;
    loadTransferRecords();
  },
);

watch([transferPage, transferPageSize], () => {
  if (transferVisible.value) loadTransferRecords();
});

const orgFormRef = ref<FormInstance>();
const orgFormModel = reactive<OrgFormModel>({
  name: '',
});

const orgDialogTitle = computed(() => {
  if (props.orgMode === 'edit') return '编辑组织';
  if (props.orgParentId && props.orgParentId !== props.rootOrgId) return '新增子组织';
  return '新增组织';
});

const orgFormRules: FormRules<OrgFormModel> = {
  name: [{ required: true, message: '请输入组织名称', trigger: 'blur' }],
};

function resetOrgForm() {
  orgFormModel.id = undefined;
  orgFormModel.name = '';
  orgFormRef.value?.clearValidate();
}

function fillOrgForm(data: OrgFormModel) {
  orgFormModel.id = data.id;
  orgFormModel.name = data.name;
}

watch(orgVisible, (isVisible) => {
  if (!isVisible) {
    resetOrgForm();
    return;
  }
  if (props.orgMode === 'edit' && props.orgEditRecord) {
    fillOrgForm({
      id: props.orgEditRecord.id,
      name: props.orgEditRecord.name,
    });
    return;
  }
  resetOrgForm();
});

function closeOrgDialog() {
  orgVisible.value = false;
}

async function saveOrg() {
  if (!orgFormRef.value) return;
  const valid = await orgFormRef.value.validate().catch(() => false);
  if (!valid) return;
  emit('saveOrg', {
    id: orgFormModel.id,
    name: orgFormModel.name.trim(),
  });
}
</script>

<template>
  <StandardDialog v-model="memberVisible" :title="memberDialogTitle" width="560px">
    <ElForm
      ref="memberFormRef"
      :model="memberFormModel"
      :rules="memberFormRules"
      label-width="110px"
    >
      <ElFormItem label="姓名" prop="name" required>
        <ElInput v-model="memberFormModel.name" maxlength="20" placeholder="请输入姓名" clearable />
      </ElFormItem>
      <ElFormItem label="工号" prop="jobNo">
        <ElInput
          v-model="memberFormModel.jobNo"
          maxlength="20"
          placeholder="请输入工号"
          clearable
        />
      </ElFormItem>
      <ElFormItem label="手机号" prop="phone" required>
        <ElInput
          v-model="memberFormModel.phone"
          maxlength="11"
          placeholder="请输入手机号"
          clearable
          :disabled="jdy2PhoneIsLocked"
          data-jdy2="jdy2-audit: R3-05 phone"
        />
        <div v-if="jdy2PhoneIsLocked" class="mt-4px text-12px leading-18px text-[var(--el-text-color-secondary)]">
          {{ JDY2_PHONE_LOCK_HINT }}
        </div>
      </ElFormItem>
      <ElFormItem label="邮箱" prop="email">
        <ElInput
          v-model="memberFormModel.email"
          maxlength="50"
          placeholder="请输入邮箱"
          clearable
        />
      </ElFormItem>
      <ElFormItem label="部门" prop="departmentId" required>
        <ElTreeSelect
          v-model="memberFormModel.departmentId"
          :data="departmentTreeData"
          node-key="id"
          :props="treeSelectProps"
          placeholder="请选择部门"
          filterable
          check-strictly
          default-expand-all
          teleported
          class="w-full"
        />
      </ElFormItem>
      <ElFormItem v-if="props.memberMode === 'edit'" label="转岗" prop="transferDepartmentId">
        <ElTreeSelect
          v-model="memberFormModel.transferDepartmentId"
          :data="departmentTreeData"
          node-key="id"
          :props="treeSelectProps"
          placeholder="可支持搜索查询"
          filterable
          clearable
          check-strictly
          default-expand-all
          teleported
          class="w-full"
        />
      </ElFormItem>
      <ElFormItem label="部门负责人" prop="isDepartmentHead">
        <ElSelect v-model="memberFormModel.isDepartmentHead" class="w-full">
          <ElOption label="否" :value="false" />
          <ElOption label="是" :value="true" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="角色权限配置" prop="permissionRole">
        <div
          v-if="jdy2RoleLock"
          class="mb-4px w-full text-12px leading-18px text-[var(--el-text-color-secondary)]"
        >
          {{ jdy2RoleLock }}
        </div>
        <ElSelect
          v-model="memberFormModel.permissionRole"
          placeholder="请选择角色权限"
          class="w-full"
          :disabled="Boolean(jdy2RoleLock)"
          data-jdy2="jdy2-audit: R3-09 role"
        >
          <ElOption
            v-for="item in permissionRoleOptions"
            :key="item.value"
            :label="item.label"
            :value="item.value"
          />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="账号状态" prop="status" required>
        <ElRadioGroup v-model="memberFormModel.status">
          <ElRadio value="normal">正常</ElRadio>
          <ElRadio value="frozen">冻结</ElRadio>
        </ElRadioGroup>
      </ElFormItem>
    </ElForm>

    <template #footer>
      <ElButton @click="closeMemberDialog">取消</ElButton>
      <ElButton type="primary" @click="saveMember">确定</ElButton>
    </template>
  </StandardDialog>

  <StandardDialog v-model="importVisible" title="导入成员" width="720px" @closed="resetImportState">
    <div class="member-import-dialog">
      <ElAlert
        type="info"
        :closable="false"
        show-icon
        data-jdy2="jdy2-f2: import password hint"
        title="支持 .csv / .xlsx；手机号不存在将自动开户（初始密码 123456，首次登录须改密；忘了密码可在成员行点「重置密码」恢复成初始密码）。部门可填名称，或「父部门/子部门」（如 生产部/A车间，不要求从根写全）。"
      />

      <div class="member-import-dialog__actions">
        <ElButton :icon="Download" @click="downloadImportTemplate">下载导入模板</ElButton>
      </div>

      <ElUpload
        drag
        :auto-upload="false"
        :show-file-list="true"
        :limit="1"
        accept=".csv,.xlsx,.xls"
        :disabled="uploading || importing"
        @change="handleFileChange"
      >
        <ElIcon class="member-import-dialog__upload-icon"><UploadFilled /></ElIcon>
        <div class="el-upload__text">
          将文件拖到此处，或
          <em>点击上传</em>
        </div>
        <template #tip>
          <div class="el-upload__tip">已解析 {{ parsedRows.length }} 行数据</div>
          <div class="el-upload__tip member-import-dialog__limit-tip">
            单次最多导入 300 条数据，请将文件拆分后分多次导入。
          </div>
        </template>
      </ElUpload>

      <ElTable
        v-if="importResult && importResult.errors.length > 0"
        :data="importResult.errors"
        max-height="220"
        class="member-import-dialog__errors"
      >
        <ElTableColumn prop="row" label="行号" width="80" />
        <ElTableColumn prop="mobile" label="手机号" width="140" />
        <ElTableColumn prop="message" label="失败原因" min-width="240" />
      </ElTable>
    </div>

    <template #footer>
      <ElButton @click="closeImportDialog">取消</ElButton>
      <ElButton type="primary" :loading="importing" :disabled="importing" @click="importMembers">
        开始导入
      </ElButton>
    </template>
  </StandardDialog>

  <StandardDialog
    v-model="transferVisible"
    :title="`转岗记录${transferMember?.name ? ` - ${transferMember.name}` : ''}`"
    width="1100px"
  >
    <div class="member-transfer-dialog">
      <div ref="transferTableWrapRef" class="member-transfer-dialog__table-body">
        <ElTable
          v-loading="transferLoading"
          :data="transferRecords"
          row-key="id"
          stripe
          fit
          :height="transferTableHeight"
          class="list-table member-transfer-dialog__table"
          header-row-class-name="list-table__header"
          empty-text="暂无转岗记录"
        >
          <ElTableColumn
            type="index"
            label="序号"
            width="58"
            align="center"
            header-align="center"
            :index="getTransferRowIndex"
          />
          <ElTableColumn
            label="员工姓名"
            min-width="100"
            align="center"
            header-align="center"
            sortable
            :sort-method="sortTransferByName"
          >
            <template #default="{ row }">
              {{ getTransferDisplayRow(row)?.display_name || transferMember?.name || '-' }}
            </template>
          </ElTableColumn>
          <ElTableColumn
            label="手机号"
            min-width="140"
            align="center"
            header-align="center"
            sortable
            :sort-method="sortTransferByPhone"
          >
            <template #default="{ row }">
              {{ formatTransferPhone(getTransferDisplayRow(row)?.mobile || transferMember?.phone) }}
            </template>
          </ElTableColumn>
          <ElTableColumn
            label="角色权限配置"
            min-width="120"
            align="center"
            header-align="center"
            sortable
            :sort-method="sortTransferByPermissionLevel"
          >
            <template #default="{ row }">
              {{
                getTransferDisplayRow(row)?.permission_level
                  ? getApiPermissionLevelLabel(getTransferDisplayRow(row)!.permission_level)
                  : '-'
              }}
            </template>
          </ElTableColumn>
          <ElTableColumn
            label="所属部门"
            min-width="220"
            show-overflow-tooltip
            align="center"
            header-align="center"
            sortable
            :sort-method="sortTransferByDepartment"
          >
            <template #default="{ row }">
              {{ getTransferDisplayRow(row)?.department_path || '-' }}
            </template>
          </ElTableColumn>
          <ElTableColumn
            label="操作时间"
            min-width="168"
            align="center"
            header-align="center"
            sortable
            :sort-method="sortTransferByOperatedAt"
          >
            <template #default="{ row }">
              {{
                formatDateTime(
                  getTransferDisplayRow(row)?.operated_at || row.effective_at || row.created_at,
                )
              }}
            </template>
          </ElTableColumn>
        </ElTable>
      </div>

      <section class="list-pager member-transfer-dialog__pagination">
        <span class="list-pager__total">共 {{ transferTotal }} 条</span>
        <ElPagination
          v-model:current-page="transferPage"
          v-model:page-size="transferPageSize"
          :total="transferTotal"
          :page-sizes="[...TRANSFER_PAGE_SIZES]"
          layout="sizes, prev, pager, next, jumper"
          background
          class="list-pager__control"
        />
      </section>
    </div>
  </StandardDialog>

  <StandardDialog v-model="orgVisible" :title="orgDialogTitle" width="560px">
    <div v-if="orgParentName" class="org-dialog__context">
      <span class="org-dialog__context-label">上级组织</span>
      <span class="org-dialog__context-value">{{ orgParentName }}</span>
    </div>

    <ElForm ref="orgFormRef" :model="orgFormModel" :rules="orgFormRules" label-width="88px">
      <ElFormItem label="组织名称" prop="name" required>
        <ElInput
          v-model="orgFormModel.name"
          maxlength="50"
          placeholder="请输入组织名称"
          clearable
        />
      </ElFormItem>
    </ElForm>

    <template #footer>
      <ElButton @click="closeOrgDialog">取消</ElButton>
      <ElButton type="primary" @click="saveOrg">保存</ElButton>
    </template>
  </StandardDialog>
</template>

<style lang="scss">
.member-transfer-dialog__table.el-table {
  width: 100%;
  --el-table-border-color: #e4ebf3;

  &::before,
  &::after,
  .el-table__inner-wrapper::before,
  .el-table__inner-wrapper::after,
  .el-table__border-left-patch,
  .el-table__border-right-patch,
  .el-table__border-bottom-patch {
    display: none;
  }

  .list-table__header th.el-table__cell,
  .el-table__header th.el-table__cell {
    border-top: 1px solid #e4ebf3;
    border-right: 1px solid #e4ebf3;
    border-bottom: 1px solid #dce3ec;
  }

  .el-table__header th.el-table__cell:first-child {
    border-left: 1px solid #e4ebf3;
  }

  .el-table__body td.el-table__cell {
    border-right: 1px solid #e4ebf3;
    border-bottom: 1px solid #eef2f6;
  }

  .el-table__body td.el-table__cell:first-child {
    border-left: 1px solid #e4ebf3;
  }

  .el-table__body-wrapper {
    background: #fff;
  }
}

.member-transfer-dialog .list-pager {
  margin-top: 12px;
  padding-top: 0;
  border-top: none;
}
</style>

<style scoped lang="scss">
.member-import-dialog {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.member-import-dialog__actions {
  display: flex;
  justify-content: flex-start;
}

.member-import-dialog__upload-icon {
  font-size: 48px;
  color: var(--el-color-primary);
}

.member-import-dialog__limit-tip {
  margin-top: 4px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.member-import-dialog__errors {
  margin-top: 4px;
}

.member-transfer-dialog {
  display: flex;
  max-height: 68vh;
  flex-direction: column;
}

.member-transfer-dialog__table-body {
  min-height: 240px;
  max-height: calc(68vh - 56px);
  flex: 1;
  overflow: hidden;
}

.member-transfer-dialog__pagination {
  flex-shrink: 0;
  margin-top: 12px;
  padding-top: 0;
  border-top: none;
}

.org-dialog__context {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 16px;
  padding: 10px 12px;
  border-radius: 6px;
  background: #f5f7fb;
}

.org-dialog__context-label {
  flex-shrink: 0;
  font-size: 13px;
  color: #64748b;
}

.org-dialog__context-value {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}
</style>
