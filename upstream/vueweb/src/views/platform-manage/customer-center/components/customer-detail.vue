<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElButton, ElCard, ElMessage, ElTabPane, ElTabs, ElTag } from 'element-plus';
import { ArrowLeft, Refresh, RefreshRight } from '@element-plus/icons-vue';
import { fetchOverview, refreshCustomer, writeErrorMessage } from '@/service/api/customer-center';
import { COMPANY_STATUS, DETAIL_TABS, type TabKey, healthLevel, labelOf, sectionData } from '../customer-center-utils';
import TabState from './tab-state.vue';
import TabOverview from './tab-overview.vue';
import TabMembers from './tab-members.vue';
import TabBilling from './tab-billing.vue';
import TabBuild from './tab-build.vue';
import TabLogs from './tab-logs.vue';
import TabMisc from './tab-misc.vue';
import TabOps from './tab-ops.vue';
import { useTabEnvelope } from './use-tab-data';

/**
 * 客户详情（360）：11 个只读页签 + Y2「运维」页签（发起运维单，复核走 X4 双审组件），按需加载（ElTabPane lazy），每个页签 / 区块各自降级为「暂不可用」。
 * 页签切换写回 query.tab（可分享 / 刷新保留）。第一波没有任何运维动作按钮（契约 D6）；运维动作只在「运维」页签（Y2，每个动作都要复核 + 2FA）。
 * X3：页头加「刷新快照」（custops 立即重取这家的快照并按生效规则重算，L1 审计；30 秒内同一家只能刷一次），概况里可以改标签。
 */
defineOptions({ name: 'CustomerCenterDetail' });

const props = defineProps<{ companyId: number; tab: TabKey }>();
const emit = defineEmits<{ back: []; 'update:tab': [tab: TabKey] }>();

const active = ref<TabKey>(props.tab);
watch(
  () => props.tab,
  (v) => {
    active.value = v;
  },
);
watch(active, (v) => {
  if (v !== props.tab) emit('update:tab', v);
});

const ov = useTabEnvelope(async () => {
  const r = await fetchOverview(props.companyId);
  if (r.notFound) {
    ElMessage.warning('客户不存在或已被隐藏');
    emit('back');
  }
  return r;
});

const snap = computed(() => sectionData<Api.CustomerCenter.CustomerRow>(ov.data.value, 'snapshot'));
const master = computed(() => sectionData<Api.CustomerCenter.CompanyMaster>(ov.data.value, 'company'));
const name = computed(() => master.value?.name ?? snap.value?.name ?? `客户 ${props.companyId}`);
const status = computed(() => master.value?.status ?? snap.value?.company_status ?? null);

const MISC_TABS = ['apps', 'ai', 'storage', 'partner', 'tickets', 'platform-ops'] as const;
type MiscTab = (typeof MISC_TABS)[number];
const isMisc = (k: string): k is MiscTab => (MISC_TABS as readonly string[]).includes(k);

/** 各页签组件实例（「刷新」只刷当前页签） */
const tabRefs: Record<string, { reload?: () => void } | null> = {};
function setTabRef(key: string, el: unknown) {
  tabRefs[key] = el as { reload?: () => void } | null;
}

function refresh() {
  void ov.load();
  if (active.value !== 'overview') tabRefs[active.value]?.reload?.();
}

/** 「刷新」只是重新读；「刷新快照」让 custops 立刻去各服务重取这家的数据并重算评分 */
const resnapping = ref(false);
async function resnap() {
  resnapping.value = true;
  try {
    ov.data.value = await refreshCustomer(props.companyId);
    ElMessage.success('快照已刷新');
  } catch (e) {
    ElMessage.error(writeErrorMessage(e, '刷新快照失败'));
  } finally {
    resnapping.value = false;
  }
}

onMounted(() => {
  void ov.load();
});
</script>

<template>
  <ElCard class="card-wrapper cc-detail" shadow="never">
    <div class="cc-page-head">
      <div class="flex items-start gap-10px">
        <ElButton :icon="ArrowLeft" circle class="cc-back" title="返回列表" @click="emit('back')" />
        <div>
          <h1 class="cc-page-title">
            {{ name }}
            <span class="cc-muted font-400">ID {{ companyId }}</span>
            <ElTag v-if="status" size="small" class="ml-6px" :type="labelOf(COMPANY_STATUS, status).type">{{ labelOf(COMPANY_STATUS, status).text }}</ElTag>
            <span v-if="snap" class="cc-health ml-6px" :class="`cc-health--${healthLevel(snap.health_score, snap.health_color)}`" title="健康分">
              {{ snap.health_score ?? '—' }}
            </span>
          </h1>
          <p class="cc-page-subtitle">客户 360：计数、元数据与定义（只读）；不含业务记录正文，个人字段已脱敏。可改标签、刷新快照。</p>
        </div>
      </div>
      <div class="flex gap-8px">
        <ElButton :icon="RefreshRight" :loading="resnapping" title="立即从各服务重取这家的数据并重算评分（记审计）" @click="resnap">刷新快照</ElButton>
        <ElButton :icon="Refresh" @click="refresh">刷新</ElButton>
      </div>
    </div>

    <ElTabs v-model="active" class="cc-detail-tabs">
      <ElTabPane v-for="tb in DETAIL_TABS" :key="tb.key" :name="tb.key" :label="tb.label" lazy>
        <div class="cc-muted mb-10px">{{ tb.hint }}</div>
        <TabState
          v-if="tb.key === 'overview'"
          :loading="ov.loading.value"
          :loaded="ov.loaded.value"
          :reason="ov.reason.value"
          :failed="ov.failed.value"
          @retry="ov.load"
        >
          <TabOverview v-if="ov.data.value" :env="ov.data.value" :company-id="companyId" @jump="(k) => (active = k)" @tags-changed="ov.load" />
        </TabState>
        <TabMembers v-else-if="tb.key === 'members'" :ref="(el) => setTabRef(tb.key, el)" :company-id="companyId" />
        <TabBilling v-else-if="tb.key === 'billing'" :ref="(el) => setTabRef(tb.key, el)" :company-id="companyId" />
        <TabBuild v-else-if="tb.key === 'build'" :ref="(el) => setTabRef(tb.key, el)" :company-id="companyId" />
        <TabLogs v-else-if="tb.key === 'logs'" :company-id="companyId" @jump="(k) => (active = k)" />
        <TabOps v-else-if="tb.key === 'ops'" :ref="(el) => setTabRef(tb.key, el)" :company-id="companyId" />
        <TabMisc v-else-if="isMisc(tb.key)" :ref="(el) => setTabRef(tb.key, el)" :company-id="companyId" :tab="tb.key" />
      </ElTabPane>
    </ElTabs>
  </ElCard>
</template>
