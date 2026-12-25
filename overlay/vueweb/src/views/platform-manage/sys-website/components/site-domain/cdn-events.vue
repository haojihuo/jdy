<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { ElAlert, ElButton, ElEmpty, ElPagination, ElTag } from 'element-plus';
import { type CdnEvent, cdnErrorMessage, fetchCdnEvents } from '@/service/api/site-domain-admin';
import { actorText, formatTime, statusMeta } from './site-domain-view';

/** 平台「CDN 与域名 → 操作记录」；从域名管理点进来时只看这一个域名 */
defineOptions({ name: 'SiteDomainCdnEvents' });

const props = defineProps<{ domain: { id: number; display: string } | null }>();
const emit = defineEmits<{ (e: 'clear'): void }>();

const loading = ref(false);
const error = ref('');
const items = ref<CdnEvent[]>([]);
const total = ref(0);
const size = ref(20);
const page = ref(1);

async function load(p = page.value): Promise<void> {
  page.value = p;
  loading.value = true;
  error.value = '';
  try {
    const r = await fetchCdnEvents({ page: p, domain_id: props.domain?.id });
    items.value = r.items;
    total.value = r.total;
    size.value = r.per_page || 20;
  } catch (e) {
    error.value = cdnErrorMessage(e, '操作记录加载失败');
  } finally {
    loading.value = false;
  }
}

watch(() => props.domain?.id, () => load(1));
onMounted(() => load(1));
</script>

<template>
  <div v-loading="loading" class="ce">
    <p v-if="props.domain" class="mb-2">只看 <b class="ce-b">{{ props.domain.display }}</b> <ElButton link type="primary" @click="emit('clear')">看全部</ElButton></p>
    <template v-if="error">
      <ElAlert type="error" :title="error" :closable="false" show-icon />
      <ElButton class="mt-3" @click="load()">重试</ElButton>
    </template>
    <ElEmpty v-else-if="!loading && !items.length" description="还没有操作记录" />
    <div v-for="e in error ? [] : items" :key="e.id" class="ce-item">
      <div class="ce-k">{{ formatTime(e.at) }} · {{ actorText(e.actor) }}<template v-if="e.company_id"> · 企业 #{{ e.company_id }}</template></div>
      <div>
        <b v-if="e.domain" class="ce-b">{{ e.domain }}</b> {{ e.message || e.action }}
        <template v-if="e.to && e.from !== e.to"><ElTag size="small" :type="statusMeta(e.to).type">{{ e.from ? `${statusMeta(e.from).text} → ` : '' }}{{ statusMeta(e.to).text }}</ElTag></template>
        <span v-if="e.error_code" class="ce-k">（{{ e.error_code }}）</span>
      </div>
    </div>
    <ElPagination v-if="total > size" class="mt-3" small layout="total, prev, pager, next" :pager-count="5" :total="total" :page-size="size" :current-page="page" @current-change="load" />
  </div>
</template>

<style scoped lang="scss">
.ce {
  min-height: 160px;
}
.ce-item {
  padding: 10px 0;
  font-size: 13px;
  line-height: 1.8;
  border-bottom: 1px solid var(--el-border-color-lighter);
}
.ce-b {
  word-break: break-all;
}
.ce-k {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
