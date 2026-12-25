<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElButton,
  ElInput,
  ElOption,
  ElPagination,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { SellerFeatureOff, featureName, handleSellerError, isFeatureOff } from '@/components/market-seller';
import { fetchRiskRadar, fetchSupervisionBoard } from '@/service/api/market-admin';

/**
 * 平台管理 · 应用市场 · 市场伙伴监管（契约 §8 platform-manage_market-supervision；M2 §6.3、§7.2；后端 MB supervision）。
 *
 * - 伙伴看板：在售数、GMV、质量退款率、安装失败率、评分、投诉、违规记录；
 * - 风险雷达：价格异常、相似度告警、关联交易告警、飞单举报、抄袭举报；
 * - 处罚建议队列：**系统只出建议，运营确认**（M2 §6.3、12 §3.10）。确认后并不在这里扣钱或改状态，
 *   而是跳到合作伙伴体系已有的页面执行：违约账单 / 扣分走「投诉与处罚」，清退评审走「伙伴列表」。
 */
defineOptions({ name: 'PlatformManageMarketSupervision' });

const router = useRouter();
const tab = ref<'board' | 'radar' | 'suggestions'>('board');
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

const RADAR_KINDS: Record<string, string> = {
  PRICE_ANOMALY: '价格异常',
  SIMILARITY: '相似度告警',
  RELATED_TRADE: '关联交易',
  OFF_PLATFORM: '飞单举报',
  PLAGIARISM_REPORT: '抄袭举报',
};
const LEVELS: Record<string, { label: string; type: 'info' | 'warning' | 'danger' }> = {
  LOW: { label: '低', type: 'info' },
  MEDIUM: { label: '中', type: 'warning' },
  HIGH: { label: '高', type: 'danger' },
  SEVERE: { label: '严重', type: 'danger' },
};

function catchOff(e: unknown, msg: string) {
  off.value = isFeatureOff(e);
  if (!off.value.off) handleSellerError(e, msg);
}

// ---------------- 看板 ----------------
const boardLoading = ref(false);
const board = ref<Api.MarketAdmin.SupervisionRow[]>([]);
const boardTotal = ref(0);
const boardQuery = reactive({ q: '', risk: '', page: 1, per_page: 20 });

async function loadBoard() {
  boardLoading.value = true;
  try {
    const r = await fetchSupervisionBoard({ q: boardQuery.q || undefined, risk_level: boardQuery.risk || undefined, page: boardQuery.page, per_page: boardQuery.per_page });
    board.value = r.items;
    boardTotal.value = r.total;
    off.value = { off: false };
  } catch (e) {
    catchOff(e, '加载看板失败');
  } finally {
    boardLoading.value = false;
  }
}

const pct = (v?: number | null) => (v === null || v === undefined ? '—' : `${(v * 100).toFixed(1)}%`);

// ---------------- 雷达 / 处罚建议 ----------------
const radarLoading = ref(false);
const radar = ref<Api.MarketAdmin.RadarItem[]>([]);
const radarQuery = reactive({ kind: '', status: 'OPEN' });

async function loadRadar() {
  radarLoading.value = true;
  try {
    const params: Record<string, any> = { kind: radarQuery.kind || undefined, per_page: 100 };
    // 处罚建议 = 有 suggestion 的待处理项；雷达 = 全部告警
    if (tab.value === 'suggestions') params.has_suggestion = 1;
    if (radarQuery.status) params.status = radarQuery.status;
    radar.value = (await fetchRiskRadar(params)).items;
    off.value = { off: false };
  } catch (e) {
    catchOff(e, '加载风险雷达失败');
  } finally {
    radarLoading.value = false;
  }
}

function onTab(name: string | number) {
  off.value = { off: false };
  if (name === 'board') loadBoard();
  else loadRadar();
}

function viewRadarOf(row: Api.MarketAdmin.SupervisionRow) {
  tab.value = 'radar';
  radarQuery.status = '';
  loadRadarFor(row.partner_id);
}

async function loadRadarFor(partnerId: number) {
  radarLoading.value = true;
  try {
    radar.value = (await fetchRiskRadar({ partner_id: partnerId, per_page: 100 })).items;
  } catch (e) {
    catchOff(e, '加载风险雷达失败');
  } finally {
    radarLoading.value = false;
  }
}

onMounted(loadBoard);
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>市场伙伴监管</h2>
        <p>看伙伴在市场里的经营质量与风险；处罚只出建议，要到「合作伙伴」里执行。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="onTab(tab)">刷新</ElButton>
      </div>
    </div>

    <div class="pp-card">
      <ElTabs v-model="tab" @tab-change="onTab">
        <ElTabPane label="伙伴看板" name="board" />
        <ElTabPane label="风险雷达" name="radar" />
        <ElTabPane label="处罚建议" name="suggestions" />
      </ElTabs>

      <SellerFeatureOff v-if="off.off" :feature="off.feature ? featureName(off.feature) : '市场伙伴监管'" :not-ready="off.notReady" @retry="onTab(tab)" />

      <template v-else-if="tab === 'board'">
        <div class="ms-toolbar">
          <ElInput v-model="boardQuery.q" placeholder="伙伴名称" clearable @keyup.enter="loadBoard" @clear="loadBoard" />
          <ElSelect v-model="boardQuery.risk" placeholder="风险等级" clearable @change="loadBoard">
            <ElOption v-for="(m, k) in LEVELS" :key="k" :value="k" :label="m.label" />
          </ElSelect>
        </div>
        <ElTable v-loading="boardLoading" :data="board" size="small">
          <ElTableColumn label="伙伴" min-width="160">
            <template #default="{ row }">{{ row.partner_name || `#${row.partner_id}` }}</template>
          </ElTableColumn>
          <ElTableColumn prop="on_sale" label="在售" width="70" />
          <ElTableColumn label="GMV" width="120">
            <template #default="{ row }">{{ formatCents(row.gmv_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="质量退款率" width="100">
            <template #default="{ row }">{{ pct(row.quality_refund_rate) }}</template>
          </ElTableColumn>
          <ElTableColumn label="安装失败率" width="100">
            <template #default="{ row }">{{ pct(row.install_fail_rate) }}</template>
          </ElTableColumn>
          <ElTableColumn label="评分" width="70">
            <template #default="{ row }">{{ row.score ?? '—' }}</template>
          </ElTableColumn>
          <ElTableColumn prop="complaints" label="投诉" width="70" />
          <ElTableColumn prop="violations" label="违规" width="70" />
          <ElTableColumn label="风险" width="80">
            <template #default="{ row }">
              <ElTag v-if="row.risk_level" size="small" :type="LEVELS[row.risk_level]?.type ?? 'info'">{{ LEVELS[row.risk_level]?.label ?? row.risk_level }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="160" fixed="right">
            <template #default="{ row }">
              <ElButton link type="primary" @click="viewRadarOf(row)">风险记录</ElButton>
              <ElButton link @click="router.push(`/platform-manage/partner-list?id=${row.partner_id}`)">伙伴档案</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <div class="ms-pager">
          <ElPagination v-model:current-page="boardQuery.page" :page-size="boardQuery.per_page" :total="boardTotal" layout="total, prev, pager, next" @current-change="loadBoard" />
        </div>
      </template>

      <template v-else>
        <div class="ms-toolbar">
          <ElSelect v-model="radarQuery.kind" placeholder="告警类型" clearable @change="loadRadar">
            <ElOption v-for="(v, k) in RADAR_KINDS" :key="k" :value="k" :label="v" />
          </ElSelect>
          <ElSelect v-model="radarQuery.status" placeholder="全部状态" clearable @change="loadRadar">
            <ElOption value="OPEN" label="待处理" />
            <ElOption value="CONFIRMED" label="已确认" />
            <ElOption value="DISMISSED" label="已驳回" />
          </ElSelect>
        </div>
        <ElTable v-loading="radarLoading" :data="radar" size="small">
          <ElTableColumn label="类型" width="110">
            <template #default="{ row }">{{ RADAR_KINDS[row.kind] ?? row.kind }}</template>
          </ElTableColumn>
          <ElTableColumn label="伙伴 / 商品" min-width="180">
            <template #default="{ row }">
              <div>{{ row.partner_name || `#${row.partner_id ?? '—'}` }}</div>
              <div v-if="row.product_id" class="ms-sub">{{ row.product_title || `商品 #${row.product_id}` }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="等级" width="70">
            <template #default="{ row }">
              <ElTag v-if="row.level" size="small" :type="LEVELS[row.level]?.type ?? 'info'">{{ LEVELS[row.level]?.label ?? row.level }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn prop="detail" label="详情" min-width="240" show-overflow-tooltip />
          <ElTableColumn v-if="tab === 'suggestions'" prop="suggestion" label="处罚建议" min-width="200" />
          <ElTableColumn label="时间" width="140">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="90">
            <template #default="{ row }">
              <span class="ms-sub">{{ { CONFIRMED: '已确认', DISMISSED: '已驳回' }[String(row.status)] ?? '待处理' }}</span>
            </template>
          </ElTableColumn>
        </ElTable>
      </template>
    </div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;
</style>
