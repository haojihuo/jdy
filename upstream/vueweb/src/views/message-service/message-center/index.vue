<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { ElMessage, ElMessageBox } from 'element-plus';
import { Search } from '@element-plus/icons-vue';
import { useAuthStore } from '@/store/modules/auth';
import { useMessageStore } from '../stores/message';
import type { MyMessageAttentionFilter, MyMessageOriginFilter } from '../api';
import { isMessageOpened, isMessagePendingConfirm } from '../types/message';
import { resolvePushLevel } from '../shared/push-level';
import { navigateActionUrl } from '../shared/navigate-action-url';
import { mqttRuntimeHint, mqttRuntimeStatus } from '../modules/mqtt';
import DetailDialog, { type MessageItem } from './detail-dialog.vue';

defineOptions({ name: 'MessageServiceMessageCenter' });

type MessageCategory = 'all' | 'platform' | 'internal';
type ReadFilter = 'all' | 'unread' | 'pending';

const sidebarWidth = ref(280);
const minSidebarWidth = 280;
const maxSidebarWidth = 460;
const isResizing = ref(false);

const readFilterOptions = [
  { label: '全部', value: 'all' as const },
  { label: '未读', value: 'unread' as const },
  { label: '待确认', value: 'pending' as const },
];

const timeFilterOptions = [
  { label: '全部时间', value: 'all' },
  { label: '近 7 天', value: '7d' },
  { label: '近 30 天', value: '30d' },
];

const authStore = useAuthStore();
const messageStore = useMessageStore();
const {
  messages: messageList,
  inboxLoading,
  inboxError,
  inboxTotal,
  originTotals,
  serverBadge,
  originBadges,
} = storeToRefs(messageStore);

const activeCategory = ref<MessageCategory>('all');
const readFilter = ref<ReadFilter>('all');
const timeFilter = ref('all');
const keyword = ref('');
const currentPage = ref(1);
const pageSize = ref(20);
const detailVisible = ref(false);
const currentMessage = ref<MessageItem | null>(null);
const router = useRouter();
let keywordTimer: ReturnType<typeof setTimeout> | null = null;

const inboxEmptyHint = computed(() => mqttRuntimeHint(mqttRuntimeStatus.value));
const inboxEmptyDescription = computed(() => {
  if (inboxError.value) return inboxError.value;
  if (activeCategory.value !== 'all' && readFilter.value === 'pending') {
    return '当前分类下没有待确认消息';
  }
  if (activeCategory.value !== 'all' && readFilter.value === 'unread') {
    return '当前分类下没有未读消息';
  }
  if (activeCategory.value === 'all' && readFilter.value === 'pending') {
    return '暂无需要确认的消息（已按推送配置的确认机制过滤）';
  }
  if (activeCategory.value === 'all' && readFilter.value === 'unread') {
    return '暂无未读消息';
  }
  const mqttLine = inboxEmptyHint.value;
  if (mqttLine) return mqttLine;
  return '有新消息时会显示在这里，也可点击刷新同步';
});

function mapOrigin(category: MessageCategory): MyMessageOriginFilter {
  if (category === 'platform') return 'platform';
  if (category === 'internal') return 'company';
  return 'all';
}

function mapAttention(filter: ReadFilter): MyMessageAttentionFilter {
  // 未读 / 待确认：直传服务端 attention（现网已支持 unread_only）
  if (filter === 'unread') return 'unread_only';
  if (filter === 'pending') return 'pending_confirm';
  return 'all';
}

function mapDays(filter: string): number | undefined {
  if (filter === '7d') return 7;
  if (filter === '30d') return 30;
  return undefined;
}

async function reloadInbox(options?: { refreshOrigins?: boolean }) {
  const adminId = String(authStore.userInfo.userId || '').trim();
  if (!adminId) return;
  await messageStore.loadInboxFromServer({
    adminId,
    companyCid: authStore.userInfo.companyId,
    refreshOrigins: options?.refreshOrigins,
    query: {
      page: currentPage.value,
      pageSize: pageSize.value,
      origin: mapOrigin(activeCategory.value),
      attention: mapAttention(readFilter.value),
      days: mapDays(timeFilter.value),
      keyword: keyword.value.trim() || undefined,
    },
  });
}

onMounted(() => {
  reloadInbox({ refreshOrigins: true }).catch(() => undefined);
});

/** 当前页即服务端结果，不再前端二次切片 */
const paginatedMessageList = computed(() => messageList.value);
/**
 * 底栏总数：与侧栏同口径（store 已按当前分类写入 inboxTotal）。
 * 全部×全部时优先侧栏 all，避免列表接口 total 虚高。
 */
const totalCount = computed(() => {
  if (readFilter.value !== 'all') return inboxTotal.value;
  if (activeCategory.value === 'platform') return originTotals.value.platform;
  if (activeCategory.value === 'internal') return originTotals.value.company;
  if (originTotals.value.all > 0) return originTotals.value.all;
  return inboxTotal.value;
});

const detailMessage = computed(() => {
  if (!currentMessage.value) return null;
  return (
    messageList.value.find((item) => item.id === currentMessage.value?.id) ?? currentMessage.value
  );
});

watch(totalCount, (count) => {
  const maxPage = Math.max(1, Math.ceil(count / pageSize.value) || 1);
  if (currentPage.value > maxPage) {
    currentPage.value = maxPage;
  }
});

const messageCategories = computed(() => [
  { label: '全部消息', count: originTotals.value.all || inboxTotal.value, value: 'all' as const },
  { label: '平台发给企业', count: originTotals.value.platform, value: 'platform' as const },
  { label: '企业内部消息', count: originTotals.value.company, value: 'internal' as const },
]);

/**
 * 页签红点跟当前左侧分类。
 * - 全部：用全局 badge
 * - 平台/企业：必须已拉取分来源角标才显示；未拉取时不显示（禁止用全局 29/4 冒充平台）
 */
const scopedFilterBadge = computed(() => {
  let origin: MyMessageOriginFilter = 'all';
  if (activeCategory.value === 'platform') origin = 'platform';
  else if (activeCategory.value === 'internal') origin = 'company';
  if (origin === 'all') {
    return originBadges.value?.all ?? serverBadge.value;
  }
  return originBadges.value?.[origin] ?? null;
});
/** 「未读」角标 = 当前分类下从未点开（unreadOnly），不要和铃铛 attention / 待确认混用 */
const unreadFilterBadgeCount = computed(() => scopedFilterBadge.value?.unreadOnly ?? 0);
/** 「待确认」角标 = 当前分类下需确认且未确认 */
const pendingFilterBadgeCount = computed(() => scopedFilterBadge.value?.pendingConfirm ?? 0);

function getFilterBadgeCount(value: ReadFilter) {
  if (value === 'unread') return unreadFilterBadgeCount.value;
  if (value === 'pending') return pendingFilterBadgeCount.value;
  return 0;
}

function formatFilterBadgeCount(count: number) {
  return count > 99 ? '99+' : String(count);
}

function formatListTime(value: string) {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) {
    return value;
  }

  const now = new Date();
  const todayStart = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
  const messageDayStart = new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime();
  const dayDiff = Math.floor((todayStart - messageDayStart) / (24 * 60 * 60 * 1000));
  const timeText = `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;

  if (dayDiff === 0) return `今天 ${timeText}`;
  if (dayDiff === 1) return `昨天 ${timeText}`;
  if (dayDiff === 2) return `前天 ${timeText}`;
  return `${date.getMonth() + 1}/${date.getDate()} ${timeText}`;
}

function getCardAccentClass(message: MessageItem) {
  // 左边条始终跟推送级别走；已读只灰标题/卡片，不要盖掉紧急/重要色
  const level = resolvePushLevel(message.level);
  if (level === 'urgent') return 'message-center-card__bar--urgent';
  if (level === 'important') return 'message-center-card__bar--important';
  if (isMessageOpened(message)) return 'message-center-card__bar--settled';
  return 'message-center-card__bar--active';
}

function isMessagePending(message: MessageItem) {
  return isMessagePendingConfirm(message);
}

async function selectCategory(value: MessageCategory) {
  activeCategory.value = value;
  currentPage.value = 1;
  // 只拉当前分类一页；勿 refreshOrigins / 全量扫（会把切分类拖成十几秒）
  const origin = mapOrigin(value);
  // 分来源角标与列表并行：角标未返回前页签不显示数字（见 scopedFilterBadge）
  const badgePromise =
    origin === 'all'
      ? Promise.resolve()
      : messageStore.ensureOriginFilterBadge(origin).catch(() => undefined);
  await reloadInbox({ refreshOrigins: false }).catch(() => undefined);
  await badgePromise;
}

function handleReadFilterChange(value: ReadFilter) {
  readFilter.value = value;
  currentPage.value = 1;
  reloadInbox({ refreshOrigins: false }).catch(() => undefined);
}

function handleTimeFilterChange() {
  currentPage.value = 1;
  // 时间范围会影响侧栏总量与角标
  reloadInbox({ refreshOrigins: true }).catch(() => undefined);
}

function handleKeywordChange() {
  if (keywordTimer) clearTimeout(keywordTimer);
  keywordTimer = setTimeout(() => {
    currentPage.value = 1;
    reloadInbox({ refreshOrigins: true }).catch(() => undefined);
  }, 300);
}

async function markMessageRead(messageId: string) {
  const ok = await messageStore.markRead(messageId);
  if (!ok) {
    ElMessage.error('标记已读失败，请稍后重试');
  }
}

async function handleMessageClick(message: MessageItem) {
  // 先开详情，已读请求后台跑，避免等 markread/badge 造成卡顿感
  currentMessage.value = messageList.value.find((item) => item.id === message.id) ?? message;
  detailVisible.value = true;
  if (!message.read) {
    markMessageRead(message.id).catch(() => undefined);
  }
}

async function handleMarkAllRead() {
  // 当前分类 + 时间/关键字范围内跨页；不代替「确认已读」
  const { ok, fail, incomplete } = await messageStore.markAllRead();
  if (fail > 0) {
    ElMessage.warning(`全部已读 ${ok} 条，失败 ${fail} 条`);
    return;
  }
  if (ok > 0) {
    if (incomplete) {
      ElMessage.warning(`已标记当前范围内 ${ok} 条为已读；列表可能未加载完整，请刷新后再试`);
    } else {
      ElMessage.success(`已标记当前范围内 ${ok} 条为已读`);
    }
    await reloadInbox({ refreshOrigins: true });
  } else if (incomplete) {
    ElMessage.warning('消息列表未加载完整，请刷新后再试全部已读');
  }
}

async function handleConfirm(message: MessageItem) {
  const ok = await messageStore.markConfirmed(message.id);
  if (!ok) {
    ElMessage.error('确认失败，请稍后重试');
  }
}

async function handleProcess(message: MessageItem) {
  const actionUrl = message.actionUrl?.trim();
  if (!actionUrl) return;
  detailVisible.value = false;
  const result = await navigateActionUrl(actionUrl, {
    push: (path) => router.push(path),
    confirmExternal: async (href) => {
      try {
        await ElMessageBox.confirm(`即将打开外部链接，请确认来源可信：\n${href}`, '跳转确认', {
          type: 'warning',
          confirmButtonText: '继续打开',
          cancelButtonText: '取消',
          distinguishCancelAndClose: true,
        });
        return true;
      } catch {
        return false;
      }
    },
  });
  if (!result.ok && !result.cancelled) {
    ElMessage.warning(result.reason);
  }
}

function handlePageChange(page: number) {
  currentPage.value = page;
  reloadInbox().catch(() => undefined);
}

function handlePageSizeChange(size: number) {
  pageSize.value = size;
  currentPage.value = 1;
  reloadInbox().catch(() => undefined);
}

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
</script>

<template>
  <div class="message-center-page">
    <aside class="message-center-sidebar" :style="{ width: `${sidebarWidth}px` }">
      <div class="message-center-sidebar__header">
        <h3 class="message-center-sidebar__title">消息</h3>
      </div>

      <nav class="message-center-sidebar__nav">
        <button
          v-for="category in messageCategories"
          :key="category.value"
          type="button"
          class="message-center-sidebar__item"
          :class="{ 'message-center-sidebar__item--active': activeCategory === category.value }"
          @click="selectCategory(category.value)"
        >
          <SvgIcon
            local-icon="folder"
            class="message-center-sidebar__icon message-center-sidebar__icon--folder"
          />
          <span class="message-center-sidebar__label">{{ category.label }}</span>
          <span class="message-center-sidebar__count">
            (
            <span class="message-center-sidebar__count-num">{{ category.count }}</span>
            )
          </span>
        </button>
      </nav>
    </aside>

    <div
      class="message-center-sidebar-resizer"
      :class="{ 'is-resizing': isResizing }"
      @mousedown="handleResizeStart"
    >
      <SvgIcon local-icon="sidebar-resize-grip" class="message-center-sidebar-resizer__grip" />
    </div>

    <section v-loading="inboxLoading" class="message-center-main">
      <h2 class="message-center-main__title">个人消息中心</h2>

      <div class="message-center-toolbar">
        <div class="message-center-toolbar__main">
          <div class="message-center-toolbar__filters">
            <button
              v-for="option in readFilterOptions"
              :key="option.value"
              type="button"
              class="message-center-toolbar__filter-tab"
              :class="{
                'message-center-toolbar__filter-tab--active': readFilter === option.value,
                'message-center-toolbar__filter-tab--has-badge':
                  getFilterBadgeCount(option.value) > 0,
              }"
              @click="handleReadFilterChange(option.value)"
            >
              <span class="message-center-toolbar__filter-tab-label">{{ option.label }}</span>
              <span
                v-if="getFilterBadgeCount(option.value) > 0"
                class="message-center-toolbar__filter-badge"
              >
                {{ formatFilterBadgeCount(getFilterBadgeCount(option.value)) }}
              </span>
            </button>
          </div>

          <ElSelect
            v-model="timeFilter"
            class="message-center-toolbar__time-filter"
            @change="handleTimeFilterChange"
          >
            <ElOption
              v-for="option in timeFilterOptions"
              :key="option.value"
              :label="option.label"
              :value="option.value"
            />
          </ElSelect>

          <ElInput
            v-model="keyword"
            clearable
            class="message-center-toolbar__search"
            placeholder="搜索标题或内容"
            @input="handleKeywordChange"
          >
            <template #prefix>
              <ElIcon><Search /></ElIcon>
            </template>
          </ElInput>
        </div>

        <div class="message-center-toolbar__actions">
          <ElButton
            link
            type="primary"
            title="将当前分类与筛选范围内的未读标为已读（跨分页；不代替确认已读）"
            @click="handleMarkAllRead"
          >
            全部已读
          </ElButton>
        </div>
      </div>

      <div class="message-center-list-wrap">
        <div class="message-center-list">
          <ElEmpty v-if="!paginatedMessageList.length" :image-size="80">
            <template #description>
              <p class="message-center-empty__title">暂无消息</p>
              <p class="message-center-empty__hint">{{ inboxEmptyDescription }}</p>
            </template>
          </ElEmpty>

          <article
            v-for="message in paginatedMessageList"
            :key="message.id"
            class="message-center-card"
            :class="{
              'message-center-card--active': !isMessageOpened(message),
              'message-center-card--settled': isMessageOpened(message),
            }"
            @click="handleMessageClick(message)"
          >
            <div
              class="message-center-card__bar"
              :class="getCardAccentClass(message)"
              aria-hidden="true"
            />

            <div class="message-center-card__inner">
              <div class="message-center-card__main">
                <div class="message-center-card__head">
                  <h3
                    class="message-center-card__title"
                    :class="
                      isMessageOpened(message)
                        ? 'message-center-card__title--settled'
                        : 'message-center-card__title--active'
                    "
                  >
                    {{ message.title }}
                  </h3>
                  <span
                    v-if="isMessagePending(message)"
                    class="message-center-tag message-center-tag--pending"
                  >
                    待确认
                  </span>
                </div>
                <p class="message-center-card__summary">{{ message.content }}</p>
                <p class="message-center-card__meta">
                  <span>{{ message.source }}</span>
                </p>
              </div>

              <aside class="message-center-card__aside">
                <time class="message-center-card__time">
                  {{ formatListTime(message.sendTime) }}
                </time>
                <div v-if="message.imageUrl" class="message-center-card__media">
                  <img
                    class="message-center-card__thumb"
                    :src="message.imageUrl"
                    :alt="message.title"
                  />
                </div>
              </aside>
            </div>
          </article>
        </div>
      </div>

      <section v-if="totalCount > 0" class="list-pager">
        <span class="list-pager__total">共 {{ totalCount }} 条</span>
        <ElPagination
          v-model:current-page="currentPage"
          v-model:page-size="pageSize"
          :total="totalCount"
          :page-sizes="[10, 20, 50]"
          layout="sizes, prev, pager, next, jumper"
          background
          class="list-pager__control"
          @current-change="handlePageChange"
          @size-change="handlePageSizeChange"
        />
      </section>
    </section>

    <DetailDialog
      v-model="detailVisible"
      :message="detailMessage"
      @confirm="handleConfirm"
      @process="handleProcess"
    />
  </div>
</template>

<style scoped lang="scss">
@use './styles.scss';
</style>
