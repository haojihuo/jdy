<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type FormPublishDto,
  type FormPublishUpsertInput,
  extractFormPublishErrorMessage,
  fetchFormPublish,
  saveFormPublish,
} from '@/service/api/form-publish';
import {
  type SysAppAccessMemberDto,
  extractSystemAppErrorMessage,
  fetchSystemAppAccessMembers,
} from '@/service/api/system-app';
import type { TreeNodeKind } from '@/service/api/system-column';
import type { PickerMember } from '@/features/member-picker';
import StandardDialog from '@/components/common/standard-dialog.vue';
import {
  fetchLatestDefinitionId,
  getDraftSchema,
} from '@/views/dashboard-page/services/dashboard-api';
import { confirmPublicFigures } from '@/views/dashboard-page/utils/jdy2-data-scope'; // jdy2-xj
import PublishInternal from './internal.vue';
import PublishPublicLink from './public-link.vue';
import type {
  ColumnPublishKind,
  FormPermissionBlockModel,
  PublishDataScopeOption,
  PublishMemberScope,
} from './types';

defineOptions({ name: 'CubeSystemColumnPublishDialog' });

const DATA_SCOPE_OPTIONS: PublishDataScopeOption[] = [
  { label: '仅添加数据', value: 'add_only' },
  { label: '添加并管理本人数据', value: 'manage_own' },
  { label: '添加并管理本部门数据', value: 'manage_dept' },
  { label: '添加并管理全部数据', value: 'manage_all' },
];

const PAGE_DATA_SCOPE_OPTIONS: PublishDataScopeOption[] = [{ label: '查看', value: 'manage_all' }];

const VALID_DATA_SCOPES = new Set(DATA_SCOPE_OPTIONS.map((item) => item.value));
const MAX_PERMISSION_COUNT = DATA_SCOPE_OPTIONS.length;

/** 聚合页/仪表盘固定权限类型 */
const PAGE_PUBLISH_DATA_SCOPE = PAGE_DATA_SCOPE_OPTIONS[0].value;

const props = withDefaults(
  defineProps<{
    formName?: string;
    nodeName?: string;
    systemAppId?: number;
    columnId?: number;
    formId?: string;
    nodeId?: string;
    kind?: TreeNodeKind;
    formType?: 'normal' | 'flow' | null;
  }>(),
  {
    formName: '',
    nodeName: '',
    systemAppId: 0,
    columnId: 0,
    formId: '',
    nodeId: '',
    kind: 'form',
    formType: null,
  },
);

const visible = defineModel<boolean>({ required: true });
const fullscreen = defineModel<boolean>('fullscreen', { default: false });

const publishLoading = ref(false);
const dialogLoading = ref(false);
const permissionBlocks = ref<FormPermissionBlockModel[]>([]);
/** 各权限块打开弹窗时从接口载入的自定义成员快照（Tab 切换时回显，不含未保存编辑） */
const savedCustomMembersByBlockId = ref<Record<string, PickerMember[]>>({});

const mainActiveTab = ref<'internal' | 'public-link'>('internal');
const publicLinkRef = ref<InstanceType<typeof PublishPublicLink> | null>(null);

const accessMembersLoading = ref(false);
const accessMembers = ref<PickerMember[]>([]);

const publishKind = computed<ColumnPublishKind>(() => {
  if (props.kind === 'custom_page') return 'custom_page';
  if (props.kind === 'aggregate') return 'aggregate';
  if (props.kind === 'dashboard') return 'dashboard';
  if (props.kind === 'form' && props.formType === 'flow') return 'flow_form';
  return 'form';
});

const isFormKind = computed(
  () => publishKind.value === 'form' || publishKind.value === 'flow_form',
);

// 公开链接属于二期功能，暂不展示入口及对应配置面板。
const showPublicLinkTab = false;

const internalDataScopeOptions = computed(() =>
  isFormKind.value ? DATA_SCOPE_OPTIONS : PAGE_DATA_SCOPE_OPTIONS,
);

const displayNodeName = computed(() => {
  const name = props.nodeName.trim() || props.formName.trim();
  return name || '未命名栏目';
});

const nodeId = computed(() => props.nodeId.trim() || props.formId.trim());

const dialogTitle = computed(() => {
  if (publishKind.value === 'custom_page') return '发布自定义页面';
  if (publishKind.value === 'aggregate') return '发布聚合页';
  if (publishKind.value === 'dashboard') return '发布仪表盘';
  return '发布表单';
});

const pickerContext = computed(() => ({
  scene: 'form-publish',
  systemId: props.systemAppId,
  columnId: props.columnId,
  nodeId: nodeId.value,
}));

const canAddPermission = computed(() => permissionBlocks.value.length < MAX_PERMISSION_COUNT);

function createBlockId(): string {
  return `perm-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

function clonePickerMembers(members: PickerMember[]): PickerMember[] {
  return members.map((member) => ({ ...member }));
}

function normalizeMemberScope(raw: string): PublishMemberScope {
  return raw.trim().toLowerCase() === 'custom' ? 'custom' : 'all';
}

function setSavedCustomMembersFromBlocks(blocks: FormPermissionBlockModel[]) {
  const next: Record<string, PickerMember[]> = {};
  for (const block of blocks) {
    next[block.id] = block.memberScope === 'custom' ? clonePickerMembers(block.members) : [];
  }
  savedCustomMembersByBlockId.value = next;
}

function trackSavedCustomMembersForBlock(blockId: string) {
  savedCustomMembersByBlockId.value = {
    ...savedCustomMembersByBlockId.value,
    [blockId]: [],
  };
}

function untrackSavedCustomMembersForBlock(blockId: string) {
  savedCustomMembersByBlockId.value = Object.fromEntries(
    Object.entries(savedCustomMembersByBlockId.value).filter(([id]) => id !== blockId),
  );
}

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

function getUsedDataScopes(excludeIndex?: number): Set<string> {
  return new Set(
    permissionBlocks.value
      .filter((_, itemIndex) => itemIndex !== excludeIndex)
      .map((block) => block.dataScope),
  );
}

function getFirstUnusedDataScope(): string | null {
  const used = getUsedDataScopes();
  const option = DATA_SCOPE_OPTIONS.find((item) => !used.has(item.value));
  return option?.value ?? null;
}

function createPermissionBlock(
  overrides?: Partial<FormPermissionBlockModel>,
): FormPermissionBlockModel | null {
  const dataScope = overrides?.dataScope ?? getFirstUnusedDataScope();
  if (!dataScope) return null;

  return {
    id: overrides?.id ?? createBlockId(),
    name: overrides?.name ?? `权限 ${permissionBlocks.value.length + 1}`,
    dataScope,
    memberScope: overrides?.memberScope ?? 'all',
    members: overrides?.members ?? [],
  };
}

function resetFormBlocks() {
  permissionBlocks.value = [
    {
      id: createBlockId(),
      name: '权限 1',
      dataScope: 'add_only',
      memberScope: 'all',
      members: [],
    },
  ];
  setSavedCustomMembersFromBlocks(permissionBlocks.value);
}

function resetPageBlocks() {
  permissionBlocks.value = [
    {
      id: createBlockId(),
      name: '权限 1',
      dataScope: PAGE_PUBLISH_DATA_SCOPE,
      memberScope: 'all',
      members: [],
    },
  ];
  setSavedCustomMembersFromBlocks(permissionBlocks.value);
}

function resolveMembersFromIds(iamUserIds: number[], pool: PickerMember[]): PickerMember[] {
  const byId = new Map(pool.map((member) => [member.id, member]));
  const result: PickerMember[] = [];
  for (const rawId of iamUserIds) {
    const id = String(rawId);
    const found = byId.get(id);
    if (found) {
      result.push(found);
    } else {
      result.push({
        id,
        name: `成员${id}`,
        jobNo: '',
        department: '',
        orgId: '',
        permissionRole: 'employee',
        status: 'normal',
      });
    }
  }
  return result;
}

function mapPublishDtoToPageBlock(
  dto: FormPublishDto,
  pool: PickerMember[],
): FormPermissionBlockModel {
  const firstScope = [...(dto.scopes ?? [])].sort(
    (a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0),
  )[0];
  const memberScope = normalizeMemberScope(String(firstScope?.member_scope || ''));
  const members =
    memberScope === 'custom' ? resolveMembersFromIds(firstScope?.iam_user_ids ?? [], pool) : [];

  return {
    id: createBlockId(),
    name: firstScope?.name?.trim() || '权限 1',
    dataScope: PAGE_PUBLISH_DATA_SCOPE,
    memberScope,
    members,
  };
}

function mapPublishDtoToFormBlocks(
  dto: FormPublishDto,
  pool: PickerMember[],
): FormPermissionBlockModel[] {
  const blocks: FormPermissionBlockModel[] = [];
  const seen = new Set<string>();

  const scopes = [...(dto.scopes ?? [])].sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0));

  for (const scope of scopes) {
    const dataScope = String(scope.data_scope || '').trim();
    if (VALID_DATA_SCOPES.has(dataScope) && !seen.has(dataScope)) {
      seen.add(dataScope);
      const memberScopeRaw = String(scope.member_scope || '').trim();
      const memberScope: PublishMemberScope = memberScopeRaw === 'custom' ? 'custom' : 'all';
      const members =
        memberScope === 'custom' ? resolveMembersFromIds(scope.iam_user_ids ?? [], pool) : [];

      blocks.push({
        id: createBlockId(),
        name: scope.name?.trim() || `权限 ${blocks.length + 1}`,
        dataScope,
        memberScope,
        members,
      });
    }
  }

  return blocks;
}

function buildFormSavePayload(definitionId?: number | null): FormPublishUpsertInput {
  const payload: FormPublishUpsertInput = {
    form_key: nodeId.value || null,
    scopes: permissionBlocks.value.map((block, index) => ({
      name: block.name?.trim(),
      data_scope: block.dataScope,
      member_scope: block.memberScope,
      sort_order: index,
      iam_user_ids:
        block.memberScope === 'custom'
          ? block.members
              .map((member) => Number(member.id))
              .filter((id) => Number.isFinite(id) && id > 0)
          : [],
    })),
  };
  // 仅仪表盘钉住 definition；表单勿传 null，避免清空已有 form definition_id
  if (definitionId !== undefined) {
    payload.definition_id = definitionId;
  }
  return payload;
}

async function loadAccessMembers(): Promise<PickerMember[]> {
  const systemAppId = props.systemAppId;
  if (!systemAppId || systemAppId <= 0) {
    accessMembers.value = [];
    return [];
  }

  accessMembersLoading.value = true;
  try {
    const items = await fetchSystemAppAccessMembers(systemAppId);
    const mapped = items.map(mapAccessMember);
    accessMembers.value = mapped;
    return mapped;
  } catch (error) {
    accessMembers.value = [];
    ElMessage.error(extractSystemAppErrorMessage(error) || '加载系统授权成员失败');
    return [];
  } finally {
    accessMembersLoading.value = false;
  }
}

async function loadPublishConfig(pool: PickerMember[]) {
  const systemAppId = props.systemAppId;
  const columnId = props.columnId;
  if (!systemAppId || systemAppId <= 0 || !columnId || columnId <= 0) {
    if (isFormKind.value) resetFormBlocks();
    else resetPageBlocks();
    return;
  }

  try {
    const dto = await fetchFormPublish(systemAppId, columnId);
    if (!dto?.scopes?.length) {
      if (isFormKind.value) resetFormBlocks();
      else resetPageBlocks();
      return;
    }

    if (isFormKind.value) {
      const blocks = mapPublishDtoToFormBlocks(dto, pool);
      permissionBlocks.value = blocks.length ? blocks : createDefaultFormBlocks();
    } else {
      permissionBlocks.value = [mapPublishDtoToPageBlock(dto, pool)];
    }
    setSavedCustomMembersFromBlocks(permissionBlocks.value);
  } catch (error) {
    if (isFormKind.value) resetFormBlocks();
    else resetPageBlocks();
    ElMessage.error(extractFormPublishErrorMessage(error) || '加载发布配置失败');
  }
}

function createDefaultFormBlocks(): FormPermissionBlockModel[] {
  return [
    {
      id: createBlockId(),
      name: '权限 1',
      dataScope: 'add_only',
      memberScope: 'all',
      members: [],
    },
  ];
}

async function bootstrapDialog() {
  publishLoading.value = false;
  if (isFormKind.value) resetFormBlocks();
  else resetPageBlocks();
  publicLinkRef.value?.resetPublicLinkConfig();
  mainActiveTab.value = 'internal';
  dialogLoading.value = true;
  try {
    const pool = await loadAccessMembers();
    await loadPublishConfig(pool);
  } finally {
    dialogLoading.value = false;
  }
}

function handleAddPermission() {
  if (!canAddPermission.value) {
    ElMessage.warning('每种数据权限条件只能配置一次，已达上限');
    return;
  }

  const block = createPermissionBlock();
  if (!block) {
    ElMessage.warning('每种数据权限条件只能配置一次，已达上限');
    return;
  }

  permissionBlocks.value = [...permissionBlocks.value, block];
  trackSavedCustomMembersForBlock(block.id);
}

function handleRemovePermission(index: number) {
  if (permissionBlocks.value.length <= 1) return;
  const removedId = permissionBlocks.value[index]?.id;
  permissionBlocks.value = permissionBlocks.value.filter((_, itemIndex) => itemIndex !== index);
  if (removedId) untrackSavedCustomMembersForBlock(removedId);
}

function validateFormBlocks(): boolean {
  const usedScopes = new Set<string>();

  for (const [index, block] of permissionBlocks.value.entries()) {
    const name = block.name?.trim();
    if (!name) {
      ElMessage.warning(`权限 ${index + 1}：请输入权限名称`);
      return false;
    }
    if (name.length > 100) {
      ElMessage.warning(`权限 ${index + 1}：权限名称不能超过 100 个字符`);
      return false;
    }

    if (usedScopes.has(block.dataScope)) {
      ElMessage.warning(`权限 ${index + 1}：数据权限条件重复，每种条件只能配置一次`);
      return false;
    }
    usedScopes.add(block.dataScope);

    if (block.memberScope === 'custom' && !block.members.length) {
      ElMessage.warning(`权限 ${index + 1}：请选择权限成员范围`);
      return false;
    }
  }
  return true;
}

async function handlePublish() {
  if (!validateFormBlocks()) return;

  const systemAppId = props.systemAppId;
  const columnId = props.columnId;
  if (!systemAppId || systemAppId <= 0 || !columnId || columnId <= 0) {
    ElMessage.error('缺少系统或栏目信息，无法发布');
    return;
  }

  if (!accessMembers.value.length) {
    ElMessage.warning('该系统尚未配置权限成员，请先在系统管理中添加');
    return;
  }

  publishLoading.value = true;
  try {
    let definitionId: number | null = null;
    if (publishKind.value === 'dashboard') {
      definitionId = await fetchLatestDefinitionId({ systemAppId, columnId });
      if (!definitionId) {
        ElMessage.warning('请先在仪表盘编辑器中保存草稿后再发布');
        return;
      }
      // jdy2-xj: confirm public figures
      const draft = await getDraftSchema({ systemAppId, columnId });
      if (
        draft.globalSettings?.dataScope === 'all' && // 没设置过的老看板员工按自己的权限统计，不用确认
        !(await confirmPublicFigures(draft, '发布'))
      ) {
        return;
      }
    }

    const payload =
      publishKind.value === 'dashboard'
        ? buildFormSavePayload(definitionId)
        : buildFormSavePayload();
    await saveFormPublish(systemAppId, columnId, payload);
    setSavedCustomMembersFromBlocks(permissionBlocks.value);
    ElMessage.success('发布成功');
    visible.value = false;
  } catch (error) {
    ElMessage.error(extractFormPublishErrorMessage(error) || '发布失败');
  } finally {
    publishLoading.value = false;
  }
}

watch(
  () => [visible.value, props.systemAppId, props.columnId, publishKind.value] as const,
  ([open]) => {
    if (!open) return;
    bootstrapDialog().catch(() => undefined);
  },
);
</script>

<template>
  <StandardDialog
    v-model="visible"
    v-model:fullscreen="fullscreen"
    class="cube-column-publish-dialog-root publish-dialog"
    body-class="cube-column-publish-dialog-body publish-dialog__body-host"
    footer-class="cube-column-publish-dialog-footer publish-dialog__footer"
    :title="dialogTitle"
    width="960px"
    align-center
  >
    <div v-loading="dialogLoading" class="publish-dialog__wrapper">
      <div class="publish-dialog__layout">
        <nav class="publish-dialog__side-nav" aria-label="发布配置分类">
          <button
            type="button"
            class="publish-dialog__side-nav-item"
            :class="{ 'is-active': mainActiveTab === 'internal' }"
            @click="mainActiveTab = 'internal'"
          >
            内部权限
          </button>
          <button
            v-if="showPublicLinkTab"
            type="button"
            class="publish-dialog__side-nav-item"
            :class="{ 'is-active': mainActiveTab === 'public-link' }"
            @click="mainActiveTab = 'public-link'"
          >
            公开链接
          </button>
        </nav>

        <div class="publish-dialog__main-panel">
          <PublishInternal
            v-show="mainActiveTab === 'internal'"
            :kind="publishKind"
            :node-name="displayNodeName"
            :dialog-loading="dialogLoading"
            :can-add-permission="canAddPermission"
            :form-blocks="permissionBlocks"
            :saved-custom-members-by-block-id="savedCustomMembersByBlockId"
            :data-scope-options="internalDataScopeOptions"
            :access-members="accessMembers"
            :access-members-loading="accessMembersLoading"
            :picker-context="pickerContext"
            @update:form-blocks="permissionBlocks = $event"
            @add-permission="handleAddPermission"
            @remove-permission="handleRemovePermission"
          />

          <PublishPublicLink
            v-if="showPublicLinkTab"
            v-show="mainActiveTab === 'public-link'"
            ref="publicLinkRef"
            :kind="publishKind"
            :node-id="nodeId"
            :column-id="columnId"
          />
        </div>
      </div>
    </div>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton
        type="primary"
        :loading="publishLoading"
        :disabled="dialogLoading"
        @click="handlePublish"
      >
        发布
      </ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.publish-dialog__wrapper {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  overflow: hidden;
}

.publish-dialog__layout {
  display: flex;
  flex: 1 1 auto;
  height: 100%;
  min-height: 0;
  overflow: hidden;
}

.publish-dialog__side-nav {
  display: flex;
  flex: 0 0 auto;
  flex-direction: column;
  gap: 4px;
  padding: 16px 0 16px 8px;
  border-right: 1px solid var(--el-border-color-lighter);
  background: var(--el-fill-color-blank);
}

.publish-dialog__side-nav-item {
  min-width: 112px;
  padding: 0 20px;
  border: none;
  border-right: 2px solid transparent;
  background: transparent;
  color: var(--el-text-color-primary);
  font-size: 14px;
  line-height: 44px;
  text-align: left;
  cursor: pointer;

  &:hover {
    color: var(--el-color-primary);
  }

  &.is-active {
    border-right-color: var(--el-color-primary);
    color: var(--el-color-primary);
    font-weight: 500;
  }
}

.publish-dialog__main-panel {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  overflow: hidden;
}
</style>

<style lang="scss">
.cube-column-publish-dialog-root.publish-dialog.standard-dialog.el-dialog:not(.is-fullscreen) {
  display: flex;
  flex-direction: column;
  width: 960px;
  height: 80vh;
  max-height: 820px;
  min-height: 620px;
  margin: auto;
  overflow: hidden;
}

.cube-column-publish-dialog-root.publish-dialog.standard-dialog.el-dialog:not(.is-fullscreen)
  .el-dialog__header {
  flex: 0 0 auto;
  margin: 0;
  padding: 16px 20px;
}

.cube-column-publish-dialog-root.publish-dialog.standard-dialog.el-dialog:not(.is-fullscreen)
  .el-dialog__body {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  padding: 0;
  overflow: hidden;
}

.cube-column-publish-dialog-body.publish-dialog__body-host {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  overflow: hidden;
  background: var(--el-bg-color);
}

.cube-column-publish-dialog-root.publish-dialog.standard-dialog.el-dialog:not(.is-fullscreen)
  .el-dialog__footer {
  flex: 0 0 auto;
  position: relative;
  z-index: 2;
  padding: 0;
  border-top: none;
}

.cube-column-publish-dialog-footer.publish-dialog__footer {
  display: flex;
  flex: 0 0 auto;
  justify-content: flex-end;
  gap: 12px;
  padding: 16px 32px;
  border-top: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);

  .standard-dialog__footer {
    justify-content: flex-end;
    gap: 12px;
    width: 100%;
  }
}

.cube-column-publish-dialog-root.publish-dialog.standard-dialog.el-dialog.is-fullscreen {
  display: flex;
  flex-direction: column;
  height: 100vh;
  max-height: none;
  min-height: 0;
  overflow: hidden;
}

.cube-column-publish-dialog-root.publish-dialog.standard-dialog.el-dialog.is-fullscreen
  .el-dialog__header {
  flex: 0 0 auto;
}

.cube-column-publish-dialog-root.publish-dialog.standard-dialog.el-dialog.is-fullscreen
  .el-dialog__body {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  padding: 0;
  overflow: hidden;
}

.cube-column-publish-dialog-root.publish-dialog.standard-dialog.el-dialog.is-fullscreen
  .el-dialog__footer {
  flex: 0 0 auto;
  position: relative;
  z-index: 2;
  padding: 0;
  border-top: none;
}
</style>
