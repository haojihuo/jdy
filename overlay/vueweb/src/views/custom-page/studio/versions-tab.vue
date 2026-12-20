<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import type { CustomPageVersionDto } from '@/service/api/custom-page';
import { useAuthStore } from '@/store/modules/auth';
import { authorText, shortTime, studioKey } from './use-studio';

/**
 * 「版本」：每存一次就是一版（人存的、页面助手存的都在这一条线上），都留着。
 * 可以打开任何一版看看；「恢复成这一版」是把它的内容另存成新的一版，不会抹掉后面的版本。
 */
defineOptions({ name: 'CustomPageStudioVersions' });

const emit = defineEmits<{
  /** 发布某一版（先过授权清单） */
  publish: [versionId: number];
}>();

const studio = inject(studioKey)!;
const auth = useAuthStore();
const restoringId = ref<number | null>(null);

const rows = computed(() =>
  [...studio.versions.value]
    .sort((a, b) => b.version_no - a.version_no)
    .map((item) => ({
      item,
      who: authorText(item, auth.userInfo.userId) || '—',
      how: item.origin === 'ai' ? '助手做的' : '手改',
      time: shortTime(item.created_at),
      viewing: studio.viewing.value?.id === item.id && studio.activeTab.value === 'preview',
    })),
);
const locked = computed(() => studio.saving.value || studio.assistantBusy.value);

async function restore(item: CustomPageVersionDto) {
  const extra = studio.dirty.value ? '\n「代码」或「清单」里没保存的修改会丢掉。' : '';
  try {
    await ElMessageBox.confirm(
      `会把第 ${item.version_no} 版的内容另存成新的一版，现在的各版都留着。线上的页面不变，要换成它得再发布一次。${extra}`,
      `恢复成第 ${item.version_no} 版？`,
      { confirmButtonText: '恢复', cancelButtonText: '取消' },
    );
  } catch {
    return;
  }
  restoringId.value = item.id;
  try {
    const outcome = await studio.restore(item.id);
    if (outcome.result !== 'saved') {
      ElMessage.error(outcome.message);
      return;
    }
    if (outcome.built) ElMessage.success(outcome.message);
    else ElMessage.warning(`${outcome.message}，但没有编译通过`);
  } finally {
    restoringId.value = null;
  }
}
</script>

<template>
  <div class="pgs-pane pgs-versions">
    <div v-if="!rows.length" class="pgs-empty">
      <h3 class="pgs-empty__title">还没有版本</h3>
      <p class="pgs-empty__desc">每保存一次（你存的、页面助手存的都算）就多一版，旧的都留着，随时可以打开看、恢复回去。</p>
    </div>

    <div v-else class="pgs-scroll">
      <div class="pgs-versions__inner">
        <p class="pgs-versions__lead">
          共 {{ rows.length }} 版。系统里的人看到的是标着「线上」的那一版；别的版本只有做页面的人在这里看得到。
        </p>
        <div class="pgs-versions__table" role="table" aria-label="版本">
          <div class="pgs-versions__row pgs-versions__row--head" role="row">
            <span role="columnheader">版本</span>
            <span role="columnheader">谁存的</span>
            <span role="columnheader">时间</span>
            <span role="columnheader">编译</span>
            <span role="columnheader">说明</span>
            <span role="columnheader" class="pgs-versions__ops-head">操作</span>
          </div>
          <div
            v-for="row in rows"
            :key="row.item.id"
            class="pgs-versions__row"
            :class="{ 'is-live': row.item.is_published }"
            role="row"
          >
            <span role="cell" class="pgs-versions__no">
              第 {{ row.item.version_no }} 版
              <span v-if="row.item.is_published" class="atx-tag atx-tag--green">线上</span>
              <span v-if="row.item.is_current" class="atx-tag">最新</span>
            </span>
            <span role="cell" class="pgs-versions__who">
              {{ row.who }}
              <span class="atx-hint">{{ row.how }}</span>
            </span>
            <span role="cell" class="pgs-versions__time">{{ row.time }}</span>
            <span role="cell">
              <span v-if="row.item.build_status === 'ok'" class="atx-status is-ok">通过</span>
              <span v-else-if="row.item.build_status === 'failed'" class="atx-status is-danger">
                没通过<template v-if="row.item.build_errors.length">（{{ row.item.build_errors.length }} 处）</template>
              </span>
              <span v-else class="atx-status">还没编译</span>
            </span>
            <span role="cell" class="pgs-versions__note" :title="row.item.note || ''">{{ row.item.note || '—' }}</span>
            <span role="cell" class="pgs-versions__ops">
              <button type="button" class="atx-link" @click="studio.view(row.item.id)">
                {{ row.item.build_status === 'ok' ? '预览' : '看问题' }}
              </button>
              <button
                v-if="!row.item.is_current"
                type="button"
                class="atx-link"
                :disabled="locked || restoringId !== null"
                @click="restore(row.item)"
              >
                {{ restoringId === row.item.id ? '正在恢复…' : '恢复成这一版' }}
              </button>
              <button
                v-if="row.item.build_status === 'ok' && !row.item.is_published"
                type="button"
                class="atx-link"
                :disabled="locked"
                @click="emit('publish', row.item.id)"
              >
                发布这一版
              </button>
            </span>
          </div>
        </div>
        <p v-if="studio.assistantBusy.value" class="atx-hint">页面助手这一轮还没结束，等它做完或者让它停下再恢复、发布。</p>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.pgs-versions__inner {
  display: flex;
  flex-direction: column;
  gap: 12px;
  max-width: 1040px;
  margin: 0 auto;
}

.pgs-versions__lead {
  margin: 0;
  font-size: 13px;
  color: var(--at-muted);
}

.pgs-versions__table {
  overflow: hidden;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius);
}

.pgs-versions__row {
  display: grid;
  grid-template-columns: 168px 150px 104px 128px minmax(120px, 1fr) 236px;
  gap: 12px;
  align-items: center;
  min-height: 48px;
  padding: 6px 16px;
  font-size: 13px;
  color: var(--at-text);
  border-top: 1px solid var(--at-line-soft);
  transition: background-color 0.15s;

  &:hover:not(.pgs-versions__row--head) {
    background: #fafbfc;
  }

  &--head {
    min-height: 40px;
    font-size: 12px;
    color: var(--at-faint);
    background: #fafbfc;
    border-top: none;
  }

  &.is-live {
    background: var(--at-green-soft);
  }
}

.pgs-versions__no {
  display: inline-flex;
  gap: 6px;
  align-items: center;
  font-weight: 600;
  color: var(--at-ink);
}

.pgs-versions__who {
  display: inline-flex;
  gap: 6px;
  align-items: baseline;
  min-width: 0;
}

.pgs-versions__time {
  color: var(--at-muted);
}

.pgs-versions__note {
  min-width: 0;
  overflow: hidden;
  color: var(--at-muted);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pgs-versions__ops {
  display: flex;
  gap: 14px;
  justify-content: flex-end;
}

.pgs-versions__ops-head {
  text-align: right;
}
</style>
