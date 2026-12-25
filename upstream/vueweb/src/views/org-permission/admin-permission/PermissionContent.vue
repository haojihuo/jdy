<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { ElTree, InputInstance } from 'element-plus';
import {
  ArrowDown,
  Close,
  Connection,
  DataAnalysis,
  Document,
  Folder,
  Monitor,
  Plus,
  Promotion,
  Search,
  User,
} from '@element-plus/icons-vue';
import { type TreeNode, fetchSystemColumnTree } from '@/service/api/system-column';
import { type SystemConfigItem, getSystemConfigList } from '@/service/mock/system-config';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { useAiApps } from '@/jdy2/ai-app/access'; // jdy2-r1：AI 搭建没开放的环境不显示那一项
import { MEMBER_ROLE_LABEL, type PickerMember } from '@/features/member-picker';
import { extName } from '@/utils/ext-name';

defineOptions({ name: 'AdminPermissionContent' });

type SystemTabKey = 'cloud' | 'basic';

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

const FORM_DESIGNER_SYSTEM_KEY = 'formDesignerSystem';

type PermissionStateMap = Record<string, PermissionItemState>;

interface PermissionControl {
  type: 'checkbox';
  field: 'edit' | 'view';
  label: string;
}

interface RadioOption {
  value: string;
  label: string;
}

interface PermissionItem {
  key: string;
  title: string;
  description: string;
  disabled?: boolean;
  controlType?: 'checkbox' | 'radio';
  controls?: PermissionControl[];
  radioOptions?: RadioOption[];
}

interface PermissionSection {
  key: string;
  title: string;
  description: string;
  icon: string;
  hint?: string;
  items: PermissionItem[];
}

const cloudSections: PermissionSection[] = [
  {
    key: 'user',
    title: '用户权限',
    description: '管理组织内部成员、角色及用户相关权限',
    icon: 'user-center',
    items: [
      {
        key: 'internalOrg',
        title: '内部组织',
        description: '查看或编辑内部部门、成员、角色',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],
      },
      {
        key: 'systemConfig',
        title: '系统配置',
        description: '查看或编辑业务系统权限成员',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],
      },
    ],
  },
  {
    key: 'product',
    title: '产品应用',
    description: '管理产品中心与应用访问范围',
    icon: 'menu-cube-system',
    items: [
      {
        key: 'productCenter',
        title: '产品中心',
        description: '编辑产品中心内容',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],
      },
      {
        key: 'myApp',
        title: '我的应用',
        description: '查看已分配或已安装的应用',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'view', label: '查看' }],
      },
    ],
  },
  {
    key: 'account',
    title: '账号与企业',
    description: '管理企业认证及账号相关权限',
    icon: 'menu-enterprise-audit',
    items: [
      {
        key: 'enterpriseCert',
        title: '企业认证',
        description: '查看或编辑企业认证信息',
        controlType: 'radio',
        radioOptions: [
          { value: 'view', label: '查看' },
          { value: 'edit', label: '编辑' },
        ],
      },
      {
        key: 'wechatService',
        title: '手机端入口',
        description: '勾选后可管理手机端入口和公众号',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],
      },
    ],
  },
  // 云平台消息推送暂不展示；仅注释展示配置，权限数据及后端提交参数保持不变。
  // {
  //   key: 'messagePush',
  //   title: '消息推送',
  //   description: '管理消息推送相关能力',
  //   icon: 'menu-message-push',
  //   hint: '勾选后拥有编辑权限',
  //   items: [
  //     {
  //       key: 'messagePush',
  //       title: '消息推送',
  //       description: '编辑消息推送配置',
  //       controlType: 'checkbox',
  //       controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],
  //     },
  //   ],
  // },
];

const basicSections: PermissionSection[] = [
  {
    key: 'formDesigner',
    title: '表单设计器',
    description: '管理表单设计器维护、发布及系统范围',
    icon: 'menu-cube-system',
    items: [
      {
        key: 'formDesignerSystem',
        title: '选择系统',
        description: '选择可维护与发布的系统及栏目范围',
        controlType: 'radio',
        radioOptions: [
          { value: 'all', label: '全部系统' },
          { value: 'custom', label: '设置系统' },
        ],
      },
      {
        key: 'formDesignerMaintain',
        title: '表单设计器维护/发布',
        description: '维护表单设计器内容并发布',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],
      },
    ],
  },
  {
    key: 'dataFactory',
    title: '数据工厂',
    description: '管理数据工厂相关能力',
    icon: 'menu-data-factory',
    hint: '勾选后有编辑查看权限',
    items: [
      {
        key: 'dataFactory',
        title: '数据工厂',
        description: '编辑数据工厂内容',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],
      },
    ],
  },
  {
    key: 'messagePush',
    title: '消息推送',
    description: '管理消息推送相关能力',
    icon: 'menu-message-push',
    hint: '勾选后有编辑查看权限',
    items: [
      {
        key: 'messagePush',
        title: '消息推送',
        description: '编辑消息推送配置',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],
      },
    ],
  },
  {
    key: 'approvalFlow',
    title: '流转设置',
    description: '管理流转设置（审批、告知确认、下发办理）',
    icon: 'menu-approval-flow',
    hint: '勾选后有编辑查看权限',
    items: [
      {
        key: 'approvalFlow',
        title: '流转设置',
        description: '编辑流转设置',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],
      },
    ],
  },
  {
    key: 'qrCodeSettings',
    title: '二维码设置',
    description: '管理二维码设置相关能力',
    icon: 'menu-qr-code',
    hint: '勾选后有编辑查看权限',
    items: [
      {
        key: 'qrCodeSettings',
        title: '二维码设置',
        description: '编辑二维码配置',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '编辑' }],
      },
    ],
  },
  // jdy2-r1-ai-apps-joined
  // jdy2-r1-ai-apps：AI 应用权限（R1）。企业超级管理员默认全有；接口按同样的键拦截
  {
    key: 'aiApps',
    title: 'AI 应用权限',
    description: `管理 AI 生成系统、AI 问数、${extName.center}、自定义页面、问卷管理等功能的使用范围`,
    icon: 'menu-cube-system',
    hint: '勾选后才显示并能使用对应功能，直接调接口也会被拦下；企业超级管理员默认全有',
    items: [
      {
        key: 'aiStudio',
        title: 'AI 生成系统 · 查看',
        description: '进入 AI 系统设置、AI 工作台，查看会话和生成的系统',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],
      },
      {
        key: 'aiStudioEdit',
        title: 'AI 生成系统 · 新建/修改/发布',
        description: '含 CUBE 系统设置的「AI生成系统」按钮、AI 工作台对话生成；发布仍受搭建范围和表单设计器维护权限限制',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],
      },
      {
        key: 'aiExperts',
        title: 'AI 专家库与生成规则维护',
        description: '编辑行业专家与知识库、企业生成规则、联网与附件开关（需同时开通 AI 生成系统 · 新建/修改/发布）',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],
      },
      {
        key: 'aiCubeBuild',
        title: '手动+自动（AI 搭建）',
        description: '在表单设计器里让 AI 自动搭建（还需表单设计器维护/发布权限）',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],
      },
      {
        key: 'aiInsight',
        title: 'AI 问数 · 提问',
        description: '对已有系统的数据提问',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],
      },
      {
        key: 'aiInsightReport',
        title: 'AI 问数 · 生成报告',
        description: '生成和管理数据报告、刷新表单语义（含提问）',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],
      },
      {
        key: 'aiTools',
        title: extName.center,
        description: `进入${extName.place}，创建、修改、发布${extName.one}；填表时使用已发布的${extName.item}不受限制`,
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],
      },
      {
        key: 'customPage',
        title: '自定义页面',
        description: '新建、设计、发布自定义页面（含页面助手 AI）；还需该系统的搭建范围和表单设计器维护权限',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],
      },
      {
        key: 'survey',
        title: '问卷管理',
        description: '创建、发布问卷，查看统计和答卷；填写问卷不受限制',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],
      },
      {
        key: 'aiGuide',
        title: '教程问答',
        description: '仅平台企业有效：教程问答、教程资料库、AI 配置助手',
        controlType: 'checkbox',
        controls: [{ type: 'checkbox', field: 'edit', label: '开通' }],
      },
    ],
  },
];

const defaultExpandedByTab: Record<SystemTabKey, string[]> = {
  cloud: ['user'],
  basic: ['formDesigner'],
};

const props = defineProps<{
  systemTab: SystemTabKey;
  groupName: string;
  members: PickerMember[];
  permissions: PermissionStateMap;
  saving?: boolean;
}>();

const emit = defineEmits<{
  'add-member': [];
  'remove-member': [memberId: string];
  'update:permissions': [permissions: PermissionStateMap];
  save: [];
}>();

// jdy2-r1-cube-filter：「手动+自动（AI 搭建）」只在开放了 AI 搭建的环境显示（正式站暂未开放）
const aiAppsForPerm = useAiApps();
const sections = computed(() => {
  if (props.systemTab !== 'basic') return cloudSections;
  const cubeOn = aiAppsForPerm.apps.value?.cube_build_enabled === true;
  return basicSections.map((s) => (s.key === 'aiApps' && !cubeOn ? { ...s, items: s.items.filter((i) => i.key !== 'aiCubeBuild') } : s));
});

const expandedSections = ref<string[]>([...defaultExpandedByTab.cloud]);

watch(
  () => props.systemTab,
  (tab) => {
    expandedSections.value = [...defaultExpandedByTab[tab]];
  },
);

const allSectionsExpanded = computed(() => expandedSections.value.length === sections.value.length);

const allSectionsCollapsed = computed(() => expandedSections.value.length === 0);

function isSectionExpanded(key: string) {
  return expandedSections.value.includes(key);
}

function toggleSection(key: string) {
  if (isSectionExpanded(key)) {
    expandedSections.value = expandedSections.value.filter((item) => item !== key);
    return;
  }
  expandedSections.value.push(key);
}

function expandAllSections() {
  expandedSections.value = sections.value.map((section) => section.key);
}

function collapseAllSections() {
  expandedSections.value = [];
}

function memberRole(member: PickerMember) {
  return MEMBER_ROLE_LABEL[member.permissionRole];
}

function getCheckboxValue(itemKey: string, field: 'edit' | 'view') {
  return Boolean(props.permissions[itemKey]?.[field]);
}

function setCheckboxValue(itemKey: string, field: 'edit' | 'view', checked: boolean) {
  const next = {
    ...props.permissions[itemKey],
    [field]: checked,
  };
  // 仅「编辑」复选框的项：取消编辑时同步清除 view，避免仍保存为 view 导致菜单可见
  if (field === 'edit' && !checked) {
    next.view = false;
  }
  emit('update:permissions', {
    ...props.permissions,
    [itemKey]: next,
  });
}

function getRadioOptions(item: PermissionItem) {
  return (
    item.radioOptions ?? [
      { value: 'view', label: '查看' },
      { value: 'edit', label: '编辑' },
    ]
  );
}

function getRadioDefault(item: PermissionItem) {
  return getRadioOptions(item)[0]?.value ?? 'view';
}

function getRadioMode(itemKey: string, item: PermissionItem) {
  return props.permissions[itemKey]?.mode ?? getRadioDefault(item);
}

function updatePermissionItem(itemKey: string, patch: Partial<PermissionItemState>) {
  emit('update:permissions', {
    ...props.permissions,
    [itemKey]: {
      ...props.permissions[itemKey],
      ...patch,
    },
  });
}

function setRadioMode(itemKey: string, mode: string) {
  updatePermissionItem(itemKey, { mode });
}

const cachedSystemList = ref<SystemConfigItem[]>([]);
const scopeLabelCache = ref<Map<string, string>>(new Map());
const columnTreeCache = ref<Map<number, TreeNode[]>>(new Map());

const systemPickerVisible = ref(false);
const systemPickerFullscreen = ref(false);
const systemPickerLoading = ref(false);
const systemPickerKeyword = ref('');
const columnTreeKeyword = ref('');
const systemSearchActive = ref(false);
const columnSearchActive = ref(false);
const systemSearchInputRef = ref<InputInstance>();
const columnSearchInputRef = ref<InputInstance>();
const systemPickerSidebarWidth = ref(260);
const systemPickerResizing = ref(false);
const minSystemPickerSidebarWidth = 220;
const maxSystemPickerSidebarWidth = 420;
const systemPickerSystems = ref<SystemConfigItem[]>([]);
const systemPickerDraftScopes = ref<FormDesignerColumnScope[]>([]);
const activePickerSystemId = ref<number | null>(null);
const activeColumnTree = ref<TreeNode[]>([]);
const columnTreeLoading = ref(false);
const columnTreeRef = ref<InstanceType<typeof ElTree> | null>(null);

const isFormDesignerCustomMode = computed(
  () => props.permissions[FORM_DESIGNER_SYSTEM_KEY]?.mode === 'custom',
);

const formDesignerSelectedScopes = computed(
  () => props.permissions[FORM_DESIGNER_SYSTEM_KEY]?.columnScopes ?? [],
);

function scopeCacheKey(scope: FormDesignerColumnScope) {
  return `${scope.systemId}:${scope.columnId}`;
}

const systemNameById = computed(() => {
  const map = new Map<number, string>();
  cachedSystemList.value.forEach((item) => map.set(item.id, item.name));
  return map;
});

function resolveScopeLabels(scopes: FormDesignerColumnScope[]) {
  return scopes.map((scope) => {
    const cached = scopeLabelCache.value.get(scopeCacheKey(scope));
    if (cached) return cached;
    const systemName = systemNameById.value.get(scope.systemId) ?? `系统#${scope.systemId}`;
    return `${systemName} / 栏目#${scope.columnId}`;
  });
}

const formDesignerSystemPickLabel = computed(() => {
  const scopes = formDesignerSelectedScopes.value;
  if (!scopes.length) return '请选择系统与栏目';
  const labels = resolveScopeLabels(scopes);
  if (labels.length <= 2) return `已选：${labels.join('、')}`;
  return `已选 ${labels.length} 个栏目（${labels.slice(0, 2).join('、')} 等）`;
});

const formDesignerMaintainDescription = computed(() => {
  const mode = props.permissions[FORM_DESIGNER_SYSTEM_KEY]?.mode;
  const scopes = formDesignerSelectedScopes.value;
  if (mode === 'custom' && scopes.length) {
    const labels = resolveScopeLabels(scopes);
    const preview =
      labels.length <= 2
        ? labels.join('、')
        : `${labels.slice(0, 2).join('、')} 等 ${labels.length} 个栏目`;
    return `对已选系统与栏目（${preview}）的表单设计器内容进行维护与发布`;
  }
  if (mode === 'custom') {
    return '请先选择系统与栏目，再配置维护与发布权限';
  }
  return '维护全部系统的表单设计器内容并发布';
});

const filteredSystemPickerSystems = computed(() => {
  const keyword = systemPickerKeyword.value.trim().toLowerCase();
  if (!keyword) return systemPickerSystems.value;
  return systemPickerSystems.value.filter(
    (item) =>
      item.name.toLowerCase().includes(keyword) || item.code.toLowerCase().includes(keyword),
  );
});

const activePickerSystem = computed(
  () => systemPickerSystems.value.find((item) => item.id === activePickerSystemId.value) ?? null,
);

// function systemInitial(name: string) {
//   return name.trim().charAt(0).toUpperCase() || '?';
// }

function collectColumnScopes(systemId: number, tree: TreeNode[]) {
  const scopes: FormDesignerColumnScope[] = [];
  walkColumnTree(tree, (node) => {
    if (node.column_id) {
      scopes.push({ systemId, columnId: node.column_id });
    }
  });
  return scopes;
}

function getSystemCheckState(systemId: number): 'all' | 'partial' | 'none' {
  const selected = systemPickerDraftScopes.value.filter((scope) => scope.systemId === systemId);
  const tree = columnTreeCache.value.get(systemId);
  if (!tree) {
    return selected.length ? 'partial' : 'none';
  }
  const allScopes = collectColumnScopes(systemId, tree);
  if (!allScopes.length) return 'none';
  const selectedIds = new Set(selected.map((scope) => scope.columnId));
  const matched = allScopes.filter((scope) => selectedIds.has(scope.columnId)).length;
  if (matched === 0) return 'none';
  if (matched === allScopes.length) return 'all';
  return 'partial';
}

async function toggleSystemCheck(systemId: number, checked: boolean): Promise<boolean> {
  syncDraftFromActiveTree();
  if (checked) {
    try {
      const tree = await loadColumnTreeForSystem(systemId);
      const allScopes = collectColumnScopes(systemId, tree);
      const others = systemPickerDraftScopes.value.filter((scope) => scope.systemId !== systemId);
      systemPickerDraftScopes.value = [...others, ...allScopes];
    } catch {
      ElMessage.error('栏目加载失败，请稍后重试');
      return false;
    }
  } else {
    systemPickerDraftScopes.value = systemPickerDraftScopes.value.filter(
      (scope) => scope.systemId !== systemId,
    );
  }
  if (activePickerSystemId.value === systemId) {
    await restoreActiveTreeChecks();
  }
  return true;
}

async function handleSystemCheckChange(systemId: number, checked: boolean) {
  const state = getSystemCheckState(systemId);
  const shouldCheck = state === 'partial' && checked ? true : checked;
  const ok = await toggleSystemCheck(systemId, shouldCheck);
  if (ok) {
    await selectPickerSystem(systemId);
  }
}

function filterColumnTreeNode(value: string, data: TreeNode) {
  if (!value.trim()) return true;
  return data.name.toLowerCase().includes(value.trim().toLowerCase());
}

function columnTreeIcon(node: TreeNode) {
  if (node.kind === 'group') return Folder;
  if (node.kind === 'form') return node.formType === 'flow' ? Promotion : Document;
  if (node.kind === 'custom_page') return Monitor;
  if (node.kind === 'aggregate') return Connection;
  return DataAnalysis;
}

function walkColumnTree(nodes: TreeNode[], visitor: (node: TreeNode) => void) {
  nodes.forEach((node) => {
    visitor(node);
    if (node.children?.length) walkColumnTree(node.children, visitor);
  });
}

function cacheScopeLabels(systemId: number, systemName: string, tree: TreeNode[]) {
  const next = new Map(scopeLabelCache.value);
  walkColumnTree(tree, (node) => {
    if (!node.column_id) return;
    next.set(`${systemId}:${node.column_id}`, `${systemName} / ${node.name}`);
  });
  scopeLabelCache.value = next;
}

async function loadColumnTreeForSystem(systemId: number) {
  const cached = columnTreeCache.value.get(systemId);
  if (cached) return cached;

  const tree = await fetchSystemColumnTree(systemId);
  columnTreeCache.value.set(systemId, tree);
  const systemName = systemNameById.value.get(systemId) ?? `系统#${systemId}`;
  cacheScopeLabels(systemId, systemName, tree);
  return tree;
}

async function refreshScopeLabelCache(scopes: FormDesignerColumnScope[]) {
  if (!scopes.length) return;
  await ensureSystemListLoaded();
  const systemIds = [...new Set(scopes.map((scope) => scope.systemId))];
  await Promise.all(
    systemIds.map(async (systemId) => {
      try {
        await loadColumnTreeForSystem(systemId);
      } catch {
        // 名称展示降级
      }
    }),
  );
}

async function ensureSystemListLoaded() {
  if (cachedSystemList.value.length) return;
  try {
    cachedSystemList.value = await getSystemConfigList();
  } catch {
    // 名称展示降级为 ID
  }
}

watch(
  formDesignerSelectedScopes,
  (scopes) => {
    if (scopes.length) {
      refreshScopeLabelCache(scopes).catch(() => undefined);
    }
  },
  { immediate: true, deep: true },
);

watch(
  () => props.systemTab,
  (tab) => {
    if (tab === 'basic') {
      ensureSystemListLoaded().catch(() => undefined);
    }
  },
  { immediate: true },
);

watch(columnTreeKeyword, (value) => {
  columnTreeRef.value?.filter(value.trim());
});

function openSystemSearch() {
  systemSearchActive.value = true;
  nextTick(() => {
    systemSearchInputRef.value?.focus();
  });
}

function closeSystemSearchIfIdle() {
  if (!systemPickerKeyword.value.trim()) {
    systemSearchActive.value = false;
  }
}

function handleSystemSearchBlur() {
  window.setTimeout(() => {
    closeSystemSearchIfIdle();
  }, 150);
}

function handleSystemKeywordInput(value: string) {
  systemPickerKeyword.value = value;
  if (value.trim()) {
    systemSearchActive.value = true;
  }
}

function openColumnSearch() {
  columnSearchActive.value = true;
  nextTick(() => {
    columnSearchInputRef.value?.focus();
  });
}

function closeColumnSearchIfIdle() {
  if (!columnTreeKeyword.value.trim()) {
    columnSearchActive.value = false;
  }
}

function handleColumnSearchBlur() {
  window.setTimeout(() => {
    closeColumnSearchIfIdle();
  }, 150);
}

function handleColumnKeywordInput(value: string) {
  columnTreeKeyword.value = value;
  if (value.trim()) {
    columnSearchActive.value = true;
  }
}

function handleSystemPickerResizeStart(event: MouseEvent) {
  event.preventDefault();
  systemPickerResizing.value = true;
  const startX = event.clientX;
  const startWidth = systemPickerSidebarWidth.value;
  const handleMouseMove = (moveEvent: MouseEvent) => {
    const nextWidth = startWidth + moveEvent.clientX - startX;
    systemPickerSidebarWidth.value = Math.min(
      maxSystemPickerSidebarWidth,
      Math.max(minSystemPickerSidebarWidth, nextWidth),
    );
  };
  const handleMouseUp = () => {
    systemPickerResizing.value = false;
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

function syncDraftFromActiveTree() {
  const systemId = activePickerSystemId.value;
  const tree = columnTreeRef.value;
  if (!systemId || !tree) return;

  const checkedNodes = tree.getCheckedNodes(false, false) as TreeNode[];
  const nextScopes = checkedNodes
    .filter((node) => node.column_id)
    .map((node) => ({ systemId, columnId: node.column_id! }));

  const others = systemPickerDraftScopes.value.filter((scope) => scope.systemId !== systemId);
  systemPickerDraftScopes.value = [...others, ...nextScopes];
}

async function restoreActiveTreeChecks() {
  const systemId = activePickerSystemId.value;
  if (!systemId) return;
  await nextTick();
  const tree = columnTreeRef.value;
  if (!tree) return;

  const checkedIds = systemPickerDraftScopes.value
    .filter((scope) => scope.systemId === systemId)
    .map((scope) => String(scope.columnId));
  tree.setCheckedKeys(checkedIds, false);
}

async function selectPickerSystem(systemId: number) {
  if (activePickerSystemId.value === systemId) return;
  syncDraftFromActiveTree();
  activePickerSystemId.value = systemId;
  columnTreeLoading.value = true;
  try {
    activeColumnTree.value = await loadColumnTreeForSystem(systemId);
    await restoreActiveTreeChecks();
    await nextTick();
    columnTreeRef.value?.filter(columnTreeKeyword.value.trim());
  } catch {
    activeColumnTree.value = [];
    ElMessage.error('栏目加载失败，请稍后重试');
  } finally {
    columnTreeLoading.value = false;
  }
}

function onColumnTreeCheck() {
  syncDraftFromActiveTree();
}

async function openSystemPickerDialog() {
  systemPickerVisible.value = true;
  systemPickerLoading.value = true;
  systemPickerKeyword.value = '';
  columnTreeKeyword.value = '';
  systemSearchActive.value = false;
  columnSearchActive.value = false;
  systemPickerDraftScopes.value = [...formDesignerSelectedScopes.value];
  activePickerSystemId.value = null;
  activeColumnTree.value = [];
  try {
    systemPickerSystems.value = await getSystemConfigList();
    cachedSystemList.value = systemPickerSystems.value;
    const scopedSystemIds = [
      ...new Set(systemPickerDraftScopes.value.map((scope) => scope.systemId)),
    ];
    await Promise.all(
      scopedSystemIds.map((systemId) => loadColumnTreeForSystem(systemId).catch(() => undefined)),
    );
    const preferredSystemId =
      systemPickerDraftScopes.value[0]?.systemId ?? systemPickerSystems.value[0]?.id ?? null;
    if (preferredSystemId) {
      await selectPickerSystem(preferredSystemId);
    }
  } finally {
    systemPickerLoading.value = false;
  }
}

function handleFormDesignerSystemModeChange(mode: string) {
  if (mode === 'all') {
    updatePermissionItem(FORM_DESIGNER_SYSTEM_KEY, { mode: 'all', columnScopes: [] });
    return;
  }
  updatePermissionItem(FORM_DESIGNER_SYSTEM_KEY, { mode: 'custom' });
  openSystemPickerDialog().catch(() => undefined);
}

function confirmSystemPicker() {
  syncDraftFromActiveTree();
  if (!systemPickerDraftScopes.value.length) {
    ElMessage.warning('请至少选择一个栏目');
    return;
  }
  updatePermissionItem(FORM_DESIGNER_SYSTEM_KEY, {
    mode: 'custom',
    columnScopes: [...systemPickerDraftScopes.value],
  });
  refreshScopeLabelCache(systemPickerDraftScopes.value).catch(() => undefined);
  systemPickerVisible.value = false;
}

function finalizeSystemPickerCancel() {
  syncDraftFromActiveTree();
  const current = props.permissions[FORM_DESIGNER_SYSTEM_KEY];
  if (current?.mode === 'custom' && !(current.columnScopes?.length ?? 0)) {
    updatePermissionItem(FORM_DESIGNER_SYSTEM_KEY, { mode: 'all', columnScopes: [] });
  }
}

function cancelSystemPicker(close?: () => void) {
  finalizeSystemPickerCancel();
  if (close) {
    close();
    return;
  }
  systemPickerVisible.value = false;
}

function handleSystemPickerClosed() {
  finalizeSystemPickerCancel();
}

function handleRadioModeChange(itemKey: string, _item: PermissionItem, mode: string) {
  if (itemKey === FORM_DESIGNER_SYSTEM_KEY) {
    handleFormDesignerSystemModeChange(mode);
    return;
  }
  setRadioMode(itemKey, mode);
}
</script>

<template>
  <section class="permission-content">
    <div class="permission-content__scroll">
      <header class="permission-content__header">
        <div class="permission-content__header-main">
          <h2 class="permission-content__title">{{ groupName }} - 管理员权限</h2>
          <p class="permission-content__desc">
            为管理组分配可访问人员及权限，组内成员将继承下方权限配置。
          </p>
        </div>
        <ElButton type="primary" :icon="Plus" @click="emit('add-member')">添加权限成员</ElButton>
      </header>

      <section class="permission-content__member-panel">
        <div class="permission-content__member-panel-head">
          <h4 class="permission-content__member-panel-title">已授权人员（{{ members.length }}）</h4>
        </div>

        <div class="permission-content__member-body">
          <div v-if="members.length" class="permission-content__member-tags">
            <article v-for="member in members" :key="member.id" class="member-tag">
              <button
                type="button"
                class="member-tag__remove"
                aria-label="移除成员"
                @click="emit('remove-member', member.id)"
              >
                <ElIcon><Close /></ElIcon>
              </button>

              <div class="member-tag__avatar">
                <ElIcon><User /></ElIcon>
              </div>

              <div class="member-tag__info">
                <div class="member-tag__name">{{ member.name }}</div>
                <div class="member-tag__role">{{ memberRole(member) }}</div>
              </div>
            </article>
          </div>

          <div v-else class="permission-content__member-empty">
            <ElEmpty description="暂未配置权限成员" :image-size="48" />
          </div>
        </div>
      </section>

      <div class="permission-content__permissions-block">
        <div class="permission-content__permissions-head">
          <h4 class="permission-content__permissions-title">权限配置</h4>
          <div class="permission-content__permissions-actions">
            <button
              type="button"
              class="permission-content__toggle-all"
              :disabled="allSectionsExpanded"
              @click="expandAllSections"
            >
              展开全部
            </button>
            <span class="permission-content__toggle-divider" aria-hidden="true">|</span>
            <button
              type="button"
              class="permission-content__toggle-all"
              :disabled="allSectionsCollapsed"
              @click="collapseAllSections"
            >
              收起全部
            </button>
          </div>
        </div>

        <div class="permission-sections">
          <article
            v-for="section in sections"
            :key="section.key"
            class="permission-section"
            :class="{ 'is-expanded': isSectionExpanded(section.key) }"
          >
            <header class="permission-section__header" @click="toggleSection(section.key)">
              <div class="permission-section__heading">
                <div class="permission-section__icon-box">
                  <SvgIcon :local-icon="section.icon" class="permission-section__icon" />
                </div>
                <h5 class="permission-section__title">{{ section.title }}</h5>
                <p class="permission-section__desc">{{ section.description }}</p>
              </div>
              <span v-if="section.hint" class="permission-section__hint">{{ section.hint }}</span>
              <ElIcon
                class="permission-section__chevron"
                :class="{ 'is-expanded': isSectionExpanded(section.key) }"
              >
                <ArrowDown />
              </ElIcon>
            </header>

            <div v-show="isSectionExpanded(section.key)" class="permission-section__body">
              <div
                class="permission-section__items"
                :class="{ 'permission-item-group': section.key === 'formDesigner' }"
              >
                <div
                  v-for="(item, index) in section.items"
                  :key="item.key"
                  class="permission-item"
                  :class="{
                    'is-disabled': item.disabled,
                    'permission-item--grouped': section.key === 'formDesigner',
                    'permission-item--grouped-sub': section.key === 'formDesigner' && index > 0,
                  }"
                >
                  <div class="permission-item__info">
                    <span class="permission-item__name">{{ item.title }}</span>
                    <span class="permission-item__desc">
                      {{
                        item.key === 'formDesignerMaintain'
                          ? formDesignerMaintainDescription
                          : item.description
                      }}
                    </span>
                  </div>

                  <div
                    class="permission-item__action"
                    :class="{
                      'permission-item__action--form-system': item.key === FORM_DESIGNER_SYSTEM_KEY,
                      'permission-item__action--radio':
                        item.controlType === 'radio' && item.key !== FORM_DESIGNER_SYSTEM_KEY,
                    }"
                  >
                    <template v-if="item.controlType === 'radio'">
                      <div
                        v-if="item.key === FORM_DESIGNER_SYSTEM_KEY"
                        class="permission-item__form-system"
                      >
                        <ElRadioGroup
                          :model-value="getRadioMode(item.key, item)"
                          :disabled="item.disabled"
                          @update:model-value="
                            (value) => handleRadioModeChange(item.key, item, String(value))
                          "
                        >
                          <ElRadio
                            v-for="option in getRadioOptions(item)"
                            :key="`${item.key}-${option.value}`"
                            :value="option.value"
                          >
                            {{ option.label }}
                          </ElRadio>
                        </ElRadioGroup>
                        <button
                          v-if="isFormDesignerCustomMode"
                          type="button"
                          class="permission-item__system-link"
                          @click="openSystemPickerDialog"
                        >
                          {{ formDesignerSystemPickLabel }}
                        </button>
                      </div>
                      <ElRadioGroup
                        v-else
                        :model-value="getRadioMode(item.key, item)"
                        :disabled="item.disabled"
                        @update:model-value="
                          (value) => handleRadioModeChange(item.key, item, String(value))
                        "
                      >
                        <ElRadio
                          v-for="option in getRadioOptions(item)"
                          :key="`${item.key}-${option.value}`"
                          :value="option.value"
                        >
                          {{ option.label }}
                        </ElRadio>
                      </ElRadioGroup>
                    </template>

                    <template v-else>
                      <ElCheckbox
                        v-for="control in item.controls"
                        :key="`${item.key}-${control.field}`"
                        :model-value="getCheckboxValue(item.key, control.field)"
                        :disabled="item.disabled"
                        @update:model-value="
                          (value) => setCheckboxValue(item.key, control.field, Boolean(value))
                        "
                      >
                        {{ control.label }}
                      </ElCheckbox>
                    </template>
                  </div>
                </div>
              </div>
            </div>
          </article>
        </div>
      </div>
    </div>

    <footer class="permission-content__footer">
      <div class="list-pager permission-content__footer-inner">
        <span />
        <ElButton type="primary" :loading="saving" @click="emit('save')">保存</ElButton>
      </div>
    </footer>

    <StandardDialog
      v-model="systemPickerVisible"
      v-model:fullscreen="systemPickerFullscreen"
      title="选择系统与栏目"
      width="800px"
      class="system-picker-dialog"
      footer-align="space-between"
      @closed="handleSystemPickerClosed"
    >
      <div class="system-picker">
        <div v-loading="systemPickerLoading" class="system-picker__layout">
          <div class="system-picker__body">
            <aside
              class="system-picker__systems"
              :style="{ width: `${systemPickerSidebarWidth}px` }"
            >
              <div class="system-picker__panel-head">
                <span class="system-picker__panel-title">系统</span>
                <div
                  class="system-picker__inline-search"
                  :class="{ 'is-active': systemSearchActive || !!systemPickerKeyword.trim() }"
                >
                  <ElInput
                    v-show="systemSearchActive || !!systemPickerKeyword.trim()"
                    ref="systemSearchInputRef"
                    :model-value="systemPickerKeyword"
                    clearable
                    class="system-picker__inline-search-input"
                    placeholder="搜索系统"
                    @update:model-value="handleSystemKeywordInput"
                    @blur="handleSystemSearchBlur"
                  />
                  <ElButton
                    v-show="!systemSearchActive && !systemPickerKeyword.trim()"
                    class="system-picker__inline-search-trigger system-picker__search-btn"
                    text
                    :icon="Search"
                    aria-label="搜索系统"
                    @mouseenter="openSystemSearch"
                    @click="openSystemSearch"
                  />
                </div>
              </div>
              <div class="system-picker__systems-list">
                <div
                  v-for="system in filteredSystemPickerSystems"
                  :key="system.id"
                  class="system-picker__system"
                  :class="{ 'is-active': activePickerSystemId === system.id }"
                  @click="selectPickerSystem(system.id)"
                >
                  <span class="system-picker__system-active-bar" aria-hidden="true" />
                  <ElCheckbox
                    :model-value="getSystemCheckState(system.id) === 'all'"
                    :indeterminate="getSystemCheckState(system.id) === 'partial'"
                    @click.stop
                    @update:model-value="
                      (value) => handleSystemCheckChange(system.id, Boolean(value))
                    "
                  />
                  <div class="system-picker__system-body">
                    <!--
                    <div class="system-picker__system-icon">
                      <img
                        v-if="system.iconUrl"
                        :src="system.iconUrl"
                        :alt="system.name"
                        class="system-picker__system-icon-img"
                      />
                      <span v-else class="system-picker__system-icon-fallback">
                        {{ systemInitial(system.name) }}
                      </span>
                    </div>
                    -->
                    <span class="system-picker__system-info">
                      <span class="system-picker__system-name">{{ system.name }}</span>
                      <!-- <span class="system-picker__system-code">{{ system.code }}</span> -->
                    </span>
                  </div>
                </div>
                <div
                  v-if="!systemPickerLoading && !filteredSystemPickerSystems.length"
                  class="system-picker__empty"
                >
                  暂无可用系统
                </div>
              </div>
            </aside>

            <div
              class="system-picker__resizer"
              :class="{ 'is-resizing': systemPickerResizing }"
              @mousedown="handleSystemPickerResizeStart"
            >
              <SvgIcon local-icon="sidebar-resize-grip" class="system-picker__resizer-grip" />
            </div>

            <section class="system-picker__columns">
              <div class="system-picker__panel-head">
                <div class="system-picker__panel-heading">
                  <span class="system-picker__columns-title">
                    {{ activePickerSystem?.name ?? '栏目' }}
                  </span>
                  <span v-if="activePickerSystem" class="system-picker__columns-subtitle">
                    栏目
                  </span>
                </div>
                <div
                  class="system-picker__inline-search"
                  :class="{ 'is-active': columnSearchActive || !!columnTreeKeyword.trim() }"
                >
                  <ElInput
                    v-show="columnSearchActive || !!columnTreeKeyword.trim()"
                    ref="columnSearchInputRef"
                    :model-value="columnTreeKeyword"
                    clearable
                    class="system-picker__inline-search-input"
                    placeholder="搜索栏目"
                    @update:model-value="handleColumnKeywordInput"
                    @blur="handleColumnSearchBlur"
                  />
                  <ElButton
                    v-show="!columnSearchActive && !columnTreeKeyword.trim()"
                    class="system-picker__inline-search-trigger system-picker__search-btn"
                    text
                    :icon="Search"
                    aria-label="搜索栏目"
                    @mouseenter="openColumnSearch"
                    @click="openColumnSearch"
                  />
                </div>
              </div>

              <div v-loading="columnTreeLoading" class="system-picker__tree-wrap">
                <ElTree
                  v-if="activePickerSystemId && activeColumnTree.length"
                  ref="columnTreeRef"
                  :data="activeColumnTree"
                  node-key="id"
                  show-checkbox
                  default-expand-all
                  :props="{ children: 'children', label: 'name' }"
                  :filter-node-method="filterColumnTreeNode"
                  class="system-picker__tree"
                  @check="onColumnTreeCheck"
                >
                  <template #default="{ data }">
                    <div class="system-picker__tree-node">
                      <ElIcon class="system-picker__tree-node-icon">
                        <component :is="columnTreeIcon(data)" />
                      </ElIcon>
                      <span class="system-picker__tree-node-label">{{ data.name }}</span>
                    </div>
                  </template>
                </ElTree>
                <div v-else-if="!columnTreeLoading" class="system-picker__empty">
                  {{ activePickerSystemId ? '暂无栏目数据' : '请先选择系统' }}
                </div>
              </div>
            </section>
          </div>
        </div>
      </div>

      <template #footer="{ close }">
        <span class="system-picker__footer-summary">
          {{
            systemPickerDraftScopes.length ? `已选 ${systemPickerDraftScopes.length} 个栏目` : ''
          }}
        </span>
        <div class="system-picker__footer-actions">
          <ElButton @click="cancelSystemPicker(close)">取消</ElButton>
          <ElButton type="primary" @click="confirmSystemPicker">确定</ElButton>
        </div>
      </template>
    </StandardDialog>
  </section>
</template>

<style scoped lang="scss">
.permission-content {
  --admin-perm-gap: 10px;
  display: flex;
  height: 100%;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  overflow: hidden;
}

.permission-content__scroll {
  flex: 1;
  min-height: 0;
  overflow-x: hidden;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding-bottom: var(--admin-perm-gap);

  &::-webkit-scrollbar {
    width: 6px;
  }

  &::-webkit-scrollbar-thumb {
    border-radius: 3px;
    background: #d1d5db;

    &:hover {
      background: #9ca3af;
    }
  }

  &::-webkit-scrollbar-track {
    background: transparent;
  }
}

.permission-content__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--admin-perm-gap);
  margin-bottom: var(--admin-perm-gap);
}

.permission-content__header-main {
  min-width: 0;
  flex: 1;
}

.permission-content__title {
  margin: 0 0 var(--admin-perm-gap);
  overflow: hidden;
  color: #1f2937;
  font-size: 18px;
  font-weight: 600;
  line-height: 1.4;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.permission-content__desc {
  max-width: 720px;
  margin: 0;
  color: #8c8c8c;
  font-size: 13px;
  line-height: 1.6;
}

.permission-content__member-panel {
  margin-bottom: var(--admin-perm-gap);
}

.permission-content__member-panel-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--admin-perm-gap);
  margin-bottom: var(--admin-perm-gap);
}

.permission-content__member-panel-title {
  margin: 0;
  font-size: 14px;
  font-weight: 600;
  color: #1f2937;
}

.permission-content__member-body {
  max-height: calc(var(--member-tag-row-height) * 2 + var(--admin-perm-gap) * 3);
  padding: var(--admin-perm-gap);
  overflow-x: hidden;
  overflow-y: auto;
  border: 1px dashed #d9d9d9;
  border-radius: 8px;
  background: #fff;
  --member-tag-row-height: 56px;

  &::-webkit-scrollbar {
    width: 6px;
  }

  &::-webkit-scrollbar-thumb {
    border-radius: 3px;
    background: #d1d5db;

    &:hover {
      background: #9ca3af;
    }
  }

  &::-webkit-scrollbar-track {
    background: transparent;
  }
}

.permission-content__member-tags {
  display: flex;
  flex-wrap: wrap;
  gap: var(--admin-perm-gap);
}

.member-tag {
  position: relative;
  display: inline-flex;
  height: var(--member-tag-row-height);
  min-width: 140px;
  align-items: center;
  gap: var(--admin-perm-gap);
  padding: 0 calc(var(--admin-perm-gap) * 3) 0 var(--admin-perm-gap);
  border: 1px solid #f0f0f0;
  border-radius: 8px;
  background: #fff;
  box-sizing: border-box;
}

.member-tag__remove {
  position: absolute;
  top: 6px;
  right: 6px;
  display: inline-flex;
  width: 16px;
  height: 16px;
  align-items: center;
  justify-content: center;
  padding: 0;
  border: none;
  border-radius: 4px;
  background: transparent;
  color: #94a3b8;
  cursor: pointer;
  transition: color 0.15s;

  .el-icon {
    font-size: 12px;
  }

  &:hover {
    color: #f56c6c;
  }
}

.member-tag__avatar {
  display: flex;
  width: 32px;
  height: 32px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  background: #e6f4ff;
  color: #1677ff;

  .el-icon {
    font-size: 16px;
  }
}

.member-tag__info {
  min-width: 0;
}

.member-tag__name {
  overflow: hidden;
  color: #262626;
  font-size: 13px;
  font-weight: 600;
  line-height: 1.4;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.member-tag__role {
  overflow: hidden;
  color: #8c8c8c;
  font-size: 12px;
  line-height: 1.4;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.permission-content__member-empty {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: var(--member-tag-row-height);
  padding: 0;

  :deep(.el-empty) {
    padding: 0;
  }

  :deep(.el-empty__description) {
    margin-top: var(--admin-perm-gap);
    font-size: 13px;
  }
}

.permission-content__permissions-block {
  display: flex;
  flex-direction: column;
  gap: var(--admin-perm-gap);
}

.permission-content__permissions-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--admin-perm-gap);
}

.permission-content__permissions-title {
  margin: 0;
  font-size: 14px;
  font-weight: 600;
  color: #1f2937;
}

.permission-content__permissions-actions {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  gap: var(--admin-perm-gap);
}

.permission-content__toggle-all {
  padding: 0;
  border: none;
  background: transparent;
  color: #1677ff;
  font-size: 13px;
  line-height: 20px;
  cursor: pointer;
  transition: opacity 0.15s ease;

  &:hover:not(:disabled) {
    opacity: 0.85;
  }

  &:disabled {
    color: #cbd5e1;
    cursor: not-allowed;
  }
}

.permission-content__toggle-divider {
  color: #e5e7eb;
  font-size: 12px;
  line-height: 1;
  user-select: none;
}

.permission-sections {
  display: flex;
  flex-direction: column;
  gap: var(--admin-perm-gap);
}

.permission-section {
  overflow: hidden;
  border: 1px solid #f0f0f0;
  border-radius: 8px;
  background: #fff;
  transition:
    border-color 0.18s ease,
    box-shadow 0.18s ease;

  &:hover {
    border-color: #e5e7eb;
  }

  &.is-expanded {
    border-color: #e5e7eb;
    box-shadow: 0 1px 4px rgb(15 23 42 / 4%);
  }
}

.permission-section__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--admin-perm-gap);
  min-height: 56px;
  padding: var(--admin-perm-gap);
  cursor: pointer;
  user-select: none;
  transition: background 0.18s ease;
}

.permission-section__heading {
  display: flex;
  min-width: 0;
  flex: 1;
  align-items: center;
  gap: var(--admin-perm-gap);
}

.permission-section__icon-box {
  display: flex;
  width: 36px;
  height: 36px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: 8px;
  background: #e6f4ff;
}

.permission-section__icon {
  font-size: 18px;
  color: #1677ff;
}

.permission-section__title {
  flex-shrink: 0;
  margin: 0;
  color: #1f2937;
  font-size: 14px;
  font-weight: 600;
  line-height: 1.4;
}

.permission-section__desc {
  min-width: 0;
  flex: 1;
  margin: 0;
  overflow: hidden;
  color: #8c8c8c;
  font-size: 13px;
  font-weight: 400;
  line-height: 1.5;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.permission-section__hint {
  flex-shrink: 0;
  margin-right: var(--admin-perm-gap);
  color: #8c8c8c;
  font-size: 12px;
  line-height: 1.4;
}

.permission-section__chevron {
  flex-shrink: 0;
  color: #94a3b8;
  font-size: 14px;
  transition: transform 0.2s ease;

  &.is-expanded {
    transform: rotate(180deg);
  }
}

.permission-section__body {
  padding: var(--admin-perm-gap);
  border-top: 1px solid #f5f5f5;
  background: #fff;
}

.permission-item-group {
  margin: var(--admin-perm-gap) 0;
  padding: var(--admin-perm-gap);
  border: 1px dashed var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-fill-color-lighter);
}

.permission-item--grouped {
  border-top: none;
  min-height: 40px;
  padding: var(--admin-perm-gap) 0;

  &.permission-item--grouped-sub {
    padding-top: 0;
    padding-bottom: 0;

    .permission-item__name {
      color: var(--el-text-color-regular);
      font-weight: 500;
    }
  }
}

.permission-item-group .permission-item + .permission-item {
  margin-top: 0;
}

.permission-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--admin-perm-gap);
  min-height: 44px;
  padding: var(--admin-perm-gap) 0;
  border-top: 1px dashed var(--el-border-color);

  &:first-child {
    border-top: none;
  }

  &.is-disabled {
    .permission-item__name,
    .permission-item__desc {
      color: var(--el-text-color-disabled);
    }
  }
}

.permission-item__info {
  display: flex;
  min-width: 0;
  flex: 1;
  align-items: center;
  gap: var(--admin-perm-gap);
}

.permission-item__name {
  flex-shrink: 0;
  color: var(--el-text-color-primary);
  font-size: 13px;
  font-weight: 600;
  line-height: 1.4;
}

.permission-item__desc {
  min-width: 0;
  flex: 1;
  overflow: hidden;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.permission-item__action {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: flex-end;
  width: 88px;
  gap: var(--admin-perm-gap);

  :deep(.el-checkbox__label),
  :deep(.el-radio__label) {
    color: var(--el-text-color-regular);
    font-size: 13px;
  }
}

.permission-item__action--radio {
  width: auto;

  :deep(.el-radio-group) {
    display: flex;
    flex-wrap: nowrap;
    gap: 20px;
  }

  :deep(.el-radio) {
    margin-right: 0;
    white-space: nowrap;
  }
}

.permission-item__action--form-system {
  width: auto;
  min-width: 200px;
  align-items: flex-end;
}

.permission-item__form-system {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: var(--admin-perm-gap);
}

.permission-item__system-link {
  padding: 0;
  border: none;
  background: transparent;
  color: var(--el-color-primary);
  cursor: pointer;
  font-size: 12px;
  line-height: 1.4;
  text-align: right;
  text-decoration: underline;
  text-underline-offset: 2px;

  &:hover {
    color: var(--el-color-primary-light-3);
  }
}

.system-picker {
  display: flex;
  height: 100%;
  min-height: 520px;
  flex-direction: column;
}

.system-picker__layout {
  display: flex;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  background: var(--el-bg-color);
  overflow: hidden;
}

.system-picker__body {
  display: flex;
  min-height: 0;
  flex: 1;
  gap: 0;
  background: var(--el-bg-color);
}

.system-picker__resizer {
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
    background: var(--el-color-primary-light-9);
  }

  &:hover::after,
  &.is-resizing::after {
    background: var(--el-color-primary);
  }

  :deep(.system-picker__resizer-grip) {
    position: relative;
    z-index: 1;
    display: block;
    width: 10px !important;
    height: 24px !important;
    flex-shrink: 0;
    color: var(--el-text-color-placeholder);
    opacity: 0.45;
    pointer-events: none;
    transition:
      opacity 0.15s ease,
      color 0.15s ease;
  }

  &:hover :deep(.system-picker__resizer-grip),
  &.is-resizing :deep(.system-picker__resizer-grip) {
    color: var(--el-color-primary);
    opacity: 1;
  }
}

.system-picker__panel-head {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  height: 44px;
  padding: 0 12px;
  border-bottom: 1px solid var(--el-border-color-extra-light);
  background: var(--el-bg-color);
}

.system-picker__panel-title {
  flex-shrink: 0;
  color: var(--el-text-color-primary);
  font-size: 13px;
  font-weight: 600;
}

.system-picker__panel-heading {
  display: flex;
  min-width: 0;
  flex: 1;
  align-items: baseline;
  gap: 8px;
}

.system-picker__inline-search {
  position: relative;
  width: 24px;
  height: 28px;
  flex-shrink: 0;
  transition: width 0.25s cubic-bezier(0.4, 0, 0.2, 1);

  &.is-active {
    width: 132px;
  }
}

.system-picker__inline-search-input {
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
    font-size: 12px;
    line-height: 26px;
  }
}

.system-picker__inline-search-trigger {
  position: absolute;
  top: 50%;
  right: 0;
  transform: translateY(-50%);
}

.system-picker__search-btn {
  width: 24px;
  height: 24px;
  padding: 0;
  border-radius: 6px;
  color: var(--el-text-color-regular);

  &:hover {
    background: var(--el-fill-color-light);
    color: var(--el-color-primary);
  }
}

.system-picker__footer-summary {
  min-width: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.system-picker__footer-actions {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.system-picker__systems {
  display: flex;
  min-width: 0;
  flex-shrink: 0;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
}

.system-picker__systems-list {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 2px;
  min-height: 0;
  padding: 6px 8px 8px;
  overflow-y: auto;
  overscroll-behavior: contain;

  &::-webkit-scrollbar {
    width: 6px;
  }

  &::-webkit-scrollbar-thumb {
    border-radius: 3px;
    background: #d1d5db;

    &:hover {
      background: #9ca3af;
    }
  }

  &::-webkit-scrollbar-track {
    background: transparent;
  }
}

.system-picker__system {
  position: relative;
  display: flex;
  align-items: center;
  gap: 4px;
  width: 100%;
  padding: 4px 8px 4px 10px;
  border: none;
  border-radius: 6px;
  background: transparent;
  cursor: pointer;
  transition: background 0.18s ease;

  &:hover:not(.is-active) {
    background: var(--el-fill-color-light);
  }

  &.is-active {
    background: var(--el-color-primary-light-9);

    .system-picker__system-active-bar {
      opacity: 1;
    }

    .system-picker__system-name {
      color: var(--el-color-primary);
      font-weight: 600;
    }
  }
}

.system-picker__system-active-bar {
  position: absolute;
  top: 4px;
  bottom: 4px;
  left: 0;
  width: 3px;
  border-radius: 0 2px 2px 0;
  background: var(--el-color-primary);
  opacity: 0;
  transition: opacity 0.15s ease;
}

.system-picker__system-body {
  display: flex;
  min-width: 0;
  flex: 1;
  align-items: center;
  gap: 8px;
  padding: 4px 0;
  pointer-events: none;
}

.system-picker__system-icon {
  display: flex;
  width: 28px;
  height: 28px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  border-radius: 6px;
  background: var(--el-bg-color);
}

.system-picker__system-icon-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.system-picker__system-icon-fallback {
  display: flex;
  width: 100%;
  height: 100%;
  align-items: center;
  justify-content: center;
  background: var(--el-color-primary);
  color: #fff;
  font-size: 12px;
  font-weight: 600;
  line-height: 1;
}

.system-picker__system-info {
  display: flex;
  min-width: 0;
  flex: 1;
  flex-direction: column;
  gap: 2px;
}

.system-picker__system-name {
  overflow: hidden;
  color: var(--el-text-color-primary);
  font-size: 13px;
  font-weight: 500;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.system-picker__system-code {
  overflow: hidden;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.system-picker__columns {
  display: flex;
  min-width: 0;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color);
}

.system-picker__columns-title {
  min-width: 0;
  overflow: hidden;
  color: var(--el-text-color-primary);
  font-size: 13px;
  font-weight: 600;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.system-picker__columns-subtitle {
  flex-shrink: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  font-weight: 400;
}

.system-picker__tree-wrap {
  display: flex;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  padding: 6px 8px 10px;
  overflow-y: auto;
  overscroll-behavior: contain;

  &::-webkit-scrollbar {
    width: 6px;
  }

  &::-webkit-scrollbar-thumb {
    border-radius: 3px;
    background: #d1d5db;

    &:hover {
      background: #9ca3af;
    }
  }

  &::-webkit-scrollbar-track {
    background: transparent;
  }
}

.system-picker__tree {
  background: transparent;

  :deep(.el-tree-node__content) {
    height: 34px;
    border-radius: 6px;
  }

  :deep(.el-tree-node__content:hover) {
    background: var(--el-fill-color-light);
  }

  :deep(.el-checkbox__inner) {
    border-radius: 4px;
  }
}

.system-picker__tree-node {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 6px;
}

.system-picker__tree-node-icon {
  flex-shrink: 0;
  color: var(--el-text-color-secondary);
  font-size: 14px;
}

.system-picker__tree-node-label {
  overflow: hidden;
  color: var(--el-text-color-primary);
  font-size: 13px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.system-picker__empty {
  padding: 32px 0;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  text-align: center;
}

.permission-content__footer {
  flex-shrink: 0;
  margin-top: var(--admin-perm-gap);
  padding-top: var(--admin-perm-gap);
  border-top: 1px solid #f0f2f5;
}

.permission-content__footer-inner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--admin-perm-gap);
  padding: 0;
}

@media (max-width: 768px) {
  .permission-content__header {
    flex-direction: column;
    gap: var(--admin-perm-gap);
  }

  .permission-content__member-panel-head {
    flex-wrap: wrap;
  }

  .permission-section__header {
    align-items: flex-start;
    min-height: auto;
    padding: var(--admin-perm-gap);
  }

  .permission-section__heading {
    flex-wrap: wrap;
    gap: var(--admin-perm-gap);
  }

  .permission-section__desc {
    flex-basis: 100%;
    padding-left: calc(36px + var(--admin-perm-gap));
    white-space: normal;
  }

  .permission-content__permissions-head {
    flex-wrap: wrap;
  }

  .permission-item {
    flex-direction: column;
    align-items: flex-start;
    gap: var(--admin-perm-gap);
    min-height: auto;
    padding: var(--admin-perm-gap) 0;
  }

  .permission-item__info {
    flex-direction: column;
    align-items: flex-start;
    gap: var(--admin-perm-gap);
    width: 100%;
  }

  .permission-item__desc {
    white-space: normal;
  }

  .permission-item__action {
    width: 100%;
    justify-content: flex-start;
  }
}
</style>
