<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElButton,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElRate,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatDateTime, remainingDays } from '@/components/billing/billing-format';
import { SellerFeatureOff, featureName, handleSellerError, isFeatureOff } from '@/components/market-seller';
import { actAdminFeedback, fetchAdminFeedback } from '@/service/api/market-admin';

/**
 * 平台管理 · 应用市场 · 评价问答与举报（契约 §8 platform-manage_market-feedback；后端 MB Discovery）。
 *
 * - 评价：违规内容隐藏 / 恢复（保留留痕）；
 * - 问答（开关 qa）：违规问答隐藏；伙伴 48 小时未答由 MB 投评分事件，这里只看；
 * - 评价申诉（M2 §6.4）：伙伴认为是恶意评价 → 平台 3 个工作日内裁定，成立则该评价「不计分」并隐藏；
 * - 举报：买家 / 伙伴举报商品（抄袭、虚假宣传等），处理或驳回；抄袭成立的处罚在「市场伙伴监管」走处罚建议。
 */
defineOptions({ name: 'PlatformManageMarketFeedback' });

type Kind = 'reviews' | 'questions' | 'appeals' | 'reports';

const tab = ref<Kind>('appeals');
const loading = ref(false);
const rows = ref<Record<string, any>[]>([]);
const total = ref(0);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const query = reactive({ q: '', status: '', page: 1, per_page: 20 });

const STATUS_OPTIONS: Record<Kind, { value: string; label: string }[]> = {
  // MB：评价先审后发（PENDING），问答同；不传状态时后端按 PENDING
  reviews: [
    { value: 'PENDING', label: '待审核' },
    { value: 'PUBLISHED', label: '展示中' },
    { value: 'HIDDEN', label: '已隐藏' },
    { value: 'REJECTED', label: '已拒绝' },
  ],
  questions: [
    { value: 'PENDING', label: '待审核' },
    { value: 'PUBLISHED', label: '展示中' },
    { value: 'HIDDEN', label: '已隐藏' },
  ],
  appeals: [
    { value: 'PENDING', label: '待裁定' },
    { value: 'UPHELD', label: '申诉成立' },
    { value: 'DISMISSED', label: '申诉驳回' },
  ],
  reports: [
    { value: 'PENDING', label: '待处理' },
    { value: 'RESOLVED', label: '已处理' },
    { value: 'DISMISSED', label: '已驳回' },
  ],
};

const STATUS_LABEL = computed(() => Object.fromEntries(Object.values(STATUS_OPTIONS).flat().map((o) => [o.value, o.label])));

async function load() {
  loading.value = true;
  try {
    const r = await fetchAdminFeedback(tab.value, {
      q: query.q || undefined,
      status: query.status || undefined,
      page: query.page,
      per_page: query.per_page,
    });
    rows.value = r.items;
    total.value = r.total;
    off.value = { off: false };
  } catch (e) {
    off.value = isFeatureOff(e);
    if (!off.value.off) handleSellerError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

function onTab() {
  query.status = 'PENDING';
  query.page = 1;
  rows.value = [];
  load();
}

/** 统一处理：kind/{id}/{act}，写说明（留痕；申诉、举报的说明伙伴 / 举报人可见） */
async function act(row: Record<string, any>, act: string, title: string, required = true) {
  try {
    const { value } = await ElMessageBox.prompt('处理说明', title, {
      inputValidator: (v) => !required || !!v?.trim() || '请填写说明',
    });
    await actAdminFeedback(tab.value, Number(row.id), act, { note: value || undefined });
    ElMessage.success('已处理');
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

function contentOf(row: Record<string, any>): string {
  return String(row.content ?? row.question ?? row.reason ?? row.detail ?? '');
}

onMounted(() => onTab());
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>评价问答与举报</h2>
        <p>违规内容隐藏、评价申诉裁定（3 个工作日内）、商品举报处理。隐藏只是不展示，原内容留痕。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="load">刷新</ElButton>
      </div>
    </div>

    <div class="pp-card">
      <ElTabs v-model="tab" @tab-change="onTab">
        <ElTabPane label="评价申诉" name="appeals" />
        <ElTabPane label="举报" name="reports" />
        <ElTabPane label="评价" name="reviews" />
        <ElTabPane label="问答" name="questions" />
      </ElTabs>

      <SellerFeatureOff
        v-if="off.off"
        :feature="off.feature ? featureName(off.feature) : '评价问答'"
        :not-ready="off.notReady"
        @retry="load"
      />
      <template v-else>
        <div class="ms-toolbar">
          <ElInput v-model="query.q" placeholder="商品 / 内容关键词" clearable @keyup.enter="load" @clear="load" />
          <ElSelect v-model="query.status" placeholder="全部状态" clearable @change="load">
            <ElOption v-for="o in STATUS_OPTIONS[tab]" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </div>

        <ElTable v-loading="loading" :data="rows" size="small">
          <ElTableColumn label="商品" min-width="160">
            <template #default="{ row }">{{ row.product_title || `#${row.product_id ?? '—'}` }}</template>
          </ElTableColumn>
          <ElTableColumn v-if="tab === 'reviews' || tab === 'appeals'" label="评分" width="140">
            <template #default="{ row }">
              <ElRate :model-value="Number(row.rating ?? row.review?.rating ?? 0)" disabled size="small" />
            </template>
          </ElTableColumn>
          <ElTableColumn :label="tab === 'appeals' ? '评价 / 申诉理由' : '内容'" min-width="280">
            <template #default="{ row }">
              <template v-if="tab === 'appeals'">
                <div class="mf-quote">{{ row.review_content ?? row.review?.content ?? '—' }}</div>
                <div><b>伙伴申诉：</b>{{ row.reason ?? '—' }}</div>
              </template>
              <template v-else-if="tab === 'questions'">
                <div><b>问：</b>{{ row.question }}</div>
                <div class="ms-sub"><b>答：</b>{{ row.answer || '未回答' }}</div>
              </template>
              <template v-else>
                <div>{{ contentOf(row) || '—' }}</div>
                <div v-if="row.reply" class="ms-sub">伙伴回复：{{ row.reply }}</div>
                <div v-if="tab === 'reports' && row.kind" class="ms-sub">举报类型：{{ row.kind }}</div>
              </template>
            </template>
          </ElTableColumn>
          <ElTableColumn label="提交人" width="120">
            <template #default="{ row }">{{ row.buyer_label || row.partner_name || row.reporter_label || '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">
              <ElTag size="small" :type="row.hidden ? 'info' : 'primary'" effect="plain">
                {{ row.hidden ? '已隐藏' : STATUS_LABEL[row.status] ?? row.status ?? '—' }}
              </ElTag>
              <div v-if="tab === 'appeals' && row.status === 'PENDING' && row.due_at" class="ms-sub">剩 {{ remainingDays(row.due_at) }} 天</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="时间" width="140">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="160" fixed="right">
            <template #default="{ row }">
              <template v-if="tab === 'appeals' && row.status === 'PENDING'">
                <ElButton link type="primary" @click="act(row, 'uphold', '申诉成立：评价不计分并隐藏')">成立</ElButton>
                <ElButton link type="danger" @click="act(row, 'dismiss', '驳回申诉')">驳回</ElButton>
              </template>
              <template v-else-if="tab === 'reports' && row.status === 'PENDING'">
                <ElButton link type="primary" @click="act(row, 'resolve', '处理举报')">处理</ElButton>
                <ElButton link type="danger" @click="act(row, 'dismiss', '驳回举报')">驳回</ElButton>
              </template>
              <template v-else-if="(tab === 'reviews' || tab === 'questions') && row.status === 'PENDING'">
                <ElButton link type="primary" @click="act(row, 'approve', '审核通过并展示', false)">通过</ElButton>
                <ElButton v-if="tab === 'reviews'" link type="danger" @click="act(row, 'reject', '拒绝发布')">拒绝</ElButton>
              </template>
              <template v-else-if="tab === 'reviews' || tab === 'questions'">
                <ElButton v-if="!row.hidden && row.status === 'PUBLISHED'" link type="danger" @click="act(row, 'hide', '隐藏违规内容')">隐藏</ElButton>
                <ElButton v-else-if="row.hidden" link type="primary" @click="act(row, 'restore', '恢复展示', false)">恢复</ElButton>
              </template>
            </template>
          </ElTableColumn>
        </ElTable>
        <div class="ms-pager">
          <ElPagination v-model:current-page="query.page" :page-size="query.per_page" :total="total" layout="total, prev, pager, next" @current-change="load" />
        </div>
      </template>
    </div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.mf-quote {
  margin-bottom: 4px;
  padding-left: 8px;
  border-left: 3px solid var(--el-border-color);
  color: var(--el-text-color-secondary);
}
</style>
