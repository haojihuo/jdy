<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElSkeleton,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatDateTime } from '@/components/billing/billing-format';
import { handlePartnerError } from '@/components/partner';
import { approveAdminReview, rejectAdminReview } from '@/service/api/partner-core';
import {
  TIER_TAG,
  type EntitlementDef,
  type Tier,
  type TierAdminIndex,
  type TierChanges,
  type TierVersion,
  entitlementText,
  fetchAdminTierVersions,
  fetchAdminTiers,
  rateText,
  updateAdminTier,
} from '@/service/api/partner-tier';
import { fetchAdminCommissionRules } from '@/service/api/partner-commission';

/**
 * 平台端「合作等级与分成规则」（routeKey platform-manage_partner-tiers；服务商体系 V2 product/20 V4、V6）。
 *   - 四个等级的门槛（有效推广组织数）、名称、说明、权益表（委托 / 沙箱 / 名录 / 线索 / 上架额度）：改了立即生效，记审计与配置版本；
 *   - 默认分成比例（首购 / 续费 / 应用）：修改要写原因，另一位平台管理员复核后生效（双人审核），按配置版本快照，计提按当时版本；
 *   - 分成规则表（按收入类型、带版本的明细规则）归 N2 的「推广佣金」页：本页留挂载位，路由存在时显示入口。
 *   - 总控口径（N2 接入）：分成比例只以 N2 分成规则表为准。本页三列比例改为读规则表当前版本（首购 / 续费 / 官方应用），
 *     编辑弹窗不再改比例（pt_tiers 里的默认费率只作展示兜底），避免两份可改的比例。
 */
defineOptions({ name: 'PlatformManagePartnerTiers' });

const router = useRouter();
const loading = ref(false);
const data = ref<TierAdminIndex | null>(null);
const tab = ref<'tiers' | 'ents' | 'versions'>('tiers');
const versions = ref<TierVersion[] | null>(null);

const defs = computed(() => data.value?.entitlement_defs ?? []);
const groups = computed(() => {
  const out: { key: string; name: string; items: EntitlementDef[] }[] = [];
  defs.value.forEach((d) => {
    let g = out.find((x) => x.key === d.group);
    if (!g) {
      g = { key: d.group, name: d.group_name, items: [] };
      out.push(g);
    }
    g.items.push(d);
  });
  return out;
});
const entRows = computed(() => defs.value.map((d) => ({ def: d })));

/** N2 分成规则页挂载位：路由已注册才给入口 */
const commissionRoute = computed(() => {
  const name = data.value?.commission_rules_route || 'platform-manage_partner-commission';
  return router.hasRoute(name as never) ? name : null;
});

async function load() {
  loading.value = true;
  try {
    data.value = await fetchAdminTiers();
  } catch (e) {
    handlePartnerError(e, '等级配置加载失败');
  } finally {
    loading.value = false;
  }
  if (tab.value === 'versions') loadVersions();
}

async function loadVersions() {
  try {
    versions.value = (await fetchAdminTierVersions()).items;
  } catch (e) {
    versions.value = [];
    handlePartnerError(e, '配置版本加载失败');
  }
}

function onTab(name: string | number) {
  if (name === 'versions' && versions.value === null) loadVersions();
}

// ---------------------------------------------------------------- 分成比例（N2 分成规则表为准）
const ruleRates = ref<Record<string, Record<string, number>> | null>(null);
const ruleVersion = ref<number | null>(null);
async function loadRuleRates() {
  try {
    const s = await fetchAdminCommissionRules();
    const m: Record<string, Record<string, number>> = {};
    s.rules.forEach((r) => {
      (m[r.revenue_type] ??= {})[r.tier_code] = r.rate_bp;
    });
    ruleRates.value = m;
    ruleVersion.value = s.version;
  } catch {
    ruleRates.value = null; // 推广佣金没上线 / 不可用：退回显示等级配置里的默认值
  }
}
/** 规则表里 (类型, 等级) → (类型, *) → 等级默认值 */
function rateOf(t: Tier, type: 'FIRST_PURCHASE' | 'RENEWAL' | 'OFFICIAL_APP'): number {
  const m = ruleRates.value?.[type];
  const v = m?.[t.code] ?? m?.['*'];
  if (v !== undefined) return v;
  return type === 'FIRST_PURCHASE' ? t.first_rate_bp : type === 'RENEWAL' ? t.renew_rate_bp : t.app_rate_bp;
}

onMounted(() => {
  load();
  loadRuleRates();
});

function tierName(code: string) {
  return data.value?.tiers.find((t) => t.code === code)?.name ?? code;
}

// ---------------------------------------------------------------- 编辑
const edit = reactive({
  visible: false,
  saving: false,
  tier: null as Tier | null,
  form: {
    name: '',
    description: '',
    min_effective_clients: 0,
    first_rate_bp: 0,
    renew_rate_bp: 0,
    app_rate_bp: 0,
  },
  ents: {} as Record<string, number | string>,
  reason: '',
});

const ratesChanged = computed(() => {
  const t = edit.tier;
  if (!t) return false;
  return (
    edit.form.first_rate_bp !== t.first_rate_bp || edit.form.renew_rate_bp !== t.renew_rate_bp || edit.form.app_rate_bp !== t.app_rate_bp
  );
});

function openEdit(t: Tier) {
  edit.tier = t;
  edit.form = {
    name: t.name,
    description: t.description ?? '',
    min_effective_clients: t.min_effective_clients,
    first_rate_bp: t.first_rate_bp,
    renew_rate_bp: t.renew_rate_bp,
    app_rate_bp: t.app_rate_bp,
  };
  edit.ents = { ...(t.entitlements ?? {}) };
  edit.reason = '';
  edit.visible = true;
}

function enumOptions(d: EntitlementDef) {
  return (d.enum_options ?? []).map((o) => (typeof o === 'string' ? { value: o, label: entitlementText(d, o) } : o));
}

async function save() {
  const t = edit.tier;
  if (!t) return;
  const changes: TierChanges = {};
  (['name', 'description', 'min_effective_clients', 'first_rate_bp', 'renew_rate_bp', 'app_rate_bp'] as const).forEach((k) => {
    const before = k === 'description' ? (t.description ?? '') : t[k];
    if (edit.form[k] !== before) (changes as Record<string, unknown>)[k] = edit.form[k];
  });
  const ents: Record<string, number | string> = {};
  Object.entries(edit.ents).forEach(([k, v]) => {
    if (t.entitlements?.[k] !== v) ents[k] = v;
  });
  if (Object.keys(ents).length) changes.entitlements = ents;
  if (!Object.keys(changes).length) {
    edit.visible = false;
    return;
  }
  if (ratesChanged.value && !edit.reason.trim()) {
    ElMessage.warning('修改分成比例要写明原因');
    return;
  }
  edit.saving = true;
  try {
    const r = await updateAdminTier(t.code, changes, edit.reason.trim());
    edit.visible = false;
    if (r.status === 'PENDING_REVIEW') ElMessage.success('分成比例修改已提交，另一位平台管理员复核后生效');
    else ElMessage.success('已保存，立即生效');
    load();
    versions.value = null;
  } catch (e) {
    handlePartnerError(e, '保存失败');
  } finally {
    edit.saving = false;
  }
}

// ---------------------------------------------------------------- 复核（比例修改）
async function approve(id: number) {
  try {
    await ElMessageBox.confirm('确认通过这次分成比例修改？通过后立即生效（新产生的计提按新比例）。', '复核', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await approveAdminReview(id);
    ElMessage.success('已通过');
    load();
    versions.value = null;
  } catch (e) {
    handlePartnerError(e, '复核失败（发起人不能复核自己的申请）');
  }
}

async function reject(id: number) {
  let reason = '';
  try {
    const r = (await ElMessageBox.prompt('驳回原因', '驳回', { inputValidator: (v: string) => Boolean(v && v.trim()) || '请填写原因' })) as { value?: string };
    reason = String(r.value ?? '');
  } catch {
    return;
  }
  try {
    await rejectAdminReview(id, reason);
    ElMessage.success('已驳回');
    load();
  } catch (e) {
    handlePartnerError(e, '驳回失败');
  }
}

function changeText(p: Record<string, any>) {
  const ch = (p?.changes ?? {}) as Record<string, unknown>;
  const before = (p?.before ?? {}) as Record<string, unknown>;
  const label: Record<string, string> = { first_rate_bp: '首购', renew_rate_bp: '续费', app_rate_bp: '应用' };
  return Object.keys(ch)
    .map((k) => (label[k] ? `${label[k]} ${rateText(before[k] as number)} → ${rateText(ch[k] as number)}` : `${k} → ${String(ch[k])}`))
    .join('；');
}
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>合作等级与分成规则</h2>
        <p>
          合作伙伴免费加入，按近 {{ data?.window_months ?? 12 }} 个月有效推广组织数自动定级；降级先通知，宽限
          {{ data?.downgrade_grace_days ?? 30 }} 天。门槛与权益改动立即生效；分成比例统一在「推广佣金 → 分成规则」维护。
        </p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
      </div>
    </header>

    <ElSkeleton v-if="loading && !data" :rows="8" animated />
    <template v-else-if="data">
      <section v-if="data.pending.length" class="pp-card">
        <div class="pp-card__head">
          <h3 class="pp-card__title">待复核的分成比例修改 <ElTag type="danger" size="small" round>{{ data.pending.length }}</ElTag></h3>
        </div>
        <ElTable :data="data.pending" size="small">
          <ElTableColumn label="等级" width="140">
            <template #default="{ row }">{{ tierName(row.payload?.tier_code ?? row.target_id) }}</template>
          </ElTableColumn>
          <ElTableColumn label="修改内容" min-width="260">
            <template #default="{ row }">{{ changeText(row.payload) }}</template>
          </ElTableColumn>
          <ElTableColumn prop="reason" label="原因" min-width="160" />
          <ElTableColumn label="发起人" width="100">
            <template #default="{ row }">{{ row.requested_by }}</template>
          </ElTableColumn>
          <ElTableColumn label="发起时间" width="160">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="140" fixed="right">
            <template #default="{ row }">
              <ElButton link type="primary" size="small" @click="approve(row.id)">通过</ElButton>
              <ElButton link type="danger" size="small" @click="reject(row.id)">驳回</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </section>

      <section class="pp-card">
        <ElTabs v-model="tab" @tab-change="onTab">
          <ElTabPane label="等级与默认分成" name="tiers">
            <ElTable :data="data.tiers" size="small">
              <ElTableColumn label="等级" min-width="150">
                <template #default="{ row }">
                  <ElTag :type="TIER_TAG[row.code] ?? 'info'" effect="dark" round>{{ row.name }}</ElTag>
                  <small class="pp-muted ml-6px">{{ row.code }}</small>
                </template>
              </ElTableColumn>
              <ElTableColumn label="门槛（有效推广组织）" width="170">
                <template #default="{ row }">{{ row.min_effective_clients > 0 ? `≥ ${row.min_effective_clients} 家` : '申请通过即可' }}</template>
              </ElTableColumn>
              <ElTableColumn label="首购分成" width="100">
                <template #default="{ row }">{{ rateText(rateOf(row, 'FIRST_PURCHASE')) }}</template>
              </ElTableColumn>
              <ElTableColumn label="续费分成" width="100">
                <template #default="{ row }">{{ rateText(rateOf(row, 'RENEWAL')) }}</template>
              </ElTableColumn>
              <ElTableColumn label="应用分成" width="100">
                <template #default="{ row }">{{ rateText(rateOf(row, 'OFFICIAL_APP')) }}</template>
              </ElTableColumn>
              <ElTableColumn label="当前伙伴数" width="110">
                <template #default="{ row }">{{ data?.counts?.[row.code] ?? 0 }}</template>
              </ElTableColumn>
              <ElTableColumn label="配置版本" width="90">
                <template #default="{ row }">v{{ row.version }}</template>
              </ElTableColumn>
              <ElTableColumn prop="description" label="说明" min-width="180" show-overflow-tooltip />
              <ElTableColumn label="操作" width="90" fixed="right">
                <template #default="{ row }">
                  <ElButton link type="primary" size="small" @click="openEdit(row)">编辑</ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
          </ElTabPane>

          <ElTabPane label="等级权益" name="ents">
            <ElTable :data="entRows" size="small">
              <ElTableColumn label="分组" width="120">
                <template #default="{ row }">{{ row.def.group_name }}</template>
              </ElTableColumn>
              <ElTableColumn label="权益" min-width="180">
                <template #default="{ row }">{{ row.def.name }}</template>
              </ElTableColumn>
              <ElTableColumn v-for="t in data.tiers" :key="t.code" :label="t.name" min-width="110">
                <template #default="{ row }">{{ entitlementText(row.def, t.entitlements?.[row.def.key]) }}</template>
              </ElTableColumn>
            </ElTable>
          </ElTabPane>

          <ElTabPane label="配置版本" name="versions">
            <ElEmpty v-if="versions && !versions.length" description="暂无版本记录" />
            <ElTable v-else :data="versions ?? []" size="small">
              <ElTableColumn label="等级" width="120">
                <template #default="{ row }">{{ tierName(row.tier_code) }}</template>
              </ElTableColumn>
              <ElTableColumn label="版本" width="70">
                <template #default="{ row }">v{{ row.version }}</template>
              </ElTableColumn>
              <ElTableColumn label="生效时间" width="160">
                <template #default="{ row }">{{ formatDateTime(row.effective_from) }}</template>
              </ElTableColumn>
              <ElTableColumn label="门槛 / 首购 / 续费 / 应用" min-width="220">
                <template #default="{ row }">
                  {{ row.snapshot?.min_effective_clients ?? '—' }} 家 / {{ rateText(row.snapshot?.first_rate_bp) }} /
                  {{ rateText(row.snapshot?.renew_rate_bp) }} / {{ rateText(row.snapshot?.app_rate_bp) }}
                </template>
              </ElTableColumn>
              <ElTableColumn label="操作人 / 审核单" width="130">
                <template #default="{ row }">{{ row.changed_by ?? '系统' }}<template v-if="row.admin_request_id"> / #{{ row.admin_request_id }}</template></template>
              </ElTableColumn>
              <ElTableColumn prop="reason" label="原因" min-width="160" show-overflow-tooltip />
            </ElTable>
          </ElTabPane>
        </ElTabs>
      </section>

      <!-- N2 分成规则页挂载位（按收入类型的明细分成规则、版本、计提） -->
      <section class="pp-card">
        <div class="pp-card__head">
          <h3 class="pp-card__title">分成规则（推广佣金）</h3>
          <ElButton v-if="commissionRoute" type="primary" link @click="router.push({ name: commissionRoute as never })">打开分成规则</ElButton>
        </div>
        <p class="pp-muted">
          分成比例以「推广佣金 → 分成规则」为准{{ ruleVersion ? `（当前 v${ruleVersion}）` : '' }}：按收入类型（首购、续费、升级、AI 点数、资源包、官方 / 第三方应用）×
          合作等级配置，带版本；计提时按付款时刻的等级取比例并快照。上表三列即规则表当前值，在本页不能修改。
        </p>
        <ElAlert v-if="!commissionRoute" type="info" :closable="false" show-icon title="推广佣金模块尚未上线，上线后这里会出现入口。" />
      </section>
    </template>

    <ElDialog v-model="edit.visible" :title="`编辑「${edit.tier?.name ?? ''}」`" width="720px" append-to-body>
      <ElForm label-width="150px" size="default">
        <ElFormItem label="名称">
          <ElInput v-model="edit.form.name" maxlength="32" />
        </ElFormItem>
        <ElFormItem label="门槛（有效推广组织）">
          <ElInputNumber v-model="edit.form.min_effective_clients" :min="0" :step="10" :disabled="edit.tier?.rank === 1" />
          <small class="pp-muted ml-8px">{{ edit.tier?.rank === 1 ? '最低等级固定为 0（申请通过即可）' : '必须高于下一级、低于上一级' }}</small>
        </ElFormItem>
        <ElFormItem label="首购 / 续费 / 应用分成">
          <span v-if="edit.tier">
            {{ rateText(rateOf(edit.tier, 'FIRST_PURCHASE')) }} / {{ rateText(rateOf(edit.tier, 'RENEWAL')) }} / {{ rateText(rateOf(edit.tier, 'OFFICIAL_APP')) }}
          </span>
          <ElButton v-if="commissionRoute" link type="primary" class="ml-8px" @click="router.push({ name: commissionRoute as never })">到分成规则修改</ElButton>
          <div><small class="pp-muted">分成比例统一在「推广佣金 → 分成规则」维护（带版本），这里只展示。</small></div>
        </ElFormItem>
        <ElFormItem v-if="ratesChanged" label="修改原因" required>
          <ElInput v-model="edit.reason" maxlength="255" placeholder="分成比例修改需另一位平台管理员复核后生效" />
        </ElFormItem>
        <ElFormItem label="说明">
          <ElInput v-model="edit.form.description" type="textarea" :rows="2" maxlength="500" />
        </ElFormItem>
        <template v-for="g in groups" :key="g.key">
          <h4 class="pt-group">{{ g.name }}</h4>
          <ElFormItem v-for="d in g.items" :key="d.key" :label="d.name">
            <ElSwitch
              v-if="d.type === 'BOOL'"
              :model-value="Boolean(Number(edit.ents[d.key] ?? 0))"
              @update:model-value="(v: string | number | boolean) => (edit.ents[d.key] = v ? 1 : 0)"
            />
            <ElSelect v-else-if="d.type === 'ENUM'" v-model="edit.ents[d.key]" style="width: 200px">
              <ElOption v-for="o in enumOptions(d)" :key="o.value" :label="o.label" :value="o.value" />
            </ElSelect>
            <template v-else>
              <ElInputNumber
                :model-value="Number(edit.ents[d.key] ?? 0)"
                :min="0"
                @update:model-value="(v: number | undefined) => (edit.ents[d.key] = Number(v ?? 0))"
              />
              <small v-if="d.unit" class="pp-muted ml-8px">{{ d.unit }}</small>
            </template>
          </ElFormItem>
        </template>
      </ElForm>
      <template #footer>
        <ElButton @click="edit.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="edit.saving" @click="save">{{ ratesChanged ? '提交复核' : '保存' }}</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.pt-rates {
  display: flex;
  gap: 8px;
}

.pt-group {
  margin: 14px 0 8px;
  padding-left: 8px;
  font-size: 13px;
  font-weight: 600;
  border-left: 3px solid var(--el-color-primary);
}
</style>
