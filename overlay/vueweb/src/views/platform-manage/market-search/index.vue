<script setup lang="ts">
import { onMounted, ref } from 'vue';
import {
  ElButton,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import { formatDateTime } from '@/components/billing/billing-format';
import { SellerFeatureOff, featureName, handleSellerError, isFeatureOff } from '@/components/market-seller';
import { actSearchMiss, fetchRankWeights, fetchSearchTerms, fetchSynonyms, saveRankWeights, saveSynonyms } from '@/service/api/market-admin';

/**
 * 平台管理 · 应用市场 · 搜索运营（契约 §8 platform-manage_market-search；后端 MB Discovery）。
 *
 * - 搜索词：热门词、点击率；
 * - 无结果词：转同义词（让已有商品被搜到）/ 忽略 / 记为需求（进需求热词，伙伴端「需求热词」可见，引导供给）；
 * - 需求热词：只看；
 * - 同义词：一组词互为同义，整体保存；
 * - 排序权重：按 MB 的权重键（相关度、销量、评分、安装成功率……）改数字，整体保存。改完次日 market:rank 离线打分生效。
 */
defineOptions({ name: 'PlatformManageMarketSearch' });

type TermKind = 'terms' | 'misses' | 'hot-terms';
const tab = ref<TermKind | 'synonyms' | 'weights'>('misses');
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

function catchOff(e: unknown, msg: string) {
  off.value = isFeatureOff(e);
  if (!off.value.off) handleSellerError(e, msg);
}

// ---------------- 搜索词 / 无结果词 / 需求热词 ----------------
const loading = ref(false);
const terms = ref<Api.MarketAdmin.SearchTerm[]>([]);

async function loadTerms(kind: TermKind) {
  loading.value = true;
  try {
    terms.value = (await fetchSearchTerms(kind, { per_page: 100 })).items;
    off.value = { off: false };
  } catch (e) {
    catchOff(e, '加载搜索词失败');
  } finally {
    loading.value = false;
  }
}

async function handleMiss(t: Api.MarketAdmin.SearchTerm, action: 'synonym' | 'ignore' | 'demand') {
  try {
    const body: Record<string, any> = { action };
    if (action === 'synonym') {
      const { value } = await ElMessageBox.prompt(`把「${t.term}」作为哪个词的同义词？（买家搜它时按这个词出结果）`, '转同义词', {
        inputValidator: (v) => !!v?.trim() || '请填写目标词',
      });
      body.target = value.trim();
    }
    await actSearchMiss(t.term, body);
    ElMessage.success('已处理');
    loadTerms('misses');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

// ---------------- 同义词 ----------------
const synonyms = ref<{ id?: number; text: string }[]>([]);
const synSaving = ref(false);

async function loadSynonyms() {
  try {
    synonyms.value = (await fetchSynonyms()).map((s) => ({ id: s.id, text: (s.words ?? []).join('，') }));
    off.value = { off: false };
  } catch (e) {
    catchOff(e, '加载同义词失败');
  }
}

async function submitSynonyms() {
  const items = synonyms.value
    .map((s) => ({ id: s.id, words: s.text.split(/[,，\s]+/).map((w) => w.trim()).filter(Boolean) }))
    .filter((s) => s.words.length >= 2);
  synSaving.value = true;
  try {
    await saveSynonyms(items);
    ElMessage.success(`已保存 ${items.length} 组同义词（少于 2 个词的组已忽略）`);
    loadSynonyms();
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    synSaving.value = false;
  }
}

// ---------------- 排序权重 ----------------
const WEIGHT_NAMES: Record<string, string> = {
  relevance: '相关度',
  sales: '销量',
  rating: '评分',
  install_success: '安装成功率',
  refund_rate: '质量退款率（负向）',
  freshness: '更新活跃度',
  partner_score: '服务商评分',
  promoted: '推广加权（上限 15%）',
};
const weights = ref<{ key: string; value: number }[]>([]);

async function loadWeights() {
  try {
    const w = await fetchRankWeights();
    const obj = (w && typeof w === 'object' && 'weights' in w ? (w as any).weights : w) as Record<string, number>;
    weights.value = Object.entries(obj ?? {}).map(([key, value]) => ({ key, value: Number(value) }));
    off.value = { off: false };
  } catch (e) {
    catchOff(e, '加载权重失败');
  }
}

async function submitWeights() {
  const promoted = weights.value.find((w) => w.key === 'promoted');
  if (promoted && promoted.value > 0.15) {
    ElMessage.warning('推广加权不能超过 0.15（付费推广位规则）');
    return;
  }
  try {
    await saveRankWeights(Object.fromEntries(weights.value.filter((w) => w.key.trim()).map((w) => [w.key.trim(), w.value])));
    ElMessage.success('已保存，次日离线打分后生效');
  } catch (e) {
    handleSellerError(e, '保存失败');
  }
}

function onTab(name: string | number) {
  off.value = { off: false };
  if (name === 'synonyms') loadSynonyms();
  else if (name === 'weights') loadWeights();
  else loadTerms(name as TermKind);
}

function reload() {
  onTab(tab.value);
}

onMounted(() => onTab(tab.value));
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>搜索运营</h2>
        <p>处理无结果词、维护同义词与排序权重，让买家搜得到、伙伴知道市场缺什么。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="reload">刷新</ElButton>
      </div>
    </div>

    <div class="pp-card">
      <ElTabs v-model="tab" @tab-change="onTab">
        <ElTabPane label="无结果词" name="misses" />
        <ElTabPane label="搜索词" name="terms" />
        <ElTabPane label="需求热词" name="hot-terms" />
        <ElTabPane label="同义词" name="synonyms" />
        <ElTabPane label="排序权重" name="weights" />
      </ElTabs>

      <SellerFeatureOff v-if="off.off" :feature="off.feature ? featureName(off.feature) : '搜索运营'" :not-ready="off.notReady" @retry="reload" />

      <template v-else-if="tab === 'synonyms'">
        <p class="ms-sub">每行一组同义词，用逗号分隔，如「进销存，库存管理，出入库」。</p>
        <div class="msr-syn">
          <div v-for="(s, idx) in synonyms" :key="idx" class="msr-syn__row">
            <ElInput v-model="s.text" placeholder="词1，词2，词3" />
            <ElButton link type="danger" @click="synonyms.splice(idx, 1)">删除</ElButton>
          </div>
        </div>
        <div class="pp-actions">
          <ElButton :icon="Plus" @click="synonyms.push({ text: '' })">加一组</ElButton>
          <ElButton type="primary" :loading="synSaving" @click="submitSynonyms">保存全部</ElButton>
        </div>
      </template>

      <template v-else-if="tab === 'weights'">
        <p class="ms-sub">权重是相对值；推广加权不得超过 0.15。修改次日由离线打分（market:rank）生效。</p>
        <ElTable :data="weights" size="small" style="max-width: 640px">
          <ElTableColumn label="权重项" min-width="200">
            <template #default="{ row }">
              <template v-if="WEIGHT_NAMES[row.key]">{{ WEIGHT_NAMES[row.key] }} <span class="ms-sub ms-mono">{{ row.key }}</span></template>
              <ElInput v-else v-model="row.key" size="small" placeholder="权重键" />
            </template>
          </ElTableColumn>
          <ElTableColumn label="值" width="180">
            <template #default="{ row }">
              <ElInputNumber v-model="row.value" :step="0.05" :precision="2" :min="-1" :max="10" size="small" />
            </template>
          </ElTableColumn>
        </ElTable>
        <div class="pp-actions">
          <ElButton :icon="Plus" @click="weights.push({ key: '', value: 0 })">加一项</ElButton>
          <ElButton type="primary" @click="submitWeights">保存</ElButton>
        </div>
      </template>

      <ElTable v-else v-loading="loading" :data="terms" size="small">
        <ElTableColumn prop="term" label="词" min-width="180" />
        <ElTableColumn prop="count" label="次数" width="100" sortable />
        <ElTableColumn v-if="tab === 'terms'" label="点击率" width="100">
          <template #default="{ row }">{{ row.ctr === null || row.ctr === undefined ? '—' : `${(row.ctr * 100).toFixed(1)}%` }}</template>
        </ElTableColumn>
        <ElTableColumn v-if="tab === 'terms'" label="" width="90">
          <template #default="{ row }">
            <ElTag v-if="row.zero_result" type="warning" size="small">无结果</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="最近搜索" width="150">
          <template #default="{ row }">{{ formatDateTime(row.last_at) }}</template>
        </ElTableColumn>
        <ElTableColumn v-if="tab === 'misses'" label="" width="220" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="handleMiss(row, 'synonym')">转同义词</ElButton>
            <ElButton link type="success" @click="handleMiss(row, 'demand')">记为需求</ElButton>
            <ElButton link @click="handleMiss(row, 'ignore')">忽略</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.msr-syn {
  display: flex;
  flex-direction: column;
  gap: 6px;
  max-width: 720px;

  &__row {
    display: flex;
    align-items: center;
    gap: 6px;
  }
}
</style>
