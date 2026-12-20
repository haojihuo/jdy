<script setup lang="ts">
import { useRouter } from 'vue-router';
import { ElIcon } from 'element-plus';
import { ArrowRight, Checked, DocumentCopy, EditPen, List } from '@element-plus/icons-vue';

/**
 * 首页审批四格（overlay 覆盖上游 approval-apps.vue）：
 * 横向排列 4 张独立紧凑白色卡片（我的待办 / 我发起的 / 我的已办 / 抄送我的），
 * 淡色图标底座 + 清晰标题 + 醒目数字 + 右侧进入箭头。
 */
defineOptions({ name: 'HomeApprovalApps' });

export interface ApprovalCounts {
  todo: number | null;
  initiated: number | null;
  done: number | null;
  cc: number | null;
}

const props = defineProps<{
  todoCount?: number | null;
  counts?: Partial<ApprovalCounts>;
}>();

interface AppItem {
  key: keyof ApprovalCounts;
  title: string;
  route: string;
  color: string;
  tint: string;
  highlight?: boolean;
  icon: typeof List;
}

const router = useRouter();

const apps: AppItem[] = [
  {
    key: 'todo',
    title: '我的待办',
    route: '/approval-app/todo',
    color: '#10b981',
    tint: '#ecfdf5',
    highlight: true,
    icon: List,
  },
  {
    key: 'initiated',
    title: '我发起的',
    route: '/approval-app/initiated',
    color: '#3b82f6',
    tint: '#eff6ff',
    icon: EditPen,
  },
  {
    key: 'done',
    title: '我的已办',
    route: '/approval-app/done',
    color: '#4f46e5',
    tint: '#eef2ff',
    highlight: true,
    icon: Checked,
  },
  {
    key: 'cc',
    title: '抄送我的',
    route: '/approval-app/cc',
    color: '#06b6d4',
    tint: '#ecfeff',
    icon: DocumentCopy,
  },
];

function rawCountOf(key: keyof ApprovalCounts): number | null | undefined {
  const fromMap = props.counts?.[key];
  if (fromMap !== undefined) return fromMap;
  if (key === 'todo') return props.todoCount;
  return null;
}

function countOf(key: keyof ApprovalCounts): string {
  const raw = rawCountOf(key);
  if (raw === null || raw === undefined) return '—';
  return String(raw);
}

function isAccentCount(item: AppItem): boolean {
  const raw = rawCountOf(item.key);
  return Boolean(item.highlight && typeof raw === 'number' && raw > 0);
}

function open(route: string): void {
  router.push(route);
}
</script>

<template>
  <section class="approval-row">
    <button
      v-for="item in apps"
      :key="item.key"
      type="button"
      class="approval-card"
      :class="{ 'is-todo': item.key === 'todo' && (counts?.todo ?? todoCount ?? 0) > 0 }"
      :style="{ '--accent': item.color, '--tint': item.tint }"
      @click="open(item.route)"
    >
      <span class="approval-card__icon">
        <ElIcon :size="22">
          <component :is="item.icon" />
        </ElIcon>
      </span>
      <span class="approval-card__main">
        <span class="approval-card__title">{{ item.title }}</span>
        <strong class="approval-card__num" :class="{ 'is-accent': isAccentCount(item) }">
          {{ countOf(item.key) }}
        </strong>
      </span>
      <ElIcon class="approval-card__arrow" :size="15">
        <ArrowRight />
      </ElIcon>
    </button>
  </section>
</template>

<style scoped lang="scss">
.approval-row {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 20px;

  @media (max-width: 992px) {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  @media (max-width: 576px) {
    grid-template-columns: 1fr;
  }
}

.approval-card {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 18px 20px;
  border: 1px solid #e6ebf5;
  border-radius: 12px;
  background: #ffffff;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);
  text-align: left;
  cursor: pointer;
  transition: transform 0.16s ease, border-color 0.16s ease, box-shadow 0.16s ease;

  &:hover {
    transform: translateY(-1px);
    border-color: color-mix(in srgb, var(--accent) 42%, #e6ebf5);
    box-shadow: 0 6px 16px rgba(30, 41, 59, 0.06);
  }

  &__icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 44px;
    height: 44px;
    flex-shrink: 0;
    border-radius: 10px;
    color: var(--accent);
    background: var(--tint);
  }

  &__main {
    display: flex;
    flex-direction: column;
    gap: 2px;
    flex: 1;
    min-width: 0;
  }

  &__title {
    font-size: 13px;
    font-weight: 500;
    color: #475569;
  }

  &__num {
    font-size: 24px;
    font-weight: 700;
    line-height: 1.15;
    color: #1e293b;
    font-variant-numeric: tabular-nums;

    &.is-accent {
      color: var(--accent);
    }
  }

  &__arrow {
    flex-shrink: 0;
    color: #64748b; /* 审计 Z-181：slate-400 在白底只有 2.56:1，提到 slate-500（4.76:1） */
    transition: transform 0.16s ease, color 0.16s ease;
  }

  &:hover &__arrow {
    transform: translateX(2px);
    color: var(--accent);
  }
}
</style>
