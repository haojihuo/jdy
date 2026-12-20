<script setup lang="ts">
import { computed, ref } from 'vue';
import { ArrowRight, Close, Delete, FolderOpened, Plus, Search, User } from '@element-plus/icons-vue';
import type { AiCompanyMember } from '@/service/api/ai-system';
import type { OrgDeptNodeDto } from '@/service/api/org';

/**
 * 通用的「左：未授权（按部门树分组） / 右：已授权」成员穿梭框。
 *
 * 只负责把一组 iam id 选出来，数据由父组件给：候选成员（/acl/candidates）与部门树
 * （/org/departments/tree）。可见成员、表单权限成员、后面再有类似的选人场景都用它，
 * 保证三处交互与样式一致：左侧筛选 / 全选加入 / 按部门全选，点一下即移动。
 */
defineOptions({ name: 'AiMemberTransfer' });

const props = withDefaults(
  defineProps<{
    modelValue: number[];
    candidates: AiCompanyMember[];
    deptTree?: OrgDeptNodeDto[];
    /** 企业超管天然有权限的场景不要让他出现在左侧 */
    hideSuperAdmin?: boolean;
    leftTitle?: string;
    rightTitle?: string;
    emptyRightText?: string;
    emptyRightSub?: string;
    /** 两栏高度（px） */
    height?: number;
  }>(),
  {
    deptTree: () => [],
    hideSuperAdmin: true,
    leftTitle: '未授权成员',
    rightTitle: '已授权成员',
    emptyRightText: '还没有选择成员',
    emptyRightSub: '点击左侧成员或「全选加入」即可快速授权',
    height: 410,
  },
);

const emit = defineEmits<{ (e: 'update:modelValue', value: number[]): void }>();

interface DeptTreeBranch {
  key: string;
  name: string;
  members: AiCompanyMember[];
  children: DeptTreeBranch[];
  totalCount: number;
}

interface FlatDeptSection {
  key: string;
  name: string;
  depth: number;
  members: AiCompanyMember[];
  allBranchMembers: AiCompanyMember[];
  totalCount: number;
}

const leftKeyword = ref('');
const rightKeyword = ref('');
const collapsedDepts = ref<Record<string, boolean>>({});

const selectedSet = computed(() => new Set(props.modelValue));

function matches(m: AiCompanyMember, k: string): boolean {
  if (!k) return true;
  return (
    (m.display_name ?? '').toLowerCase().includes(k) ||
    (m.mobile ?? '').includes(k) ||
    (m.primary_department_name ?? '').toLowerCase().includes(k)
  );
}

function isCandidateVisible(m: AiCompanyMember): boolean {
  if (props.hideSuperAdmin && m.permission_level === 'super_admin') return false;
  return !selectedSet.value.has(m.id);
}

const availableMembers = computed(() => {
  const k = leftKeyword.value.trim().toLowerCase();
  return props.candidates.filter((m) => isCandidateVisible(m) && matches(m, k));
});

const totalAvailableCount = computed(() => props.candidates.filter(isCandidateVisible).length);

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
    const children = Array.isArray(node.children) ? buildDeptBranches(node.children, byDeptName, usedNames) : [];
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

const leftTree = computed<DeptTreeBranch[]>(() => {
  const byDeptName = new Map<string, AiCompanyMember[]>();
  for (const m of availableMembers.value) {
    const dept = (m.primary_department_name ?? '').trim() || '未分配部门';
    const list = byDeptName.get(dept) ?? [];
    list.push(m);
    byDeptName.set(dept, list);
  }

  const usedNames = new Set<string>();
  const branches = props.deptTree.length ? buildDeptBranches(props.deptTree, byDeptName, usedNames) : [];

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

const selectedMembers = computed(() => {
  const byId = new Map(props.candidates.map((m) => [m.id, m]));
  const k = rightKeyword.value.trim().toLowerCase();
  return props.modelValue
    .map(
      (id) =>
        byId.get(id) ?? {
          id,
          user_id: id,
          display_name: `成员 ${id}`,
          permission_level: null,
          mobile: null,
          primary_department_name: null,
        },
    )
    .filter((m) => matches(m, k));
});

function toggleDept(key: string) {
  collapsedDepts.value[key] = !collapsedDepts.value[key];
}

function isCollapsed(key: string): boolean {
  return Boolean(collapsedDepts.value[key]);
}

function addOne(m: AiCompanyMember) {
  if (!selectedSet.value.has(m.id)) {
    emit('update:modelValue', [...props.modelValue, m.id]);
  }
}

function addBranch(members: AiCompanyMember[]) {
  const ids = new Set(props.modelValue);
  members.forEach((m) => ids.add(m.id));
  emit('update:modelValue', [...ids]);
}

function addAllFiltered() {
  addBranch(availableMembers.value);
}

function removeOne(id: number) {
  emit(
    'update:modelValue',
    props.modelValue.filter((x) => x !== id),
  );
}

function clearAllRight() {
  emit('update:modelValue', []);
}

function metaOf(m: AiCompanyMember): string {
  return [m.primary_department_name, m.mobile].filter(Boolean).join(' · ') || `#${m.id}`;
}

/** 弹窗重新打开时清掉筛选与折叠状态 */
function reset() {
  leftKeyword.value = '';
  rightKeyword.value = '';
  collapsedDepts.value = {};
}

defineExpose({ reset });
</script>

<template>
  <div class="mt" :style="{ '--mt-height': `${height}px` }">
    <!-- 左侧：未授权（按部门树分组） -->
    <section class="mt-pane">
      <header class="mt-pane__head">
        <div class="mt-pane__title-wrap">
          <span class="mt-pane__title">{{ leftTitle }}</span>
          <span class="mt-pane__count">{{ availableMembers.length }} / {{ totalAvailableCount }}</span>
        </div>
        <ElButton link type="primary" size="small" :disabled="!availableMembers.length" @click="addAllFiltered">
          全选加入
        </ElButton>
      </header>

      <div class="mt-pane__search">
        <ElInput v-model="leftKeyword" clearable size="small" placeholder="筛选姓名、部门或手机号…">
          <template #prefix>
            <ElIcon><Search /></ElIcon>
          </template>
        </ElInput>
      </div>

      <div class="mt-pane__body">
        <template v-if="flatSections.length">
          <div v-for="sec in flatSections" :key="sec.key" class="mt-tree-group" :style="{ '--depth': sec.depth }">
            <div class="mt-tree-dept" @click="toggleDept(sec.key)">
              <span class="mt-tree-dept__caret" :class="{ 'is-collapsed': isCollapsed(sec.key) }">▾</span>
              <ElIcon :size="15" class="mt-tree-dept__icon"><FolderOpened /></ElIcon>
              <span class="mt-tree-dept__name truncate">{{ sec.name }}</span>
              <span class="mt-tree-dept__badge">{{ sec.totalCount }}</span>
              <button type="button" class="mt-tree-dept__add-all" @click.stop="addBranch(sec.allBranchMembers)">
                <ElIcon :size="12"><Plus /></ElIcon>
                <span>全选部门</span>
              </button>
            </div>

            <div v-show="!isCollapsed(sec.key)" class="mt-tree-members">
              <button
                v-for="m in sec.members"
                :key="m.id"
                type="button"
                class="mt-member-row"
                title="点击即可移入右侧"
                @click="addOne(m)"
              >
                <span class="mt-member-row__avatar">{{ (m.display_name || '成').trim().charAt(0) }}</span>
                <span class="mt-member-row__main">
                  <span class="mt-member-row__name truncate">{{ m.display_name || `成员 ${m.id}` }}</span>
                  <span class="mt-member-row__meta truncate">{{ metaOf(m) }}</span>
                </span>
                <span class="mt-member-row__move">
                  <span>加入</span>
                  <ElIcon :size="13"><ArrowRight /></ElIcon>
                </span>
              </button>
            </div>
          </div>
        </template>

        <div v-else class="mt-pane__empty">
          <ElIcon :size="28" class="mt-pane__empty-icon"><User /></ElIcon>
          <p>{{ leftKeyword.trim() ? '没有匹配的成员' : '全部成员均已在右侧' }}</p>
        </div>
      </div>
    </section>

    <!-- 右侧：已授权（点击即可移回左侧） -->
    <section class="mt-pane mt-pane--right">
      <header class="mt-pane__head">
        <div class="mt-pane__title-wrap">
          <span class="mt-pane__title">{{ rightTitle }}</span>
          <span class="mt-pane__count is-primary">{{ modelValue.length }}</span>
        </div>
        <ElButton link type="danger" size="small" :disabled="!modelValue.length" @click="clearAllRight">
          <ElIcon class="mr-2px"><Delete /></ElIcon>
          清空
        </ElButton>
      </header>

      <div class="mt-pane__search">
        <ElInput v-model="rightKeyword" clearable size="small" placeholder="筛选已选成员…">
          <template #prefix>
            <ElIcon><Search /></ElIcon>
          </template>
        </ElInput>
      </div>

      <div class="mt-pane__body">
        <template v-if="selectedMembers.length">
          <button
            v-for="m in selectedMembers"
            :key="m.id"
            type="button"
            class="mt-member-row is-selected"
            title="点击即可移回左侧"
            @click="removeOne(m.id)"
          >
            <span class="mt-member-row__avatar is-granted">{{ (m.display_name || '成').trim().charAt(0) }}</span>
            <span class="mt-member-row__main">
              <span class="mt-member-row__name truncate">{{ m.display_name || `成员 ${m.id}` }}</span>
              <span class="mt-member-row__meta truncate">{{ metaOf(m) }}</span>
            </span>
            <span class="mt-member-row__remove">
              <ElIcon :size="14"><Close /></ElIcon>
            </span>
          </button>
        </template>

        <div v-else class="mt-pane__empty">
          <ElIcon :size="28" class="mt-pane__empty-icon"><User /></ElIcon>
          <p>{{ modelValue.length ? '没有匹配的已选成员' : emptyRightText }}</p>
          <span v-if="!modelValue.length && emptyRightSub" class="mt-pane__empty-sub">{{ emptyRightSub }}</span>
        </div>
      </div>
    </section>
  </div>
</template>

<style scoped lang="scss">
.mt {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: 14px;

  @media (max-width: 768px) {
    grid-template-columns: 1fr;
  }
}

.mt-pane {
  display: flex;
  flex-direction: column;
  height: var(--mt-height, 410px);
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

.mt-tree-group {
  margin-bottom: 4px;
}

.mt-tree-dept {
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

    .mt-tree-dept__add-all {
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

.mt-tree-members {
  display: flex;
  flex-direction: column;
  gap: 2px;
  padding-left: calc(18px + var(--depth, 0) * 14px);
}

.mt-member-row {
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

    .mt-member-row__move {
      opacity: 1;
      transform: translateX(0);
    }
  }

  &.is-selected {
    margin-bottom: 3px;
    border-color: #eef2f8;
    background: #fbfcff;

    &:hover {
      border-color: #fecaca;
      background: #fff5f5;

      .mt-member-row__remove {
        color: #ef4444;
      }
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

  &__remove {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    flex-shrink: 0;
    color: #94a3b8;
    transition: color 0.14s ease;
  }
}
</style>
