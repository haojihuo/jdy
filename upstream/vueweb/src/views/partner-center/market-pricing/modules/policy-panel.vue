<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElCollapse, ElCollapseItem, ElOption, ElSelect, ElTable, ElTableColumn, ElTag, vLoading } from 'element-plus';
import { formatDate } from '@/components/billing/billing-format';
import {
  PRODUCT_TYPES,
  RULE_GROUPS,
  SellerFeatureOff,
  featureName,
  handleSellerError,
  isFeatureOff,
  layerName,
  optionsOf,
} from '@/components/market-seller';
import { fetchPartnerPolicy } from '@/service/api/market-partner';
import { fieldGroup, fieldLabel, valueText } from './rule-text';

/**
 * 定价助手 ·「我的规则」：对我（可选：某件商品 / 某类商品）生效的全部规则字段，按 A~L 分组，
 * 每条给出人话、来源层（全局 / 类目 / 伙伴等级……）和是否被上层锁定。规则变更公告也放在这里（M2 §4.3：提前 7 天通知，佣金上调提前 30 天）。
 */
defineOptions({ name: 'PricingPolicyPanel' });

const props = defineProps<{ products: { id: number; title: string }[] }>();

const q = reactive({ product_id: null as number | null, product_type: '' });
const loading = ref(false);
const fields = ref<Api.MarketPartner.PolicyField[]>([]);
const notices = ref<any[]>([]);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const opened = ref<string[]>(['A', 'B', 'C', 'D']);

async function load() {
  loading.value = true;
  try {
    const params: Record<string, any> = {};
    if (q.product_id) params.product_id = q.product_id;
    if (q.product_type) params.product_type = q.product_type;
    const r = await fetchPartnerPolicy(params);
    fields.value = r.fields;
    notices.value = Array.isArray(r.notices) ? r.notices : [];
    off.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = f;
    else handleSellerError(e, '规则加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(load);

const groups = computed(() => {
  const map = new Map<string, Api.MarketPartner.PolicyField[]>();
  for (const f of fields.value) {
    const g = fieldGroup(f);
    map.set(g, [...(map.get(g) ?? []), f]);
  }
  return [...map.entries()].sort(([a], [b]) => a.localeCompare(b)).map(([g, list]) => ({ g, name: RULE_GROUPS[g] ?? g, list }));
});
</script>

<template>
  <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature) || '定价规则'" :not-ready="off.notReady" @retry="load" />
  <div v-else v-loading="loading">
    <div class="ms-toolbar">
      <ElSelect v-model="q.product_id" placeholder="全部商品（通用规则）" clearable filterable @change="load">
        <ElOption v-for="p in props.products" :key="p.id" :label="p.title" :value="p.id" />
      </ElSelect>
      <ElSelect v-model="q.product_type" placeholder="全部商品类型" clearable @change="load">
        <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :label="o.label" :value="o.value" />
      </ElSelect>
      <span class="ms-toolbar__grow" />
      <ElButton @click="load">刷新</ElButton>
    </div>

    <ElAlert
      v-for="(n, i) in notices"
      :key="i"
      type="warning"
      :closable="false"
      show-icon
      class="pl-notice"
      :title="n.title ?? n.text ?? '规则变更公告'"
      :description="`${n.content ?? n.summary ?? ''}${n.effective_from ? `（${formatDate(n.effective_from)} 生效）` : ''}`"
    />

    <p class="ms-sub">
      平台按「全局 → 类目 → 商品类型 → 角色套餐 → 伙伴等级 → 伙伴合同 → 单品特批」逐层合并规则；标「锁定」的字段由上层定死，下层只能更严。
      已售订单按下单时的价格快照结算，规则变化不追溯。
    </p>

    <ElCollapse v-if="groups.length" v-model="opened">
      <ElCollapseItem v-for="grp in groups" :key="grp.g" :name="grp.g" :title="`${grp.name}（${grp.list.length}）`">
        <ElTable :data="grp.list" size="small">
          <ElTableColumn label="规则" min-width="160">
            <template #default="{ row }">{{ fieldLabel(row) }}</template>
          </ElTableColumn>
          <ElTableColumn label="对你生效的值" min-width="280">
            <template #default="{ row }"><span class="pl-value">{{ valueText(row) }}</span></template>
          </ElTableColumn>
          <ElTableColumn label="来源" width="160">
            <template #default="{ row }">
              {{ layerName(row.layer) }}
              <div v-if="row.rule" class="ms-sub ms-mono">{{ row.rule }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="80">
            <template #default="{ row }"><ElTag v-if="row.locked" type="danger" size="small">锁定</ElTag></template>
          </ElTableColumn>
        </ElTable>
      </ElCollapseItem>
    </ElCollapse>
    <p v-else-if="!loading" class="ms-sub">暂无规则数据</p>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.pl-notice {
  margin-bottom: 8px;
}

.pl-value {
  color: var(--el-text-color-primary);
}
</style>
