<script setup lang="ts">
import { ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElMessage,
  ElRadioButton,
  ElRadioGroup,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  type GuideGapRow,
  type GuideGapStatus,
  fetchGuideGaps,
  handleGuideGap,
} from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { formatTime, supportMeta } from './guide-view';

/** 没答好的问题：资料里没有的、用户说没帮上忙的 */
const props = defineProps<{ reload: number }>();
const emit = defineEmits<{ fill: [gap: GuideGapRow]; changed: []; openKey: [key: string] }>();

const status = ref<GuideGapStatus>('open');
const rows = ref<GuideGapRow[]>([]);
const loading = ref(false);
const error = ref('');
const busyId = ref(0);

async function load() {
  const asked = status.value;
  loading.value = true;
  error.value = '';
  try {
    const list = await fetchGuideGaps(asked);
    if (asked === status.value) rows.value = list;
  } catch (e) {
    if (asked === status.value) error.value = jdy2ErrorMessage(e, '没有加载出来');
  } finally {
    if (asked === status.value) loading.value = false;
  }
}

async function mark(row: GuideGapRow, to: GuideGapStatus) {
  busyId.value = row.id;
  try {
    await handleGuideGap(row.id, to);
    ElMessage.success({ open: '已放回待处理', done: '已标记处理', ignored: '已忽略' }[to]);
    emit('changed');
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '操作没有成功'));
  } finally {
    busyId.value = 0;
  }
}

watch([() => props.reload, status], load, { immediate: true });
</script>

<template>
  <div>
    <div class="gaps__head">
      <ElRadioGroup v-model="status">
        <ElRadioButton value="open">待处理</ElRadioButton>
        <ElRadioButton value="done">已处理</ElRadioButton>
        <ElRadioButton value="ignored">已忽略</ElRadioButton>
      </ElRadioGroup>
      <span
        >资料里没有的问题、点了「没帮上忙」的问题会自动记在这里。补一条资料后，下次就能答上。</span
      >
    </div>
    <ElAlert v-if="error" type="error" :closable="false" class="mb-3">
      <template #title>
        {{ error }}
        <ElButton link type="primary" @click="load">重试</ElButton>
      </template>
    </ElAlert>
    <ElTable
      v-loading="loading"
      :data="rows"
      :empty-text="status === 'open' ? '没有待处理的问题' : '这里还没有内容'"
    >
      <ElTableColumn label="问题" min-width="240">
        <template #default="{ row }: { row: GuideGapRow }">
          <div class="gaps__text">{{ row.question }}</div>
          <div v-if="row.note" class="gaps__note">用户说：{{ row.note }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="当时的回答" min-width="200">
        <template #default="{ row }: { row: GuideGapRow }">
          <template v-if="row.answer">
            <ElTag :type="supportMeta(row.answer.support).type" size="small">
              {{ supportMeta(row.answer.support).label }}
            </ElTag>
            <div class="gaps__text">{{ row.answer.summary }}</div>
          </template>
          <template v-else>—</template>
        </template>
      </ElTableColumn>
      <ElTableColumn label="原因" width="104">
        <template #default="{ row }: { row: GuideGapRow }">
          {{ row.reason === 'down' ? '没帮上忙' : '资料里没有' }}
        </template>
      </ElTableColumn>
      <ElTableColumn label="次数" prop="times" width="60" align="right" />
      <ElTableColumn label="最近一次" width="140">
        <template #default="{ row }: { row: GuideGapRow }">
          {{ formatTime(row.updated_at) }}
        </template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="196" align="right">
        <template #default="{ row }: { row: GuideGapRow }">
          <template v-if="row.status === 'open'">
            <ElButton link type="primary" size="small" @click="emit('fill', row)"
              >去补资料</ElButton
            >
            <ElButton link size="small" :disabled="busyId === row.id" @click="mark(row, 'done')">
              已处理
            </ElButton>
            <ElButton link size="small" :disabled="busyId === row.id" @click="mark(row, 'ignored')">
              忽略
            </ElButton>
          </template>
          <template v-else>
            <ElButton
              v-if="row.entry_key"
              link
              type="primary"
              size="small"
              @click="emit('openKey', row.entry_key)"
            >
              看补的资料
            </ElButton>
            <ElButton link size="small" :disabled="busyId === row.id" @click="mark(row, 'open')">
              放回待处理
            </ElButton>
          </template>
        </template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>

<style scoped lang="scss">
.gaps__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 14px;
  margin-bottom: 12px;

  span {
    color: var(--el-text-color-secondary);
    font-size: 12px;
  }
}

.gaps__text,
.gaps__note {
  line-height: 1.6;
  overflow-wrap: anywhere;
}

.gaps__note {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
</style>
