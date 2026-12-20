<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElMessage } from 'element-plus';
import {
  ArrowRight,
  Close,
  Delete,
  FolderOpened,
  Plus,
  Search,
  User,
  UserFilled,
} from '@element-plus/icons-vue';
import type { AiAclGrant, AiAclRole, AiCompanyMember } from '@/service/api/ai-system';
import {
  fetchAiAclCandidates,
  fetchAiAclGrants,
  replaceAiAclGrants,
  resolveAiSystemError,
} from '@/service/api/ai-system';
import { type OrgDeptNodeDto, fetchOrgDeptTree } from '@/service/api/org';
import StandardDialog from '@/components/common/standard-dialog.vue';

/**
 * AI 工作台的权限名单（左右双栏穿梭 + 左侧部门树形结构）。
 *
 * 左侧：未授权成员（按组织部门树分组，支持搜索筛选、全选加入、点部门整组加入、点击单个成员快速移到右侧）。
 * 右侧：已授权名单（支持切换「管理员 / 编辑 / 只读」角色、批量设角色、单个移除、清空）。
 * 企业超管天然是管理员，列在顶部只读展示。
 */
defineOptions({ name: 'AiSystemAclDialog' });

const emit = defineEmits<{ saved: [] }>();

type GrantRole = Exclude<AiAclRole, 'none'>;

interface GrantRow {
  user_id: number;
  role: GrantRole;
  display_name: string;
  department_name: string;
  mobile: string;
}

interface DeptTreeBranch {
  key: string;
  name: string;
  members: AiCompanyMember[];
  children: DeptTreeBranch[];
  totalCount: number;
}

const ROLE_OPTIONS: Array<{ value: GrantRole; label: string; tip: string }> = [
  { value: 'admin', label: '管理员', tip: '看、改、发布、专家库、权限名单' },
  { value: 'editor', label: '编辑', tip: '看、改、发布' },
  { value: 'viewer', label: '只读', tip: '只能看' },
];

const visible = ref(false);
const loading = ref(false);
const saving = ref(false);

const rows = ref<GrantRow[]>([]);
const superAdmins = ref<AiAclGrant[]>([]);
const candidates = ref<AiCompanyMember[]>([]);
const deptTreeRaw = ref<OrgDeptNodeDto[]>([]);

const leftKeyword = ref('');
const rightKeyword = ref('');
const defaultRole = ref<GrantRole>('editor');
const collapsedDepts = ref<Record<string, boolean>>({});

const memberMap = computed(() => {
  const map = new Map<number, AiCompanyMember>();
  candidates.value.forEach((m) => {
    if (m.user_id) map.set(m.user_id, m);
  });
  return map;
});

const takenIds = computed(() => new Set(rows.value.map((r) => r.user_id)));
const inheritedIds = computed(() => new Set(superAdmins.value.map((s) => s.user_id)));

/** 左侧可选的未授权成员（已过滤掉超管与已在右侧的成员，再按搜索词过滤） */
const availableMembers = computed(() => {
  const k = leftKeyword.value.trim().toLowerCase();
  return candidates.value.filter((m) => {
    if (!m.user_id || m.permission_level === 'super_admin') return false;
    if (takenIds.value.has(m.user_id) || inheritedIds.value.has(m.user_id)) return false;
    if (!k) return true;
    return (
      (m.display_name ?? '').toLowerCase().includes(k) ||
      (m.mobile ?? '').includes(k) ||
      (m.primary_department_name ?? '').toLowerCase().includes(k)
    );
  });
});

/** 全部未授权成员总数（不受搜索词影响，用来算全选状态） */
const totalAvailableCount = computed(() =>
  candidates.value.filter(
    (m) =>
      m.user_id &&
      m.permission_level !== 'super_admin' &&
      !takenIds.value.has(m.user_id) &&
      !inheritedIds.value.has(m.user_id),
  ).length,
);

function buildDeptBranches(
  nodes: OrgDeptNodeDto[],
  byDeptName: Map<string, AiCompanyMember[]>,
  usedNames: Set<string>,
): DeptTreeBranch[] {
  const out: DeptTreeBranch[] = [];
  for (const node of nodes) {
    const name = (node.name ?? '').trim();
    const direct = name && !usedNames.has(name) ? (byDeptName.get(name) ?? []) : [];
    if (name) usedNames.add(name);
    const children = Array.isArray(node.children)
      ? buildDeptBranches(node.children, byDeptName, usedNames)
      : [];
    const childTotal = children.reduce((acc, c) => acc + c.totalCount, 0);
    const totalCount = direct.length + childTotal;
    if (totalCount > 0) {
      out.push({
        key: `dept-${node.id}`,
        name: name || `部门 #${node.id}`,
        members: direct,
        children,
        totalCount,
      });
    }
  }
  return out;
}

/** 左侧按部门树组装：优先按组织架构树层级挂接，未归入树节点的部门与「未分配部门」排在后面 */
const leftTree = computed<DeptTreeBranch[]>(() => {
  const byDeptName = new Map<string, AiCompanyMember[]>();
  for (const m of availableMembers.value) {
    const dept = (m.primary_department_name ?? '').trim() || '未分配部门';
    const list = byDeptName.get(dept) ?? [];
    list.push(m);
    byDeptName.set(dept, list);
  }

  const usedNames = new Set<string>();
  const branches = deptTreeRaw.value.length
    ? buildDeptBranches(deptTreeRaw.value, byDeptName, usedNames)
    : [];

  for (const [deptName, list] of byDeptName.entries()) {
    if (!usedNames.has(deptName) && list.length) {
      branches.push({
        key: `group-${deptName}`,
        name: deptName,
        members: list,
        children: [],
        totalCount: list.length,
      });
    }
  }

  return branches;
});

/** 扁平化部门节点，方便模板渲染层级缩进（避免递归组件） */
interface FlatDeptSection {
  key: string;
  name: string;
  depth: number;
  members: AiCompanyMember[];
  allBranchMembers: AiCompanyMember[];
  totalCount: number;
}

function collectBranchMembers(b: DeptTreeBranch): AiCompanyMember[] {
  const all = [...b.members];
  for (const c of b.children) {
    all.push(...collectBranchMembers(c));
  }
  return all;
}

const flatSections = computed<FlatDeptSection[]>(() => {
  const out: FlatDeptSection[] = [];
  const walk = (list: DeptTreeBranch[], depth: number) => {
    for (const b of list) {
      out.push({
        key: b.key,
        name: b.name,
        depth,
        members: b.members,
        allBranchMembers: collectBranchMembers(b),
        totalCount: b.totalCount,
      });
      if (!collapsedDepts.value[b.key] && b.children.length) {
        walk(b.children, depth + 1);
      }
    }
  };
  walk(leftTree.value, 0);
  return out;
});

const filteredRows = computed(() => {
  const k = rightKeyword.value.trim().toLowerCase();
  if (!k) return rows.value;
  return rows.value.filter(
    (r) =>
      r.display_name.toLowerCase().includes(k) ||
      r.department_name.toLowerCase().includes(k) ||
      r.mobile.includes(k) ||
      String(r.user_id).includes(k),
  );
});

function toggleDept(key: string) {
  collapsedDepts.value[key] = !collapsedDepts.value[key];
}

function isCollapsed(key: string): boolean {
  return Boolean(collapsedDepts.value[key]);
}

function toGrantRow(m: AiCompanyMember, role: GrantRole): GrantRow {
  return {
    user_id: m.user_id,
    role,
    display_name: m.display_name || `用户 ${m.user_id}`,
    department_name: m.primary_department_name || '',
    mobile: m.mobile || '',
  };
}

/** 点击左侧单个成员：立即移入右侧授权名单 */
function addOne(m: AiCompanyMember) {
  if (!m.user_id || takenIds.value.has(m.user_id)) return;
  rows.value.push(toGrantRow(m, defaultRole.value));
}

/** 点击部门节点上的「整组加入」 */
function addBranch(members: AiCompanyMember[]) {
  const existing = takenIds.value;
  for (const m of members) {
    if (m.user_id && !existing.has(m.user_id)) {
      rows.value.push(toGrantRow(m, defaultRole.value));
      existing.add(m.user_id);
    }
  }
}

/** 左侧「全选加入」当前筛选出的全部未授权成员 */
function addAllFiltered() {
  addBranch(availableMembers.value);
}

/** 右侧点击移除单个成员（回到左侧树） */
function removeByUserId(userId: number) {
  const idx = rows.value.findIndex((r) => r.user_id === userId);
  if (idx >= 0) rows.value.splice(idx, 1);
}

/** 右侧清空全部已授权成员 */
function clearAllRight() {
  rows.value = [];
}

/** 右侧一键把当前筛选的已授权成员统一设为某角色 */
function applyRoleToAll(role: GrantRole) {
  const visibleIds = new Set(filteredRows.value.map((r) => r.user_id));
  rows.value.forEach((r) => {
    if (visibleIds.has(r.user_id)) r.role = role;
  });
}

function enrichRow(g: AiAclGrant): GrantRow {
  const m = memberMap.value.get(g.user_id);
  return {
    user_id: g.user_id,
    role: g.role,
    display_name: g.display_name || m?.display_name || `用户 ${g.user_id}`,
    department_name: m?.primary_department_name || '',
    mobile: m?.mobile || '',
  };
}

async function open() {
  visible.value = true;
  loading.value = true;
  leftKeyword.value = '';
  rightKeyword.value = '';
  collapsedDepts.value = {};
  try {
    const [view, members, deptTree] = await Promise.all([
      fetchAiAclGrants(),
      fetchAiAclCandidates(),
      fetchOrgDeptTree(false).catch(() => [] as OrgDeptNodeDto[]),
    ]);
    candidates.value = members;
    deptTreeRaw.value = deptTree;
    superAdmins.value = view.super_admins;
    rows.value = view.grants.map(enrichRow);
  } catch (error) {
    ElMessage.error(resolveAiSystemError(error, '加载权限名单失败'));
    visible.value = false;
  } finally {
    loading.value = false;
  }
}

async function save() {
  saving.value = true;
  try {
    await replaceAiAclGrants(
      rows.value.map((r) => ({
        user_id: r.user_id,
        role: r.role,
        display_name: r.display_name || null,
      })),
    );
    ElMessage.success('权限名单已保存');
    emit('saved');
    visible.value = false;
  } catch (error) {
    ElMessage.error(resolveAiSystemError(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="AI 系统权限设置"
    width="880px"
    :show-fullscreen="false"
    :close-on-click-modal="false"
  >
    <div v-loading="loading" class="acl">
      <div class="acl__notice">
        这里管的是「谁能进 AI 系统设置、谁能改、谁能发布」。企业超管天然是管理员。
        系统发布到 CUBE 之后，对哪些员工可见请在每张系统卡片的「可见成员」里设置。
      </div>

      <div v-if="superAdmins.length" class="acl__super">
        <span class="acl__super-label">企业超管（天然管理员，不可修改）</span>
        <div class="acl__super-tags">
          <span v-for="s in superAdmins" :key="s.user_id" class="acl__super-tag">
            <ElIcon :size="13"><UserFilled /></ElIcon>
            <span>{{ s.display_name || `用户 ${s.user_id}` }}</span>
          </span>
        </div>
      </div>

      <div class="acl__transfer">
        <!-- 左侧：未授权成员（部门树形结构 + 搜索 + 全选 + 单击快速右移） -->
        <section class="acl-pane">
          <header class="acl-pane__head">
            <div class="acl-pane__title-wrap">
              <span class="acl-pane__title">未授权成员</span>
              <span class="acl-pane__count">{{ availableMembers.length }} / {{ totalAvailableCount }}</span>
            </div>
            <div class="acl-pane__actions">
              <span class="acl-pane__role-hint">移入默认角色：</span>
              <ElSelect v-model="defaultRole" size="small" class="acl-pane__role-select">
                <ElOption v-for="o in ROLE_OPTIONS" :key="o.value" :value="o.value" :label="o.label" />
              </ElSelect>
              <ElButton
                link
                type="primary"
                size="small"
                :disabled="!availableMembers.length"
                @click="addAllFiltered"
              >
                全选加入
              </ElButton>
            </div>
          </header>

          <div class="acl-pane__search">
            <ElInput
              v-model="leftKeyword"
              clearable
              size="small"
              placeholder="筛选姓名、部门或手机号…"
            >
              <template #prefix>
                <ElIcon><Search /></ElIcon>
              </template>
            </ElInput>
          </div>

          <div class="acl-pane__body">
            <template v-if="flatSections.length">
              <div
                v-for="sec in flatSections"
                :key="sec.key"
                class="acl-tree-group"
                :style="{ '--depth': sec.depth }"
              >
                <div class="acl-tree-dept" @click="toggleDept(sec.key)">
                  <span class="acl-tree-dept__caret" :class="{ 'is-collapsed': isCollapsed(sec.key) }">
                    ▾
                  </span>
                  <ElIcon :size="15" class="acl-tree-dept__icon"><FolderOpened /></ElIcon>
                  <span class="acl-tree-dept__name truncate">{{ sec.name }}</span>
                  <span class="acl-tree-dept__badge">{{ sec.totalCount }}</span>
                  <button
                    type="button"
                    class="acl-tree-dept__add-all"
                    title="将该部门下全部成员加入右侧"
                    @click.stop="addBranch(sec.allBranchMembers)"
                  >
                    <ElIcon :size="12"><Plus /></ElIcon>
                    <span>全选部门</span>
                  </button>
                </div>

                <div v-show="!isCollapsed(sec.key)" class="acl-tree-members">
                  <button
                    v-for="m in sec.members"
                    :key="m.user_id"
                    type="button"
                    class="acl-member-row"
                    title="点击即可移入右侧授权名单"
                    @click="addOne(m)"
                  >
                    <span class="acl-member-row__avatar">
                      {{ (m.display_name || '用').trim().charAt(0) }}
                    </span>
                    <span class="acl-member-row__main">
                      <span class="acl-member-row__name truncate">
                        {{ m.display_name || `用户 ${m.user_id}` }}
                      </span>
                      <span class="acl-member-row__meta truncate">
                        {{ [m.primary_department_name, m.mobile].filter(Boolean).join(' · ') || `#${m.user_id}` }}
                      </span>
                    </span>
                    <span class="acl-member-row__move">
                      <span>授权</span>
                      <ElIcon :size="13"><ArrowRight /></ElIcon>
                    </span>
                  </button>
                </div>
              </div>
            </template>

            <div v-else class="acl-pane__empty">
              <ElIcon :size="28" class="acl-pane__empty-icon"><User /></ElIcon>
              <p>{{ leftKeyword.trim() ? '没有匹配的未授权成员' : '全部成员均已在授权名单中' }}</p>
            </div>
          </div>
        </section>

        <!-- 右侧：已授权名单（可改角色、点击移除） -->
        <section class="acl-pane acl-pane--right">
          <header class="acl-pane__head">
            <div class="acl-pane__title-wrap">
              <span class="acl-pane__title">已授权名单</span>
              <span class="acl-pane__count is-primary">{{ rows.length }}</span>
            </div>
            <div class="acl-pane__actions">
              <ElDropdown
                v-if="rows.length > 1"
                trigger="click"
                @command="(r: GrantRole) => applyRoleToAll(r)"
              >
                <ElButton link type="primary" size="small">批量设角色</ElButton>
                <template #dropdown>
                  <ElDropdownMenu>
                    <ElDropdownItem v-for="o in ROLE_OPTIONS" :key="o.value" :command="o.value">
                      全部设为「{{ o.label }}」（{{ o.tip }}）
                    </ElDropdownItem>
                  </ElDropdownMenu>
                </template>
              </ElDropdown>
              <ElButton
                link
                type="danger"
                size="small"
                :disabled="!rows.length"
                @click="clearAllRight"
              >
                <ElIcon class="mr-2px"><Delete /></ElIcon>
                清空
              </ElButton>
            </div>
          </header>

          <div class="acl-pane__search">
            <ElInput
              v-model="rightKeyword"
              clearable
              size="small"
              placeholder="筛选已授权成员…"
            >
              <template #prefix>
                <ElIcon><Search /></ElIcon>
              </template>
            </ElInput>
          </div>

          <div class="acl-pane__body">
            <template v-if="filteredRows.length">
              <div v-for="row in filteredRows" :key="row.user_id" class="acl-grant-row">
                <span class="acl-member-row__avatar is-granted">
                  {{ (row.display_name || '用').trim().charAt(0) }}
                </span>
                <div class="acl-grant-row__info">
                  <div class="acl-grant-row__name-line">
                    <span class="acl-grant-row__name truncate">{{ row.display_name }}</span>
                    <span class="acl-grant-row__id">#{{ row.user_id }}</span>
                  </div>
                  <span v-if="row.department_name || row.mobile" class="acl-grant-row__meta truncate">
                    {{ [row.department_name, row.mobile].filter(Boolean).join(' · ') }}
                  </span>
                </div>

                <ElSelect v-model="row.role" size="small" class="acl-grant-row__role">
                  <ElOption v-for="o in ROLE_OPTIONS" :key="o.value" :value="o.value" :label="o.label">
                    <span>{{ o.label }}</span>
                    <span class="ml-8px text-12px text-[var(--el-text-color-placeholder)]">{{ o.tip }}</span>
                  </ElOption>
                </ElSelect>

                <button
                  type="button"
                  class="acl-grant-row__remove"
                  title="点击移回左侧（取消授权）"
                  @click="removeByUserId(row.user_id)"
                >
                  <ElIcon :size="14"><Close /></ElIcon>
                </button>
              </div>
            </template>

            <div v-else class="acl-pane__empty">
              <ElIcon :size="28" class="acl-pane__empty-icon"><User /></ElIcon>
              <p>{{ rows.length ? '没有匹配的已授权成员' : '还没有授权任何人，只有企业超管能进' }}</p>
              <span v-if="!rows.length" class="acl-pane__empty-sub">点击左侧成员或「全选加入」即可快速授权</span>
            </div>
          </div>
        </section>
      </div>
    </div>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.acl {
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

  &__super {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    padding: 10px 14px;
    border-radius: 8px;
    border: 1px solid #e6ebf5;
    background: #fbfcff;

    &-label {
      font-size: 12px;
      font-weight: 500;
      color: #64748b;
    }

    &-tags {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
    }

    &-tag {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      padding: 3px 10px;
      border-radius: 999px;
      border: 1px solid #bbf7d0;
      background: #ecfdf5;
      font-size: 12px;
      font-weight: 600;
      color: #059669;
    }
  }

  &__transfer {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 14px;
    min-height: 410px;

    @media (max-width: 768px) {
      grid-template-columns: 1fr;
    }
  }
}

.acl-pane {
  display: flex;
  flex-direction: column;
  height: 420px;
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

  &__title-wrap {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  &__title {
    font-size: 13px;
    font-weight: 600;
    color: #1e293b;
  }

  &__count {
    padding: 1px 7px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 600;
    color: #64748b;
    background: #e2e8f0;

    &.is-primary {
      color: #4f46e5;
      background: #e0e7ff;
    }
  }

  &__actions {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  &__role-hint {
    font-size: 12px;
    color: #64748b;
  }

  &__role-select {
    width: 86px;
  }

  &__search {
    padding: 8px 12px;
    border-bottom: 1px solid #f1f5f9;
  }

  &__body {
    flex: 1;
    overflow-y: auto;
    padding: 6px 8px;
  }

  &__empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    height: 100%;
    padding: 24px 12px;
    text-align: center;
    color: #94a3b8;

    &-icon {
      margin-bottom: 8px;
      color: #cbd5e1;
    }

    p {
      margin: 0;
      font-size: 13px;
      color: #64748b;
    }

    &-sub {
      margin-top: 4px;
      font-size: 12px;
      color: #94a3b8;
    }
  }
}

.acl-tree-group {
  margin-bottom: 4px;
}

.acl-tree-dept {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 6px 8px;
  padding-left: calc(8px + var(--depth, 0) * 14px);
  border-radius: 7px;
  cursor: pointer;
  user-select: none;
  transition: background 0.14s ease;

  &:hover {
    background: #f1f5f9;

    .acl-tree-dept__add-all {
      opacity: 1;
    }
  }

  &__caret {
    display: inline-block;
    width: 12px;
    font-size: 12px;
    color: #64748b;
    transition: transform 0.15s ease;

    &.is-collapsed {
      transform: rotate(-90deg);
    }
  }

  &__icon {
    color: #4f46e5;
    flex-shrink: 0;
  }

  &__name {
    font-size: 13px;
    font-weight: 600;
    color: #334155;
  }

  &__badge {
    padding: 0 6px;
    border-radius: 999px;
    font-size: 11px;
    color: #64748b;
    background: #f1f5f9;
  }

  &__add-all {
    display: inline-flex;
    align-items: center;
    gap: 2px;
    margin-left: auto;
    padding: 2px 8px;
    border: 1px solid #c7d2fe;
    border-radius: 999px;
    background: #eef2ff;
    font-size: 11px;
    font-weight: 500;
    color: #4f46e5;
    cursor: pointer;
    opacity: 0.78;
    transition: all 0.15s ease;

    &:hover {
      background: #4f46e5;
      border-color: #4f46e5;
      color: #ffffff;
    }
  }
}

.acl-tree-members {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding-left: calc(18px + var(--depth, 0) * 14px);
}

.acl-member-row {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  padding: 6px 10px;
  border: 1px solid transparent;
  border-radius: 8px;
  background: transparent;
  text-align: left;
  cursor: pointer;
  transition: all 0.14s ease;

  &:hover {
    border-color: #dbe3f8;
    background: #f5f7ff;

    .acl-member-row__move {
      opacity: 1;
      transform: translateX(0);
    }
  }

  &__avatar {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    flex-shrink: 0;
    border-radius: 8px;
    font-size: 12px;
    font-weight: 600;
    color: #4f46e5;
    background: #eef2ff;

    &.is-granted {
      color: #059669;
      background: #ecfdf5;
    }
  }

  &__main {
    display: flex;
    flex-direction: column;
    min-width: 0;
    flex: 1;
  }

  &__name {
    font-size: 13px;
    font-weight: 500;
    color: #1e293b;
  }

  &__meta {
    font-size: 11px;
    color: #94a3b8;
  }

  &__move {
    display: inline-flex;
    align-items: center;
    gap: 2px;
    flex-shrink: 0;
    font-size: 12px;
    font-weight: 500;
    color: #4f46e5;
    opacity: 0;
    transform: translateX(-3px);
    transition: all 0.14s ease;
  }
}

.acl-grant-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 7px 10px;
  margin-bottom: 4px;
  border-radius: 8px;
  border: 1px solid #eef2f8;
  background: #fbfcff;
  transition: border-color 0.14s ease, background 0.14s ease;

  &:hover {
    border-color: #dbe3f8;
    background: #ffffff;
  }

  &__info {
    display: flex;
    flex-direction: column;
    min-width: 0;
    flex: 1;
  }

  &__name-line {
    display: flex;
    align-items: center;
    gap: 6px;
  }

  &__name {
    font-size: 13px;
    font-weight: 600;
    color: #1e293b;
  }

  &__id {
    font-size: 11px;
    color: #94a3b8;
  }

  &__meta {
    font-size: 11px;
    color: #64748b;
  }

  &__role {
    width: 104px;
    flex-shrink: 0;
  }

  &__remove {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px;
    height: 26px;
    flex-shrink: 0;
    border: 0;
    border-radius: 6px;
    color: #94a3b8;
    background: transparent;
    cursor: pointer;
    transition: color 0.14s ease, background 0.14s ease;

    &:hover {
      color: #ef4444;
      background: #fef2f2;
    }
  }
}
</style>
