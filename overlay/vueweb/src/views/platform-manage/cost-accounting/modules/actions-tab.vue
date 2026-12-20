<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElInputNumber, ElMessage, ElTable, ElTableColumn, ElTag, ElTooltip } from 'element-plus';
import type { CostActionRow, CostPriceRow } from '@/service/api/cost-accounting';
import { costApi } from '@/service/api/cost-accounting';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { BASIS_LABEL, STATUS_LABEL, num, pct, times, yuan } from './format';

defineOptions({ name: 'CostActionsTab' });

const props = defineProps<{ month: string }>();

const loading = ref(false);
const rows = ref<CostActionRow[]>([]);
const prices = ref<CostPriceRow[]>([]);
const priceSource = ref('cost_actions');
const editable = ref(true);
const pointsMode = ref('estimate');

const charged = computed(() => rows.value.filter((r) => r.status !== 'free'));
const free = computed(() => rows.value.filter((r) => r.status === 'free'));

async function load() {
  loading.value = true;
  try {
    const [a, p] = await Promise.all([costApi.actions({ month: props.month }), costApi.priceTable()]);
    rows.value = a.items;
    pointsMode.value = a.points_mode;
    prices.value = p.items;
    priceSource.value = p.source;
    editable.value = p.editable;
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '加载动作失败'));
  } finally {
    loading.value = false;
  }
}

watch(() => props.month, load);
onMounted(load);

const dlg = ref(false);
const saving = ref(false);
const form = reactive({ key: '', name: '', basis: 'run', points: 0, min_points: 0, extra_per_10k: 0, note: '' as string | null });

function edit(p: CostPriceRow, suggested?: number | null) {
  Object.assign(form, {
    key: p.action_key,
    name: p.name,
    basis: p.basis,
    points: suggested ?? p.points,
    min_points: p.min_points,
    extra_per_10k: p.extra_per > 0 ? p.extra_points : 0,
    note: p.note,
  });
  dlg.value = true;
}

function editFromAction(r: CostActionRow) {
  const p = prices.value.find((x) => x.action_key === r.action_key);
  if (p) edit(p, r.suggested_points);
}

async function save() {
  saving.value = true;
  try {
    const r = await costApi.savePrice(form.key, { points: form.points, min_points: form.min_points, extra_per_10k: form.extra_per_10k, note: form.note });
    ElMessage.success(`已保存，本月 ${r.repriced_runs} 次动作已按新点数重估`);
    dlg.value = false;
    await load();
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <div v-loading="loading">
    <p class="tip">
      按客户眼里的「一次」看（问一个问题、搭一套系统、识别一张证照……）：这一次花了多少、扣了几点、够不够。
      这里的点数一律按价目表算（内部企业、免扣的也照价算），看的是「这个价定得对不对」；统一点数实际扣了多少看「实扣」那一列。
      倍数低于目标时，按「成本 × 目标倍数」取整给出建议点数。
    </p>
    <ElTable :data="charged" size="small" border>
      <ElTableColumn prop="name" label="动作" min-width="170" fixed />
      <ElTableColumn label="现价" width="110">
        <template #default="{ row }">{{ row.current_points }} 点/{{ row.unit_label }}</template>
      </ElTableColumn>
      <ElTableColumn label="次数" width="70" align="right">
        <template #default="{ row }">{{ num(row.runs) }}</template>
      </ElTableColumn>
      <ElTableColumn label="每次成本" width="100" align="right">
        <template #default="{ row }">{{ yuan(row.avg_cost_yuan, 4) }}</template>
      </ElTableColumn>
      <ElTableColumn label="每次扣点" width="90" align="right">
        <template #default="{ row }">{{ row.avg_points }}</template>
      </ElTableColumn>
      <ElTableColumn label="点数收入" width="100" align="right">
        <template #default="{ row }">{{ yuan(row.revenue_yuan) }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="pointsMode !== 'estimate'" label="实扣点数" width="90" align="right">
        <template #default="{ row }">{{ row.ledger_points ?? '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="真实成本" width="110" align="right">
        <template #default="{ row }">{{ yuan(row.cost_yuan, 4) }}</template>
      </ElTableColumn>
      <ElTableColumn label="毛利率" width="80" align="right">
        <template #default="{ row }">{{ pct(row.margin_rate) }}</template>
      </ElTableColumn>
      <ElTableColumn label="倍数" width="100">
        <template #default="{ row }">
          <ElTag :type="STATUS_LABEL[row.status as keyof typeof STATUS_LABEL].type" size="small">{{ times(row.multiple) }} · {{ STATUS_LABEL[row.status as keyof typeof STATUS_LABEL].text }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="建议" min-width="220">
        <template #default="{ row }">
          <template v-if="row.suggestion">
            <span :class="row.suggested_points > row.current_points ? 'bad' : 'good'">{{ row.suggestion }}</span>
            <ElButton v-if="editable" link type="primary" size="small" @click="editFromAction(row)">按建议改</ElButton>
          </template>
          <span v-else class="muted">—</span>
        </template>
      </ElTableColumn>
    </ElTable>

    <div class="section-title">不扣点的动作（成本由平台承担）</div>
    <ElTable :data="free" size="small" border>
      <ElTableColumn prop="name" label="动作" min-width="200" />
      <ElTableColumn label="次数 / 数量" width="120" align="right">
        <template #default="{ row }">{{ num(row.runs) }} / {{ num(row.qty, 2) }}</template>
      </ElTableColumn>
      <ElTableColumn label="真实成本" width="120" align="right">
        <template #default="{ row }">{{ yuan(row.cost_yuan, 4) }}</template>
      </ElTableColumn>
      <ElTableColumn prop="note" label="说明" min-width="200" />
    </ElTable>

    <div class="section-title">价目表（用来估点数）</div>
    <ElAlert
      v-if="!editable"
      type="info"
      :closable="false"
      class="mb-8px"
      title="统一点数的价目表已经启用，这里只读，以它为准。要调价请到「套餐与计费」里的点数价目（涨价要提前 30 天公告）。"
    />
    <p v-else class="tip">统一点数还没上线，先按方案 44 的价目表估。改这里只影响本页的估算，不影响客户。</p>
    <ElTable :data="prices.filter((p) => p.basis !== 'free')" size="small" border>
      <ElTableColumn prop="name" label="动作" min-width="200" />
      <ElTableColumn label="怎么算" width="100">
        <template #default="{ row }">{{ BASIS_LABEL[row.basis] }}</template>
      </ElTableColumn>
      <ElTableColumn label="点数" width="130">
        <template #default="{ row }">
          {{ row.points }} 点/{{ row.unit_label }}<span v-if="row.min_points > 0">（起步 {{ row.min_points }}）</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="超长加点" width="150">
        <template #default="{ row }">
          <span v-if="row.extra_per > 0">每多 {{ num(row.extra_per) }} 词元 +{{ row.extra_points }}</span>
          <span v-else class="muted">—</span>
        </template>
      </ElTableColumn>
      <ElTableColumn prop="note" label="说明" min-width="200" show-overflow-tooltip />
      <ElTableColumn v-if="editable" label="" width="70">
        <template #default="{ row }">
          <ElButton link type="primary" size="small" @click="edit(row)">改</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>

    <ElDialog v-model="dlg" :title="`改价目：${form.name}`" width="460px">
      <ElForm label-width="110px">
        <ElFormItem label="点数">
          <ElInputNumber v-model="form.points" :min="0" :step="1" />
        </ElFormItem>
        <ElFormItem v-if="form.basis === 'form'" label="起步点数">
          <ElInputNumber v-model="form.min_points" :min="0" :step="1" />
        </ElFormItem>
        <ElFormItem v-if="form.basis === 'run'" label="超长加点">
          <ElTooltip content="超过 1 万词元（不算命中缓存）后，每多 1 万加几点；0 = 不加">
            <ElInputNumber v-model="form.extra_per_10k" :min="0" :step="1" />
          </ElTooltip>
        </ElFormItem>
        <ElFormItem label="说明">
          <ElInput v-model="form.note" maxlength="255" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="dlg = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped src="./shared.css"></style>
