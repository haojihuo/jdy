<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import { DataBoard, Document, Histogram, Plus, Tickets, Warning } from '@element-plus/icons-vue';
import type {
  AiAccessMember,
  AiColumnPublishScope,
  AiCompanyMember,
  AiPublishDataScope,
  AiPublishMemberScope,
  AiSystemItem,
} from '@/service/api/ai-system';
import {
  fetchAiSystemAccessMembers,
  fetchAiSystemColumnPublish,
  fetchAiSystemColumns,
  resolveAiSystemError,
  saveAiSystemColumnPublish,
} from '@/service/api/ai-system';
import { type TreeNode, mapSystemColumnTreeToUi } from '@/service/api/system-column';
import { type OrgDeptNodeDto, fetchOrgDeptTree } from '@/service/api/org';
import StandardDialog from '@/components/common/standard-dialog.vue';
import MemberTransfer from './member-transfer.vue';

/**
 * 托管系统的「表单权限」：每张表单 / 聚合页 / 仪表盘各自的发布权限（权限类型 + 权限成员）。
 *
 * 底层就是 CUBE 系统设置里「发布表单」那套 form_publish / form_publish_scope（company-service），
 * 由 ai-service 代为转发。AI 托管的系统在上游系统设置里被隐藏，所以权限只能在这里调。
 * AI 发布时已给每张表单写了默认「全员 · 添加并管理本人数据」，这里是管理员放大 / 收窄范围的地方。
 *
 * 规则与上游一致：一张表单最多 4 条权限块、权限类型不重复；指定成员只能从系统的「可见成员」里挑。
 */
defineOptions({ name: 'AiSystemFormPermissionsDialog' });

interface ScopeOption {
  label: string;
  value: AiPublishDataScope;
}

interface PermissionBlock {
  uid: number;
  data_scope: AiPublishDataScope;
  member_scope: AiPublishMemberScope;
  iam_user_ids: number[];
}

interface LeafSummary {
  loaded: boolean;
  published: boolean;
  text: string;
}

const FORM_SCOPE_OPTIONS: ScopeOption[] = [
  { label: '仅添加数据', value: 'add_only' },
  { label: '添加并管理本人数据', value: 'manage_own' },
  { label: '添加并管理本部门数据', value: 'manage_dept' },
  { label: '添加并管理全部数据', value: 'manage_all' },
];
const PAGE_SCOPE_OPTIONS: ScopeOption[] = [{ label: '查看', value: 'manage_all' }];
const SCOPE_LABEL: Record<AiPublishDataScope, string> = {
  add_only: '仅添加',
  manage_own: '本人数据',
  manage_dept: '本部门数据',
  manage_all: '全部数据',
};

const emit = defineEmits<{ (e: 'saved'): void }>();

const visible = ref(false);
const loading = ref(false);
const blocksLoading = ref(false);
const saving = ref(false);

const system = ref<AiSystemItem | null>(null);
const tree = ref<TreeNode[]>([]);
const current = ref<TreeNode | null>(null);
const blocks = ref<PermissionBlock[]>([]);
const dirty = ref(false);
const summaries = ref<Record<number, LeafSummary>>({});

const accessMembers = ref<AiCompanyMember[]>([]);
const deptTree = ref<OrgDeptNodeDto[]>([]);

let uidSeed = 0;

const treeProps = { label: 'name', children: 'children' };

const isForm = computed(() => current.value?.kind === 'form');
const scopeOptions = computed(() => (isForm.value ? FORM_SCOPE_OPTIONS : PAGE_SCOPE_OPTIONS));
const usedScopes = computed(() => new Set(blocks.value.map((b) => b.data_scope)));
const canAddBlock = computed(() => blocks.value.length < scopeOptions.value.length);

const leafCount = computed(() => countLeaves(tree.value));
const unpublishedCount = computed(
  () => Object.values(summaries.value).filter((s) => s.loaded && !s.published).length,
);

function countLeaves(nodes: TreeNode[]): number {
  return nodes.reduce((acc, n) => acc + (n.kind === 'group' ? countLeaves(n.children ?? []) : 1), 0);
}

function collectLeaves(nodes: TreeNode[], out: TreeNode[] = []): TreeNode[] {
  for (const n of nodes) {
    if (n.kind === 'group') collectLeaves(n.children ?? [], out);
    else out.push(n);
  }
  return out;
}

function kindLabel(node: TreeNode): string {
  if (node.kind === 'dashboard') return '仪表盘';
  if (node.kind === 'aggregate') return '聚合页';
  return node.formType === 'flow' ? '流程表单' : '表单';
}

function toCandidate(m: AiAccessMember): AiCompanyMember {
  return {
    id: m.iam_user_id,
    user_id: m.user_id ?? m.iam_user_id,
    display_name: m.display_name,
    permission_level: m.permission_level,
    mobile: m.mobile,
    primary_department_name: m.primary_department_name,
  };
}

function summaryOf(scopes: AiColumnPublishScope[]): string {
  if (!scopes.length) return '未设置权限';
  return scopes
    .map((s) => `${SCOPE_LABEL[s.data_scope] ?? s.data_scope} · ${s.member_scope === 'all' ? '全员' : `${(s.iam_user_ids ?? []).length} 人`}`)
    .join('；');
}

function toBlocks(scopes: AiColumnPublishScope[]): PermissionBlock[] {
  return scopes.map((s) => ({
    uid: (uidSeed += 1),
    data_scope: s.data_scope,
    member_scope: s.member_scope,
    iam_user_ids: [...(s.iam_user_ids ?? [])],
  }));
}

async function loadSummaries(appId: number) {
  const leaves = collectLeaves(tree.value);
  await Promise.all(
    leaves.map(async (leaf) => {
      const columnId = leaf.column_id ?? Number(leaf.id);
      try {
        const view = await fetchAiSystemColumnPublish(appId, columnId);
        summaries.value[columnId] = {
          loaded: true,
          published: Boolean(view.id) && view.scopes.length > 0,
          text: summaryOf(view.scopes),
        };
      } catch {
        summaries.value[columnId] = { loaded: true, published: false, text: '读取失败' };
      }
    }),
  );
}

async function loadBlocks(node: TreeNode) {
  const appId = system.value?.system_app_id;
  const columnId = node.column_id ?? Number(node.id);
  if (!appId) return;
  blocksLoading.value = true;
  try {
    const view = await fetchAiSystemColumnPublish(appId, columnId);
    blocks.value = toBlocks(view.scopes);
    dirty.value = false;
  } catch (error) {
    ElMessage.error(resolveAiSystemError(error, '读取发布权限失败'));
    blocks.value = [];
  } finally {
    blocksLoading.value = false;
  }
}

async function confirmDiscard(): Promise<boolean> {
  if (!dirty.value) return true;
  try {
    await ElMessageBox.confirm('当前表单的权限改动还没有保存，切换后会丢失。继续吗？', '未保存的改动', {
      type: 'warning',
      confirmButtonText: '放弃改动',
      cancelButtonText: '留在当前',
    });
    return true;
  } catch {
    return false;
  }
}

async function selectNode(node: TreeNode) {
  if (node.kind === 'group' || node.id === current.value?.id) return;
  if (!(await confirmDiscard())) return;
  current.value = node;
  await loadBlocks(node);
}

function onNodeClick(data: TreeNode) {
  selectNode(data).catch(() => undefined);
}

function markDirty() {
  dirty.value = true;
}

function addBlock() {
  const free = scopeOptions.value.find((o) => !usedScopes.value.has(o.value));
  if (!free) return;
  blocks.value.push({ uid: (uidSeed += 1), data_scope: free.value, member_scope: 'all', iam_user_ids: [] });
  markDirty();
}

function removeBlock(uid: number) {
  blocks.value = blocks.value.filter((b) => b.uid !== uid);
  markDirty();
}

function isScopeDisabled(block: PermissionBlock, value: AiPublishDataScope): boolean {
  return value !== block.data_scope && usedScopes.value.has(value);
}

function onMemberScopeChange(block: PermissionBlock) {
  if (block.member_scope === 'all') block.iam_user_ids = [];
  markDirty();
}

function onMembersChange(block: PermissionBlock, ids: number[]) {
  block.iam_user_ids = ids;
  markDirty();
}

function validate(): string | null {
  if (!blocks.value.length) return '至少要有一条权限，否则除企业超管外谁都打不开这张表单。';
  const seen = new Set<AiPublishDataScope>();
  for (const b of blocks.value) {
    if (seen.has(b.data_scope)) return '权限类型不能重复。';
    seen.add(b.data_scope);
    if (b.member_scope === 'custom' && !b.iam_user_ids.length) {
      return `「${SCOPE_LABEL[b.data_scope]}」选了指定成员，但还没有挑人。`;
    }
  }
  return null;
}

async function save() {
  const appId = system.value?.system_app_id;
  const node = current.value;
  if (!appId || !node) return;
  const problem = validate();
  if (problem) {
    ElMessage.warning(problem);
    return;
  }
  const columnId = node.column_id ?? Number(node.id);
  const scopes: AiColumnPublishScope[] = blocks.value.map((b, index) => ({
    data_scope: b.data_scope,
    member_scope: b.member_scope,
    iam_user_ids: b.member_scope === 'custom' ? b.iam_user_ids : undefined,
    sort_order: index,
  }));
  saving.value = true;
  try {
    await saveAiSystemColumnPublish(appId, columnId, { scopes, keepDefinition: !isForm.value });
    summaries.value[columnId] = { loaded: true, published: true, text: summaryOf(scopes) };
    dirty.value = false;
    ElMessage.success(`「${node.name}」的权限已保存`);
    emit('saved');
  } catch (error) {
    ElMessage.error(resolveAiSystemError(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}

async function open(item: AiSystemItem) {
  if (!item.system_app_id) return;
  system.value = item;
  visible.value = true;
  loading.value = true;
  tree.value = [];
  current.value = null;
  blocks.value = [];
  dirty.value = false;
  summaries.value = {};
  try {
    const [columns, members, depts] = await Promise.all([
      fetchAiSystemColumns(item.system_app_id),
      fetchAiSystemAccessMembers(item.system_app_id),
      fetchOrgDeptTree(false).catch(() => [] as OrgDeptNodeDto[]),
    ]);
    tree.value = mapSystemColumnTreeToUi(columns);
    accessMembers.value = members.map(toCandidate);
    deptTree.value = depts;
    const first = collectLeaves(tree.value)[0];
    loadSummaries(item.system_app_id).catch(() => undefined);
    if (first) {
      current.value = first;
      await loadBlocks(first);
    }
  } catch (error) {
    ElMessage.error(resolveAiSystemError(error, '加载表单清单失败'));
    visible.value = false;
  } finally {
    loading.value = false;
  }
}

async function onClose() {
  if (await confirmDiscard()) visible.value = false;
}

defineExpose({ open });
</script>

<template>
  <StandardDialog
    v-model="visible"
    :title="`表单权限 · ${system?.name ?? ''}`"
    width="980px"
    :show-fullscreen="false"
    :close-on-click-modal="false"
    :before-close="onClose"
  >
    <div v-loading="loading" class="fp">
      <div class="fp__notice">
        每张表单各自设置「权限类型 + 权限成员」，和 CUBE 系统设置里的「发布表单」是同一份配置。
        AI 发布时默认给了「全员 · 添加并管理本人数据」；指定成员只能从这套系统的「可见成员」里挑。
        <span v-if="unpublishedCount" class="fp__warn">
          <ElIcon><Warning /></ElIcon>
          有 {{ unpublishedCount }} 张还没有权限，员工打不开
        </span>
      </div>

      <div class="fp__body">
        <!-- 左：栏目树 -->
        <aside class="fp-tree">
          <header class="fp-tree__head">
            <span>表单 / 页面</span>
            <span class="fp-tree__count">{{ leafCount }}</span>
          </header>
          <div class="fp-tree__scroll">
            <ElTree
              v-if="tree.length"
              :data="tree"
              node-key="id"
              :props="treeProps"
              default-expand-all
              highlight-current
              :current-node-key="current?.id"
              :expand-on-click-node="false"
              @node-click="onNodeClick"
            >
              <template #default="{ data }">
                <div class="fp-node" :class="{ 'is-group': data.kind === 'group', 'is-active': data.id === current?.id }">
                  <ElIcon v-if="data.kind === 'dashboard'" class="fp-node__icon"><DataBoard /></ElIcon>
                  <ElIcon v-else-if="data.kind === 'aggregate'" class="fp-node__icon"><Histogram /></ElIcon>
                  <ElIcon v-else-if="data.kind === 'form'" class="fp-node__icon"><Document /></ElIcon>
                  <ElIcon v-else class="fp-node__icon fp-node__icon--group"><Tickets /></ElIcon>
                  <span class="fp-node__name truncate">{{ data.name }}</span>
                  <span
                    v-if="data.kind !== 'group' && summaries[data.column_id ?? Number(data.id)]?.loaded"
                    class="fp-node__dot"
                    :class="{ 'is-ok': summaries[data.column_id ?? Number(data.id)]?.published }"
                    :title="summaries[data.column_id ?? Number(data.id)]?.text"
                  />
                </div>
              </template>
            </ElTree>
            <div v-else-if="!loading" class="fp-tree__empty">这套系统还没有表单</div>
          </div>
        </aside>

        <!-- 右：权限块 -->
        <section v-loading="blocksLoading" class="fp-main">
          <template v-if="current">
            <header class="fp-main__head">
              <div class="fp-main__title">
                <span class="fp-main__kind">{{ kindLabel(current) }}</span>
                <span class="fp-main__name">{{ current.name }}</span>
              </div>
              <ElButton size="small" :disabled="!canAddBlock" @click="addBlock">
                <ElIcon class="mr-4px"><Plus /></ElIcon>
                添加权限
              </ElButton>
            </header>

            <div class="fp-main__scroll">
              <div v-if="!blocks.length" class="fp-empty">
                <p class="fp-empty__title">还没有任何权限</p>
                <p class="fp-empty__sub">现在只有企业超管能打开这张{{ kindLabel(current) }}。点「添加权限」给员工放开。</p>
              </div>

              <article v-for="(block, index) in blocks" :key="block.uid" class="fp-block">
                <header class="fp-block__head">
                  <span class="fp-block__index">权限 {{ index + 1 }}</span>
                  <ElButton link type="danger" size="small" @click="removeBlock(block.uid)">删除</ElButton>
                </header>

                <div class="fp-block__row">
                  <label class="fp-block__label">权限类型</label>
                  <ElSelect v-model="block.data_scope" class="fp-block__select" @change="markDirty">
                    <ElOption
                      v-for="opt in scopeOptions"
                      :key="opt.value"
                      :label="opt.label"
                      :value="opt.value"
                      :disabled="isScopeDisabled(block, opt.value)"
                    />
                  </ElSelect>
                </div>

                <div class="fp-block__row">
                  <label class="fp-block__label">权限成员</label>
                  <ElRadioGroup v-model="block.member_scope" @change="onMemberScopeChange(block)">
                    <ElRadio value="all">全员</ElRadio>
                    <ElRadio value="custom">指定成员</ElRadio>
                  </ElRadioGroup>
                  <span v-if="block.member_scope === 'custom'" class="fp-block__hint">
                    已选 {{ block.iam_user_ids.length }} 人
                  </span>
                </div>

                <div v-if="block.member_scope === 'custom'" class="fp-block__members">
                  <div v-if="!accessMembers.length" class="fp-block__members-empty">
                    这套系统还没有「可见成员」，先在卡片的「可见成员」里加人，再回来指定。
                  </div>
                  <MemberTransfer
                    v-else
                    :model-value="block.iam_user_ids"
                    :candidates="accessMembers"
                    :dept-tree="deptTree"
                    :hide-super-admin="false"
                    left-title="可见成员"
                    right-title="本条权限成员"
                    empty-right-text="还没有指定成员"
                    empty-right-sub="从左侧可见成员里点选"
                    :height="300"
                    @update:model-value="onMembersChange(block, $event)"
                  />
                </div>
              </article>
            </div>
          </template>

          <div v-else-if="!loading" class="fp-empty fp-empty--center">
            <p class="fp-empty__title">左侧选择一张表单</p>
          </div>
        </section>
      </div>
    </div>

    <template #footer>
      <span v-if="dirty" class="fp__dirty">有未保存的改动</span>
      <ElButton @click="onClose">关闭</ElButton>
      <ElButton type="primary" :disabled="!current" :loading="saving" @click="save">保存当前表单权限</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.fp {
  display: flex;
  flex-direction: column;
  gap: 14px;

  &__notice {
    padding: 10px 14px;
    border-radius: 8px;
    border: 1px solid #e2e8f6;
    background: #f5f7ff;
    font-size: 13px;
    line-height: 1.55;
    color: #475569;
  }

  &__warn {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin-left: 8px;
    color: #d97706;
    font-weight: 600;
  }

  &__body {
    display: grid;
    grid-template-columns: 260px minmax(0, 1fr);
    gap: 14px;
    height: 520px;

    @media (max-width: 860px) {
      grid-template-columns: 1fr;
      height: auto;
    }
  }

  &__dirty {
    margin-right: auto;
    font-size: 12px;
    color: #d97706;
  }
}

.fp-tree {
  display: flex;
  flex-direction: column;
  min-height: 0;
  border-radius: 10px;
  border: 1px solid #e4eaf4;
  background: #ffffff;
  overflow: hidden;

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 10px 14px;
    border-bottom: 1px solid #eef2f8;
    background: #f8fafd;
    font-size: 13px;
    font-weight: 600;
    color: #1e293b;
  }

  &__count {
    padding: 1px 7px;
    border-radius: 999px;
    font-size: 11px;
    color: #64748b;
    background: #e2e8f0;
  }

  &__scroll {
    flex: 1;
    overflow-y: auto;
    padding: 6px;
  }

  &__empty {
    padding: 32px 12px;
    text-align: center;
    font-size: 13px;
    color: #94a3b8;
  }

  :deep(.el-tree-node__content) {
    height: 32px;
    border-radius: 6px;
  }

  :deep(.el-tree--highlight-current .el-tree-node.is-current > .el-tree-node__content) {
    background: #eef2ff;
  }
}

.fp-node {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
  flex: 1;
  padding-right: 6px;

  &__icon {
    flex-shrink: 0;
    color: #4f46e5;

    &--group {
      color: #94a3b8;
    }
  }

  &__name {
    font-size: 13px;
    color: #334155;
  }

  &.is-group &__name {
    font-weight: 600;
    color: #64748b;
  }

  &.is-active &__name {
    color: #4f46e5;
    font-weight: 600;
  }

  &__dot {
    width: 7px;
    height: 7px;
    margin-left: auto;
    flex-shrink: 0;
    border-radius: 50%;
    background: #f59e0b;

    &.is-ok {
      background: #10b981;
    }
  }
}

.fp-main {
  display: flex;
  flex-direction: column;
  min-height: 0;
  border-radius: 10px;
  border: 1px solid #e4eaf4;
  background: #ffffff;
  overflow: hidden;

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 10px 14px;
    border-bottom: 1px solid #eef2f8;
    background: #f8fafd;
  }

  &__title {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
  }

  &__kind {
    padding: 1px 7px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    color: #4f46e5;
    background: #e0e7ff;
  }

  &__name {
    font-size: 14px;
    font-weight: 600;
    color: #1e293b;
  }

  &__scroll {
    flex: 1;
    overflow-y: auto;
    padding: 12px 14px;
    display: flex;
    flex-direction: column;
    gap: 12px;
  }
}

.fp-block {
  border: 1px solid #e8edf5;
  border-radius: 10px;
  background: #fbfcff;

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 8px 12px;
    border-bottom: 1px solid #eef2f8;
  }

  &__index {
    font-size: 12px;
    font-weight: 600;
    color: #64748b;
  }

  &__row {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 8px 12px;
  }

  &__label {
    width: 64px;
    flex-shrink: 0;
    font-size: 13px;
    color: #475569;
  }

  &__select {
    width: 240px;
  }

  &__hint {
    font-size: 12px;
    color: #4f46e5;
  }

  &__members {
    padding: 4px 12px 12px;
  }

  &__members-empty {
    padding: 14px;
    border-radius: 8px;
    border: 1px dashed #fcd34d;
    background: #fffbeb;
    font-size: 13px;
    color: #92400e;
  }
}

.fp-empty {
  padding: 28px 12px;
  text-align: center;

  &--center {
    display: flex;
    align-items: center;
    justify-content: center;
    height: 100%;
  }

  &__title {
    margin: 0;
    font-size: 14px;
    font-weight: 600;
    color: #475569;
  }

  &__sub {
    margin: 6px 0 0;
    font-size: 12px;
    color: #94a3b8;
  }
}
</style>
