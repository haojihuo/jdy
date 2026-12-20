<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { InfoFilled, Promotion } from '@element-plus/icons-vue';
import { nanoid } from '@sa/utils';
import {
  type WeixinMenuNodeDto,
  extractWeixinErrorMessage,
  fetchWeixinMenus,
  publishWeixinMenus,
  saveWeixinMenus,
} from '@/service/api/weixin';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import { useWechatEditAccess } from '../use-wechat-access';
import WechatMenuLeft from './left.vue';
import WechatMenuCenter from './center.vue';
import WechatMenuRight from './right.vue';

const canEdit = useWechatEditAccess();

/** 菜单事件类型 */
type WechatMenuEventType = 'none' | 'link' | 'click';

/** 公众号菜单节点 */
interface WechatMenuNode {
  id: string;
  name: string;
  type: WechatMenuEventType;
  url: string;
  key: string;
  sort: number;
  enabled: boolean;
  children?: WechatMenuNode[];
}

/** 一级菜单数量上限 */
const MAX_LEVEL1_COUNT = 3;

/** 每个一级菜单下二级菜单数量上限 */
const MAX_LEVEL2_COUNT = 5;

/** 菜单名称最大字符数 */
const MAX_NAME_LENGTH = 16;

const MAX_URL_LENGTH = 255;
const MAX_KEY_LENGTH = 128;

/** 顶部规则栏展示文案（与原型一致） */
const MENU_RULE_ALERT_ITEMS = [
  `一级菜单最多 ${MAX_LEVEL1_COUNT} 个`,
  `二级菜单最多 ${MAX_LEVEL2_COUNT} 个`,
  `菜单名称不超过 ${MAX_NAME_LENGTH} 个字符`,
  '仅支持 2 级菜单结构，不允许三级',
];

interface MenuValidateResult {
  valid: boolean;
  message?: string;
}

/** 截断菜单名称至允许长度 */
function clampMenuName(name: string): string {
  return name.slice(0, MAX_NAME_LENGTH);
}

/** 校验单个菜单名称 */
function validateMenuName(name: string): string | null {
  const trimmed = name.trim();
  if (!trimmed) return '请输入菜单名称';
  if (trimmed.length > MAX_NAME_LENGTH) {
    return `菜单名称不超过 ${MAX_NAME_LENGTH} 个字符`;
  }
  return null;
}

/** 校验是否可新增二级菜单（禁止三级结构） */
function canAddLevel2Menu(parent: WechatMenuNode | undefined): boolean {
  if (!parent) return false;
  return (parent.children?.length ?? 0) < MAX_LEVEL2_COUNT;
}

/** 校验是否可新增一级菜单 */
function canAddLevel1Menu(tree: WechatMenuNode[]): boolean {
  return tree.length < MAX_LEVEL1_COUNT;
}

/**
 * 规范化菜单树：裁剪超限数据并移除三级及以下结构
 */
function sanitizeMenuTree(tree: WechatMenuNode[]): WechatMenuNode[] {
  return tree.slice(0, MAX_LEVEL1_COUNT).map((level1) => ({
    ...level1,
    name: clampMenuName(level1.name),
    children: (level1.children ?? []).slice(0, MAX_LEVEL2_COUNT).map((level2) => ({
      ...level2,
      name: clampMenuName(level2.name),
      children: undefined,
    })),
  }));
}

/** 校验整棵菜单树是否符合规则 */
function validateMenuTree(tree: WechatMenuNode[]): MenuValidateResult {
  if (tree.length > MAX_LEVEL1_COUNT) {
    return { valid: false, message: `一级菜单最多 ${MAX_LEVEL1_COUNT} 个，当前 ${tree.length} 个` };
  }

  for (const level1 of tree) {
    const level1NameError = validateMenuName(level1.name);
    if (level1NameError) {
      return {
        valid: false,
        message: `一级菜单「${level1.name || '未命名'}」：${level1NameError}`,
      };
    }

    const children = level1.children ?? [];
    if (children.length > MAX_LEVEL2_COUNT) {
      return {
        valid: false,
        message: `「${level1.name}」下二级菜单最多 ${MAX_LEVEL2_COUNT} 个，当前 ${children.length} 个`,
      };
    }

    for (const level2 of children) {
      const level2NameError = validateMenuName(level2.name);
      if (level2NameError) {
        return {
          valid: false,
          message: `二级菜单「${level2.name || '未命名'}」：${level2NameError}`,
        };
      }

      if (level2.children?.length) {
        return { valid: false, message: '不允许三级菜单结构，请删除多余层级' };
      }
    }
  }

  return { valid: true };
}

interface WechatMenuFormModel {
  id: string;
  name: string;
  level: 1 | 2;
  parentId: string | null;
  type: WechatMenuEventType;
  url: string;
  key: string;
  sort: number;
  enabled: boolean;
}

function createEmptyNode(name = '新菜单', sort = 1): WechatMenuNode {
  return {
    id: nanoid(),
    name,
    type: 'none',
    url: '',
    key: '',
    sort,
    enabled: true,
    children: [],
  };
}

function findNode(
  nodes: WechatMenuNode[],
  id: string,
): { node: WechatMenuNode; parent: WechatMenuNode | null; index: number } | null {
  for (let i = 0; i < nodes.length; i += 1) {
    const node = nodes[i];
    if (node.id === id) {
      return { node, parent: null, index: i };
    }
    if (node.children?.length) {
      for (let j = 0; j < node.children.length; j += 1) {
        if (node.children[j].id === id) {
          return { node: node.children[j], parent: node, index: j };
        }
      }
    }
  }
  return null;
}

function cloneFormFromNode(node: WechatMenuNode, parentId: string | null): WechatMenuFormModel {
  return {
    id: node.id,
    name: node.name,
    level: parentId ? 2 : 1,
    parentId,
    type: node.type,
    url: node.url,
    key: node.key,
    sort: node.sort,
    enabled: node.enabled,
  };
}

function createDefaultForm(): WechatMenuFormModel {
  return {
    id: '',
    name: '',
    level: 1,
    parentId: null,
    type: 'none',
    url: '',
    key: '',
    sort: 1,
    enabled: true,
  };
}

/** 按当前数组顺序重写 sort（1 起） */
function normalizeSiblingSort(items: WechatMenuNode[]) {
  items.forEach((item, index) => {
    item.sort = index + 1;
  });
}

/** 按 sort 字段排序并规范化 */
function sortTreeBySortField(tree: WechatMenuNode[]): WechatMenuNode[] {
  return [...tree]
    .sort((a, b) => a.sort - b.sort)
    .map((level1) => ({
      ...level1,
      children: level1.children ? [...level1.children].sort((a, b) => a.sort - b.sort) : [],
    }));
}

/** 将节点移动到目标 sort 位置并规范化同级 sort */
function reorderSiblingBySort(siblings: WechatMenuNode[], nodeId: string, targetSort: number) {
  const currentIndex = siblings.findIndex((item) => item.id === nodeId);
  if (currentIndex === -1) return;

  const [node] = siblings.splice(currentIndex, 1);
  const maxSort = siblings.length + 1;
  const nextSort = Math.max(1, Math.min(Math.round(targetSort), maxSort));
  siblings.splice(nextSort - 1, 0, node);
  normalizeSiblingSort(siblings);
}

function normalizeMenuNode(dto: WeixinMenuNodeDto): WechatMenuNode {
  return {
    id: dto.id,
    name: dto.name ?? '',
    type: dto.type ?? 'none',
    url: dto.url ?? '',
    key: dto.key ?? '',
    sort: dto.sort ?? 1,
    enabled: Boolean(dto.enabled),
    children: (dto.children ?? []).map((child) => ({
      id: child.id,
      name: child.name ?? '',
      type: child.type ?? 'none',
      url: child.url ?? '',
      key: child.key ?? '',
      sort: child.sort ?? 1,
      enabled: Boolean(child.enabled),
      children: [],
    })),
  };
}

function useWechatMenu() {
  const loading = ref(false);
  const saving = ref(false);
  const menuTree = ref<WechatMenuNode[]>([]);
  const selectedId = ref<string | null>(null);
  const formModel = ref<WechatMenuFormModel>(createDefaultForm());
  const formSnapshot = ref<WechatMenuFormModel>(createDefaultForm());
  const previewActiveId = ref<string | null>(null);
  const previewKey = ref(0);
  const syncingFormFromTree = ref(false);

  const level1Count = computed(() => menuTree.value.length);

  const selectedNode = computed(() => {
    if (!selectedId.value) return null;
    return findNode(menuTree.value, selectedId.value);
  });

  const selectedParentName = computed(() => {
    const found = selectedNode.value;
    if (!found?.parent) return null;
    return found.parent.name;
  });

  const enabledLevel1Menus = computed(() =>
    menuTree.value.filter((item) => item.enabled).slice(0, MAX_LEVEL1_COUNT),
  );

  const maxSortForSelected = computed(() => {
    const found = selectedNode.value;
    if (!found) return 1;
    const siblings = found.parent ? (found.parent.children ?? []) : menuTree.value;
    return Math.max(siblings.length, 1);
  });

  const previewActiveMenu = computed(() => {
    const activeId = previewActiveId.value ?? enabledLevel1Menus.value[0]?.id ?? null;
    return enabledLevel1Menus.value.find((item) => item.id === activeId) ?? null;
  });

  const previewSubMenus = computed(() => {
    const active = previewActiveMenu.value;
    if (!active?.children?.length) return [];
    return active.children.filter((item) => item.enabled).slice(0, MAX_LEVEL2_COUNT);
  });

  function syncFormSortFromTree() {
    if (!selectedId.value) return;
    const found = findNode(menuTree.value, selectedId.value);
    if (!found || formModel.value.sort === found.node.sort) return;

    syncingFormFromTree.value = true;
    formModel.value.sort = found.node.sort;
    formSnapshot.value.sort = found.node.sort;
    nextTick(() => {
      syncingFormFromTree.value = false;
    });
  }

  function syncSortAfterTreeChange() {
    syncFormSortFromTree();
    previewKey.value += 1;
  }

  function syncFormFromSelection() {
    const found = selectedNode.value;
    syncingFormFromTree.value = true;
    if (!found) {
      formModel.value = createDefaultForm();
      formSnapshot.value = createDefaultForm();
      nextTick(() => {
        syncingFormFromTree.value = false;
      });
      return;
    }
    const next = cloneFormFromNode(found.node, found.parent?.id ?? null);
    formModel.value = { ...next };
    formSnapshot.value = { ...next };
    nextTick(() => {
      syncingFormFromTree.value = false;
    });
  }

  watch(selectedId, syncFormFromSelection);

  watch(
    formModel,
    () => {
      if (syncingFormFromTree.value || !selectedId.value) return;
      applyFormToNode();
    },
    { deep: true },
  );

  async function loadMenuTree() {
    loading.value = true;
    try {
      const data = (await fetchWeixinMenus()).map(normalizeMenuNode);
      menuTree.value = sortTreeBySortField(sanitizeMenuTree(data));
      normalizeSiblingSort(menuTree.value);
      menuTree.value.forEach((item) => {
        if (item.children?.length) normalizeSiblingSort(item.children);
      });
      if (!selectedId.value && menuTree.value.length) {
        const firstChild = menuTree.value[0].children?.[0];
        selectedId.value = firstChild?.id ?? menuTree.value[0].id;
      }
      if (!previewActiveId.value && menuTree.value.length) {
        previewActiveId.value = menuTree.value[0].id;
      }
    } catch (error) {
      menuTree.value = [];
      ElMessage.error(extractWeixinErrorMessage(error, '\u52A0\u8F7D\u83DC\u5355\u5931\u8D25'));
    } finally {
      loading.value = false;
    }
  }

  function selectMenu(id: string) {
    selectedId.value = id;
  }

  function resolveSelectedLevel1Id(): string | null {
    if (!selectedId.value) return null;
    const found = findNode(menuTree.value, selectedId.value);
    if (!found) return null;
    return found.parent?.id ?? found.node.id;
  }

  function canAddLevel1() {
    return canAddLevel1Menu(menuTree.value);
  }

  function canAddLevel2(parentId: string) {
    const parent = menuTree.value.find((item) => item.id === parentId);
    return canAddLevel2Menu(parent);
  }

  function addLevel1Menu() {
    if (!canEdit.value) return;
    if (!canAddLevel1()) {
      ElMessage.warning(`一级菜单最多 ${MAX_LEVEL1_COUNT} 个`);
      return;
    }
    const node = createEmptyNode('新菜单', menuTree.value.length + 1);
    menuTree.value.push(node);
    normalizeSiblingSort(menuTree.value);
    selectedId.value = node.id;
    syncSortAfterTreeChange();
  }

  function addLevel2Menu() {
    if (!canEdit.value) return;
    const parentId = resolveSelectedLevel1Id();
    if (!parentId) {
      ElMessage.warning('请先选中一级菜单');
      return;
    }
    const parent = menuTree.value.find((item) => item.id === parentId);
    if (!parent) return;

    if (!canAddLevel2Menu(parent)) {
      ElMessage.warning(`每个一级菜单下二级菜单最多 ${MAX_LEVEL2_COUNT} 个`);
      return;
    }

    if (!parent.children) parent.children = [];
    const node = createEmptyNode('新子菜单', parent.children.length + 1);
    parent.children.push(node);
    normalizeSiblingSort(parent.children);
    selectedId.value = node.id;
    syncSortAfterTreeChange();
  }

  function applyFormToNode() {
    const found = selectedNode.value;
    if (!found) return;

    const name = clampMenuName(formModel.value.name);
    if (name !== formModel.value.name) {
      formModel.value.name = name;
    }

    found.node.name = name;
    found.node.type = formModel.value.type;
    found.node.url = formModel.value.url;
    found.node.key = formModel.value.key;
    found.node.enabled = formModel.value.enabled;

    const siblings = found.parent ? (found.parent.children ?? []) : menuTree.value;
    const nextSort = formModel.value.sort;
    if (nextSort !== found.node.sort) {
      reorderSiblingBySort(siblings, found.node.id, nextSort);
      syncFormSortFromTree();
      previewKey.value += 1;
    } else {
      found.node.sort = nextSort;
    }

    // 二级菜单不允许挂载子节点，防止三级结构
    if (found.parent) {
      found.node.children = undefined;
    }
  }

  function validateForm(): boolean {
    const nameError = validateMenuName(formModel.value.name);
    if (nameError) {
      ElMessage.warning(nameError);
      return false;
    }

    if (formModel.value.type === 'link') {
      const url = formModel.value.url.trim();
      if (!url) {
        ElMessage.warning('请输入菜单链接');
        return false;
      }
      if (url.length > MAX_URL_LENGTH) {
        ElMessage.warning(`菜单链接不超过 ${MAX_URL_LENGTH} 个字符`);
        return false;
      }
    }
    if (formModel.value.type === 'click') {
      const key = formModel.value.key.trim();
      if (!key) {
        ElMessage.warning('请输入 KEY 值');
        return false;
      }
      if (key.length > MAX_KEY_LENGTH) {
        ElMessage.warning(`KEY 值不超过 ${MAX_KEY_LENGTH} 个字符`);
        return false;
      }
    }
    return true;
  }

  async function saveCurrentMenu() {
    if (!canEdit.value) return;
    if (!selectedId.value) {
      ElMessage.warning('请先选择菜单项');
      return;
    }
    if (!validateForm()) return;

    applyFormToNode();

    const treeValidation = validateMenuTree(menuTree.value);
    if (!treeValidation.valid) {
      ElMessage.warning(treeValidation.message ?? '菜单结构不符合规则');
      return;
    }

    saving.value = true;
    try {
      const saved = await saveWeixinMenus(menuTree.value);
      menuTree.value = sortTreeBySortField(sanitizeMenuTree(saved.map(normalizeMenuNode)));
      formSnapshot.value = { ...formModel.value };
      ElMessage.success('\u4FDD\u5B58\u6210\u529F');
    } catch (error) {
      ElMessage.error(extractWeixinErrorMessage(error, '\u4FDD\u5B58\u5931\u8D25'));
    } finally {
      saving.value = false;
    }
  }

  function resetCurrentForm() {
    syncingFormFromTree.value = true;
    formModel.value = { ...formSnapshot.value };
    applyFormToNode();
    nextTick(() => {
      syncingFormFromTree.value = false;
    });
  }

  function getDeleteConfirmTip(found: NonNullable<ReturnType<typeof findNode>>) {
    const childCount = found.parent ? 0 : (found.node.children?.length ?? 0);
    return childCount
      ? `删除「${found.node.name}」将同时删除其下 ${childCount} 个子菜单，是否继续？`
      : `确认删除菜单「${found.node.name}」吗？`;
  }

  function removeNodeFromTree(found: NonNullable<ReturnType<typeof findNode>>) {
    if (found.parent) {
      found.parent.children?.splice(found.index, 1);
      if (found.parent.children?.length) {
        normalizeSiblingSort(found.parent.children);
      }
      return;
    }

    menuTree.value.splice(found.index, 1);
    normalizeSiblingSort(menuTree.value);
  }

  function isDeletedOrChildTarget(targetId: string | null, deletedNode: WechatMenuNode) {
    if (!targetId) return false;
    if (targetId === deletedNode.id) return true;
    return deletedNode.children?.some((child) => child.id === targetId) ?? false;
  }

  function resolveStateAfterDelete(deletedNode: WechatMenuNode) {
    if (isDeletedOrChildTarget(selectedId.value, deletedNode)) {
      selectedId.value = menuTree.value[0]?.children?.[0]?.id ?? menuTree.value[0]?.id ?? null;
    }
    if (isDeletedOrChildTarget(previewActiveId.value, deletedNode)) {
      previewActiveId.value = menuTree.value[0]?.id ?? null;
    }
  }

  async function deleteMenu(id: string) {
    if (!canEdit.value) return;
    const found = findNode(menuTree.value, id);
    if (!found) return;

    const accepted = await confirmDelete({
      message: getDeleteConfirmTip(found),
    });
    if (!accepted) return;

    const deletedNode = found.node;
    removeNodeFromTree(found);
    resolveStateAfterDelete(deletedNode);
    syncSortAfterTreeChange();
    ElMessage.success('删除成功');
  }

  function refreshPreview() {
    previewKey.value += 1;
    if (
      previewActiveId.value &&
      !menuTree.value.some((item) => item.id === previewActiveId.value)
    ) {
      previewActiveId.value = menuTree.value[0]?.id ?? null;
    }
  }

  function setPreviewActive(id: string) {
    previewActiveId.value = id || null;
  }

  function reorderLevel1() {
    normalizeSiblingSort(menuTree.value);
    syncSortAfterTreeChange();
  }

  function reorderLevel2(parentId: string) {
    const parent = menuTree.value.find((item) => item.id === parentId);
    if (parent?.children?.length) {
      normalizeSiblingSort(parent.children);
    }
    syncSortAfterTreeChange();
  }

  async function publishMenu() {
    if (!canEdit.value) return;
    applyFormToNode();
    const treeValidation = validateMenuTree(menuTree.value);
    if (!treeValidation.valid) {
      ElMessage.warning(treeValidation.message ?? '菜单结构不符合规则');
      return;
    }
    saving.value = true;
    try {
      const result = await publishWeixinMenus(menuTree.value);
      menuTree.value = sortTreeBySortField(sanitizeMenuTree(result.items.map(normalizeMenuNode)));
      ElMessage.success('\u53D1\u5E03\u6210\u529F');
    } catch (error) {
      ElMessage.error(extractWeixinErrorMessage(error, '\u53D1\u5E03\u5931\u8D25'));
    } finally {
      saving.value = false;
    }
  }

  return {
    loading,
    saving,
    menuTree,
    selectedId,
    formModel,
    level1Count,
    selectedParentName,
    enabledLevel1Menus,
    previewActiveMenu,
    previewSubMenus,
    previewKey,
    maxSortForSelected,
    loadMenuTree,
    selectMenu,
    addLevel1Menu,
    addLevel2Menu,
    canAddLevel1,
    canAddLevel2,
    saveCurrentMenu,
    resetCurrentForm,
    deleteMenu,
    reorderLevel1,
    reorderLevel2,
    refreshPreview,
    setPreviewActive,
    publishMenu,
  };
}

defineOptions({ name: 'WechatMenu' });

const {
  loading,
  saving,
  menuTree,
  selectedId,
  formModel,
  selectedParentName,
  enabledLevel1Menus,
  previewActiveMenu,
  previewKey,
  maxSortForSelected,
  loadMenuTree,
  selectMenu,
  addLevel1Menu,
  addLevel2Menu,
  canAddLevel1,
  saveCurrentMenu,
  resetCurrentForm,
  deleteMenu,
  reorderLevel1,
  reorderLevel2,
  refreshPreview,
  setPreviewActive,
  publishMenu,
} = useWechatMenu();

onMounted(() => {
  loadMenuTree();
});
</script>

<template>
  <section v-loading="loading" class="wechat-menu-page">
    <div class="wechat-menu-page__alert">
      <ElIcon class="wechat-menu-page__alert-icon"><InfoFilled /></ElIcon>
      <span class="wechat-menu-page__alert-title">菜单规则说明</span>
      <template v-for="rule in MENU_RULE_ALERT_ITEMS" :key="rule">
        <span class="wechat-menu-page__alert-dot">·</span>
        <span class="wechat-menu-page__alert-item">{{ rule }}</span>
      </template>
    </div>

    <div class="wechat-menu-page__body">
      <WechatMenuLeft
        v-model:menu-tree="menuTree"
        :selected-id="selectedId"
        :can-add-level1="canAddLevel1()"
        @select="selectMenu"
        @add-level1="addLevel1Menu"
        @add-level2="addLevel2Menu"
        @delete="deleteMenu"
        @reorder-level1="reorderLevel1"
        @reorder-level2="reorderLevel2"
      />

      <WechatMenuCenter
        v-model:form-model="formModel"
        :selected-id="selectedId"
        :parent-name="selectedParentName"
        :saving="saving"
        :max-sort="maxSortForSelected"
        @save="saveCurrentMenu"
        @reset="resetCurrentForm"
      />

      <WechatMenuRight
        :enabled-level1-menus="enabledLevel1Menus"
        :preview-active-menu="previewActiveMenu"
        :selected-id="selectedId"
        :preview-key="previewKey"
        @refresh="refreshPreview"
        @set-active="setPreviewActive"
      />
    </div>

    <footer class="wechat-menu-page__foot">
      <div class="wechat-menu-page__foot-tip">
        <ElIcon class="wechat-menu-page__foot-tip-icon"><InfoFilled /></ElIcon>
        <span>编辑完成后请点击发布到微信使菜单生效</span>
      </div>
      <div class="wechat-menu-page__foot-actions">
        <ElButton :disabled="!canEdit" type="primary" :loading="saving" @click="publishMenu">
          <ElIcon class="mr-4px"><Promotion /></ElIcon>
          发布到微信
        </ElButton>
      </div>
    </footer>
  </section>
</template>

<style scoped lang="scss">
.wechat-menu-page {
  --wcm-bg: #f5f6f8;
  --wcm-card: #ffffff;
  --wcm-border: #e5e6eb;
  --wcm-accent: #165dff;
  --wcm-text: #1d2129;
  --wcm-text-secondary: #4e5969;
  --wcm-text-placeholder: #86909c;
  --wcm-hover-bg: #f2f3f5;
  --wcm-active-bg: #f5f6f8;
  --wcm-radius: 4px;
  --wcm-phone-width: 280px;
  --wcm-preview-col-width: 312px;
  --wcm-phone-screen-min-height: 400px;
  --wcm-phone-min-height: 522px;

  display: flex;
  width: 100%;
  min-width: 1100px;
  height: 100%;
  min-height: 0;
  flex-direction: column;
  overflow: hidden;
  // background: var(--wcm-bg);
}

.wechat-menu-page__alert {
  display: flex;
  align-items: center;
  flex-shrink: 0;
  flex-wrap: wrap;
  margin-bottom: 12px;
  padding: 12px 16px;
  border: 1px solid #bedaff;
  border-radius: var(--wcm-radius);
  background: #e8f3ff;
  font-size: 12px;
  line-height: 20px;
}

.wechat-menu-page__alert-icon {
  margin-right: 8px;
  color: var(--wcm-accent);
  font-size: 14px;
}

.wechat-menu-page__alert-title {
  color: var(--wcm-accent);
  font-weight: 400;
}

.wechat-menu-page__alert-dot {
  margin: 0 8px;
  color: var(--wcm-text-secondary);
}

.wechat-menu-page__alert-item {
  color: var(--wcm-text-secondary);

  &:last-child {
    color: var(--wcm-text);
    font-weight: 600;
  }
}

.wechat-menu-page__body {
  display: grid;
  min-height: 0;
  flex: 1;
  grid-template-columns: minmax(260px, 300px) minmax(480px, 1fr) var(--wcm-preview-col-width);
  gap: 16px;
  overflow: hidden;
}

.wechat-menu-page__foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-shrink: 0;
  gap: 16px;
  margin-top: 12px;
  padding: 10px 16px;
  border: 1px solid var(--wcm-border);
  border-radius: var(--wcm-radius);
  background: var(--wcm-bg);

  :deep(.el-button) {
    min-width: 120px;
    height: 32px;
    padding: 0 16px;
    border-radius: var(--wcm-radius);
    font-size: 14px;
    box-shadow: none;
  }

  :deep(.el-button--primary) {
    border-color: var(--wcm-accent);
    background: var(--wcm-accent);
  }
}

.wechat-menu-page__foot-tip {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  color: var(--wcm-text-secondary);
  font-size: 12px;
  line-height: 20px;
}

.wechat-menu-page__foot-tip-icon {
  color: var(--wcm-text-secondary);
  font-size: 14px;
}

.wechat-menu-page__foot-actions {
  display: flex;
  align-items: center;
  gap: 8px;
}
</style>
