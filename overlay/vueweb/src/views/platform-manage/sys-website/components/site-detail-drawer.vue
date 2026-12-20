<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDescriptions, ElDescriptionsItem, ElDrawer, ElInput, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { type SiteDetail, fetchSiteDetail, fetchSitePreviewHtml, websiteAdminErrorMessage } from '@/service/api/website-admin';
import { builtByText, hitKindText, hitLevelText, siteStatusMeta } from './website-admin-view';

/** 站点查看：基本信息、预览（iframe sandbox 无脚本）、版本、近 7 天访问、内容表单、最近一次内容安全审核 */
const props = defineProps<{ siteId: number | null }>();
const emit = defineEmits<{ close: [] }>();

const open = computed({
  get: () => props.siteId !== null,
  set: (v: boolean) => {
    if (!v) emit('close');
  },
});

const detail = ref<SiteDetail | null>(null);
const loading = ref(false);
const error = ref('');
const previewPage = ref('home');
const previewHtml = ref('');
const previewError = ref('');
const previewLoading = ref(false);

const visitsTotal = computed(() => (detail.value?.visits_7d ?? []).reduce((s, d) => s + (Number(d.pv) || 0), 0));

async function load(id: number) {
  loading.value = true;
  error.value = '';
  detail.value = null;
  previewHtml.value = '';
  previewError.value = '';
  try {
    detail.value = await fetchSiteDetail(id);
  } catch (e) {
    error.value = websiteAdminErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

async function loadPreview() {
  if (props.siteId === null) return;
  previewLoading.value = true;
  previewError.value = '';
  try {
    previewHtml.value = await fetchSitePreviewHtml(props.siteId, previewPage.value.trim() || 'home');
  } catch (e) {
    previewHtml.value = '';
    previewError.value = websiteAdminErrorMessage(e, '预览失败');
  } finally {
    previewLoading.value = false;
  }
}

watch(
  () => props.siteId,
  (id) => {
    if (id !== null) load(id);
  },
  { immediate: true },
);
</script>

<template>
  <ElDrawer v-model="open" title="站点详情" size="70%" destroy-on-close>
    <div v-loading="loading">
      <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="mb-3" />
      <template v-if="detail">
        <ElDescriptions :column="2" border size="small" class="mb-4">
          <ElDescriptionsItem label="企业">{{ detail.site.company_name || '—' }}（#{{ detail.site.company_id }}）</ElDescriptionsItem>
          <ElDescriptionsItem label="状态">
            <ElTag size="small" :type="siteStatusMeta(detail.site.status).type">{{ detail.site.status_label || siteStatusMeta(detail.site.status).label }}</ElTag>
            <span v-if="detail.site.offline_reason" class="ml-2 text-12px text-gray-500">{{ detail.site.offline_reason }}</span>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="访问地址">{{ detail.site.url || detail.site.slug }}</ElDescriptionsItem>
          <ElDescriptionsItem label="主题">{{ detail.site.theme_name || detail.site.theme || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="建站方">{{ builtByText(detail.site.built_by) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="主题来源">{{ detail.site.theme_source || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="最近发布">{{ detail.site.published_at || '未发布' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="近 7 天">访问 {{ visitsTotal }} 次 · 留言 {{ detail.leads_7d ?? '—' }} 条</ElDescriptionsItem>
        </ElDescriptions>

        <div class="mb-2 font-600">预览</div>
        <div class="mb-2 flex items-center gap-2">
          <ElInput v-model="previewPage" class="w-48" placeholder="页面 key，默认 home" />
          <ElButton size="small" :loading="previewLoading" @click="loadPreview">加载预览</ElButton>
          <span class="text-12px text-gray-400">预览在无脚本沙箱里显示当前草稿</span>
        </div>
        <ElAlert v-if="previewError" :title="previewError" type="warning" show-icon :closable="false" class="mb-2" />
        <iframe v-if="previewHtml" :srcdoc="previewHtml" sandbox="" referrerpolicy="no-referrer" class="mb-4 h-120 w-full border border-gray-200 rounded" title="站点预览" />

        <div class="mb-2 font-600">内容表单</div>
        <ElTable :data="detail.content.kinds" size="small" class="mb-4">
          <ElTableColumn label="内容" prop="title" width="120" />
          <ElTableColumn label="表单">
            <template #default="{ row }">
              <span v-if="row.bound">{{ row.bound.name || `栏目 #${row.bound.column_id}` }}（系统 #{{ row.bound.system_id }}）</span>
              <span v-else class="text-gray-400">未配置</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="来源" width="120">
            <template #default="{ row }">{{ row.bound ? (row.bound.source === 'provisioned' ? '开通时自动建' : '选择已有表单') : '—' }}</template>
          </ElTableColumn>
        </ElTable>

        <div class="mb-2 font-600">最近一次内容安全审核</div>
        <div v-if="!detail.safety" class="mb-4 text-12px text-gray-400">没有命中过检查</div>
        <div v-else class="mb-4">
          <div class="mb-1 text-12px">
            状态：{{ detail.safety.status }} · 命中 {{ detail.safety.hit_count }} 处
            <span v-if="detail.safety.reason"> · 驳回原因：{{ detail.safety.reason }}</span>
          </div>
          <ElTable :data="detail.safety.hits" size="small" max-height="240">
            <ElTableColumn label="类型" width="90">
              <template #default="{ row }">{{ hitKindText(row.kind) }}</template>
            </ElTableColumn>
            <ElTableColumn label="级别" width="110">
              <template #default="{ row }">{{ hitLevelText(row.level) }}</template>
            </ElTableColumn>
            <ElTableColumn label="命中" prop="value" width="180" show-overflow-tooltip />
            <ElTableColumn label="位置" prop="where" min-width="160" show-overflow-tooltip />
          </ElTable>
        </div>

        <div class="mb-2 font-600">版本</div>
        <ElTable :data="detail.versions" size="small" empty-text="还没有发布过">
          <ElTableColumn label="版本" prop="version" width="100" />
          <ElTableColumn label="状态" prop="status" width="120" />
          <ElTableColumn label="发布时间" prop="published_at" />
        </ElTable>
      </template>
    </div>
  </ElDrawer>
</template>
