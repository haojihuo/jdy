<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElInput,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { type GuideEntryRow, type GuideStats, fetchGuideEntries } from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import {
  AUDIENCE_LABEL,
  STATUS_LABEL,
  SUPPORT_OPTIONS,
  formatTime,
  supportMeta,
} from './guide-view';

/** 资料列表：统计、筛选、分页。reload 变化时重新取数 */
const props = defineProps<{ reload: number }>();
const emit = defineEmits<{
  stats: [stats: GuideStats];
  open: [id: number, options: { edit?: boolean; conflict?: boolean }];
  create: [];
  gaps: [];
}>();

const STATUS_OPTIONS = [
  { value: 'active', label: '使用中' },
  { value: 'disabled', label: '已停用' },
  { value: 'edited', label: '后台改过' },
  { value: 'conflict', label: '待选版本' },
  { value: 'removed', label: '已移除' },
];

const filters = reactive({ module: '', support: '', status: '', keyword: '' });
const page = ref(1);
const size = ref(20);
const rows = ref<GuideEntryRow[]>([]);
const total = ref(0);
const stats = ref<GuideStats | null>(null);
const loading = ref(false);
const error = ref('');
let token = 0;

const supportCount = (k: 'yes' | 'partial' | 'no') => {
  const s = stats.value?.support;
  return s && !Array.isArray(s) ? (s[k] ?? 0) : 0;
};
const filtered = computed(() => Object.values(filters).some(Boolean));

async function load() {
  token += 1;
  const mine = token;
  loading.value = true;
  error.value = '';
  try {
    const query = Object.fromEntries(
      Object.entries({ ...filters, keyword: filters.keyword.trim() }).filter(([, v]) => v),
    );
    const r = await fetchGuideEntries({ ...query, page: page.value, page_size: size.value });
    if (mine !== token) return;
    // 停用、筛选后当前页可能已经没有内容了，退回最后一页
    const last = Math.max(1, Math.ceil(r.total / size.value));
    if (page.value > last) {
      page.value = last;
      await load();
      return;
    }
    rows.value = r.items;
    total.value = r.total;
    stats.value = r.stats;
    emit('stats', r.stats);
  } catch (e) {
    if (mine === token) error.value = jdy2ErrorMessage(e, '资料没有加载出来');
  } finally {
    if (mine === token) loading.value = false;
  }
}

function search() {
  page.value = 1;
  load();
}

function reset(status = '') {
  Object.assign(filters, { module: '', support: '', status, keyword: '' });
  search();
}

watch(() => props.reload, load, { immediate: true });
defineExpose({ reset });
</script>

<template>
  <div>
    <div v-if="stats" class="stats">
      <span
        >使用中 <b>{{ stats.active }}</b> 条</span
      >
      <span
        >支持 <b>{{ supportCount('yes') }}</b></span
      >
      <span
        >部分支持 <b>{{ supportCount('partial') }}</b></span
      >
      <span
        >不支持 <b>{{ supportCount('no') }}</b></span
      >
      <ElButton v-if="stats.conflicts" link type="warning" @click="reset('conflict')">
        {{ stats.conflicts }} 条待选版本
      </ElButton>
      <ElButton v-if="stats.gaps" link type="primary" @click="emit('gaps')">
        {{ stats.gaps }} 个问题没答好
      </ElButton>
      <span class="stats__time">上次重建 {{ formatTime(stats.last_build?.created_at) }}</span>
    </div>

    <div class="filters">
      <ElSelect
        v-model="filters.module"
        filterable
        placeholder="全部模块"
        :empty-values="[null, undefined]"
        @change="search"
      >
        <ElOption value="" label="全部模块" />
        <ElOption
          v-for="m in stats?.modules ?? []"
          :key="m.module"
          :value="m.module"
          :label="`${m.module_label}（${m.total}）`"
        />
      </ElSelect>
      <ElSelect
        v-model="filters.support"
        placeholder="全部支持程度"
        :empty-values="[null, undefined]"
        @change="search"
      >
        <ElOption value="" label="全部支持程度" />
        <ElOption v-for="o in SUPPORT_OPTIONS" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElSelect
        v-model="filters.status"
        placeholder="全部状态"
        :empty-values="[null, undefined]"
        @change="search"
      >
        <ElOption value="" label="全部状态" />
        <ElOption v-for="o in STATUS_OPTIONS" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElInput
        v-model="filters.keyword"
        clearable
        maxlength="60"
        placeholder="搜索名称、问法、关键词"
        @keyup.enter="search"
        @clear="search"
      />
      <ElButton @click="search">查询</ElButton>
      <ElButton v-if="filtered" link @click="reset()">清空筛选</ElButton>
      <ElButton type="primary" class="filters__add" @click="emit('create')">新增资料</ElButton>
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
      :empty-text="filtered ? '没有符合条件的资料' : '还没有资料，请到「重建与版本」点重建'"
    >
      <ElTableColumn label="能力" min-width="280">
        <template #default="{ row }: { row: GuideEntryRow }">
          <button type="button" class="entry-link" @click="emit('open', row.id, {})">
            {{ row.title }}
          </button>
          <div class="entry-summary" :title="row.summary">{{ row.summary }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="模块" prop="module_label" width="104" show-overflow-tooltip />
      <ElTableColumn label="支持程度" width="92">
        <template #default="{ row }: { row: GuideEntryRow }">
          <ElTag :type="supportMeta(row.support).type" size="small">
            {{ supportMeta(row.support).label }}
          </ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="使用范围" width="116">
        <template #default="{ row }: { row: GuideEntryRow }">
          {{ AUDIENCE_LABEL[row.audience] }}
        </template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="132">
        <template #default="{ row }: { row: GuideEntryRow }">
          {{ STATUS_LABEL[row.status] }}
          <ElTag v-if="row.has_pending" type="warning" size="small">待选版本</ElTag>
          <ElTag v-else-if="row.edited" type="info" size="small">后台改过</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="被引用" prop="hits" width="72" align="right" />
      <ElTableColumn label="操作" width="116" align="right">
        <template #default="{ row }: { row: GuideEntryRow }">
          <ElButton
            v-if="row.has_pending"
            link
            type="warning"
            size="small"
            @click="emit('open', row.id, { conflict: true })"
          >
            选版本
          </ElButton>
          <ElButton
            v-if="row.status !== 'removed'"
            link
            type="primary"
            size="small"
            @click="emit('open', row.id, { edit: true })"
          >
            编辑
          </ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
    <ElPagination
      v-model:current-page="page"
      v-model:page-size="size"
      class="mt-3 justify-end"
      :total="total"
      :page-sizes="[20, 50, 100]"
      layout="total, sizes, prev, pager, next"
      @current-change="load"
      @size-change="search"
    />
  </div>
</template>

<style scoped lang="scss">
.stats {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px 20px;
  margin-bottom: 14px;
  color: var(--el-text-color-regular);
  font-size: 13px;

  b {
    color: var(--el-text-color-primary);
    font-weight: 600;
  }

  .el-button {
    margin: 0;
  }
}

.stats__time {
  margin-left: auto;
  color: var(--el-text-color-secondary);
}

.filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;

  .el-select {
    width: 148px;
  }

  .el-input {
    width: 220px;
  }

  .el-button {
    margin: 0;
  }

  .filters__add {
    margin-left: auto;
  }
}

.entry-link {
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-color-primary);
  text-align: left;
  cursor: pointer;

  &:focus-visible {
    outline: 2px solid var(--el-color-primary);
  }
}

.entry-summary {
  overflow: hidden;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
