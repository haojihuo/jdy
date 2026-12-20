<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import { handlePartnerError, partnerErrorText } from '@/components/partner';
import type { Claim, CompanyHit, Dicts, Lead, NcAssignment, OutreachInput, Quota } from '@/service/api/partner-coop';
import {
  CLAIM_STATUS,
  FOLLOWUP_KINDS,
  NC_STATUS,
  claimLead,
  dictName,
  fetchDicts,
  fetchPartnerNcLeads,
  fetchPoolClaims,
  fetchPoolLeads,
  fmtTime,
  leftText,
  partnerNcFollowup,
  releaseClaim,
  searchCompanies,
  sendOutreach,
} from '@/service/api/partner-coop';

/**
 * 伙伴：公海池与线索（契约 §8 partner-center_pool；P3 §3，12 §7.1）。
 *   公海线索：企业公开发布的需求、自愿接受推荐的企业画像（全部脱敏）。每条最多 3 家领取；
 *             本月领取额度 = min(套餐额度, 评分档上限)，与新客线索共用。领取后 72 小时内要发出邀约，否则自动释放并扣分
 *   我的领取：对领取的线索发邀约；企业有意向后 14 天保护期
 *   新客线索：平台按评分加权分给你的新注册企业，24 小时内要首次联系（记一条跟进即可），超时收回并扣分
 *   搜索企业：需要搜索权益且评分 ≥ 70；只显示脱敏信息，只能搜到允许服务商主动联系的企业
 */
defineOptions({ name: 'PartnerCenterPool' });

const route = useRoute();
const tab = ref<'pool' | 'claims' | 'new' | 'search'>('pool');
const dicts = ref<Dicts | null>(null);
const quota = ref<Quota | null>(null);
const blocked = ref('');

// —— 公海 ——
const leads = ref<Lead[]>([]);
const leadQ = reactive({ industry: '', region: '', size: '', type: '' });
const leadLoading = ref(false);
async function loadLeads() {
  leadLoading.value = true;
  try {
    const r = await fetchPoolLeads(leadQ);
    leads.value = r.items;
    quota.value = r.quota;
    blocked.value = '';
  } catch (e) {
    blocked.value = partnerErrorText(e, '暂时无法使用公海池');
  } finally {
    leadLoading.value = false;
  }
}

async function claim(l: Lead) {
  try {
    await ElMessageBox.confirm('领取后需在 72 小时内发出邀约，否则自动释放并影响评分。确定领取？', '领取线索');
    await claimLead(l.id);
    ElMessage.success('已领取，请尽快发邀约');
    loadLeads();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '领取失败');
  }
}

// —— 我的领取 ——
const claims = ref<Claim[]>([]);
async function loadClaims() {
  try {
    const r = await fetchPoolClaims();
    claims.value = r.items;
    quota.value = r.quota;
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function release(c: Claim) {
  try {
    await ElMessageBox.confirm('释放后名额让给其他服务商，本月额度不退回。确定释放？', '释放线索');
    await releaseClaim(c.claim_id);
    loadClaims();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '操作失败');
  }
}

// —— 新客线索 ——
const ncs = ref<NcAssignment[]>([]);
async function loadNc() {
  try {
    const r = await fetchPartnerNcLeads();
    ncs.value = r.items;
    quota.value = r.quota;
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

const fuOpen = ref(false);
const fu = reactive({ leadId: 0, kind: 'phone', content: '' });
function openFollowup(a: NcAssignment) {
  Object.assign(fu, { leadId: a.lead_id, kind: 'phone', content: '' });
  fuOpen.value = true;
}

async function submitFollowup() {
  if (!fu.content.trim()) {
    ElMessage.warning('请填写跟进内容');
    return;
  }
  try {
    await partnerNcFollowup(fu.leadId, fu.kind, fu.content.trim());
    ElMessage.success('已记录跟进');
    fuOpen.value = false;
    loadNc();
  } catch (e) {
    handlePartnerError(e, '记录失败');
  }
}

// —— 搜索 ——
const hits = ref<CompanyHit[]>([]);
const sq = reactive({ keyword: '', industry: '', region: '', size: '' });
const searching = ref(false);
async function doSearch() {
  searching.value = true;
  try {
    hits.value = await searchCompanies(sq);
  } catch (e) {
    handlePartnerError(e, '搜索失败');
  } finally {
    searching.value = false;
  }
}

// —— 发邀约（三处共用） ——
const outOpen = ref(false);
const outTitle = ref('');
const outBody = reactive<OutreachInput>({ source: 'search', message: '', direction: '' });
function openOutreach(title: string, input: Partial<OutreachInput>) {
  outTitle.value = title;
  Object.assign(outBody, { source: 'search', company_ref: undefined, claim_id: undefined, assignment_id: undefined, message: '', direction: '' }, input);
  outOpen.value = true;
}

async function submitOutreach() {
  if (!outBody.message.trim()) {
    ElMessage.warning('请填写邀约内容');
    return;
  }
  try {
    await sendOutreach({ ...outBody, message: outBody.message.trim() });
    ElMessage.success('邀约已发出，企业回应前不能再发消息；7 天未回应自动关闭');
    outOpen.value = false;
    if (tab.value === 'claims') loadClaims();
    if (tab.value === 'new') loadNc();
  } catch (e) {
    handlePartnerError(e, '发送失败');
  }
}

function onTab(name: string | number) {
  if (name === 'pool') loadLeads();
  if (name === 'claims') loadClaims();
  if (name === 'new') loadNc();
}

onMounted(async () => {
  dicts.value = await fetchDicts().catch(() => null);
  const t = String(route.query.tab || '');
  if (t === 'new' || t === 'claims' || t === 'search') tab.value = t;
  onTab(tab.value);
});
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>公海池与线索</h2>
        <p>线索信息均已脱敏；企业点「有意向」后才显示企业名称。请勿私下索要联系方式。</p>
      </div>
      <div v-if="quota" class="pcp-quota">
        本月领取额度：<strong>{{ quota.used }}</strong> / {{ quota.limit < 0 ? '不限' : quota.limit }}
        <span v-if="quota.tier_cap !== null" class="pp-muted">（评分档 {{ quota.tier }} 上限 {{ quota.tier_cap }}）</span>
      </div>
    </header>

    <ElTabs v-model="tab" class="pp-card" @tab-change="onTab">
      <ElTabPane label="公海线索" name="pool">
        <ElAlert v-if="blocked" type="warning" :closable="false" :title="blocked" />
        <div class="pcp-filter">
          <ElSelect v-model="leadQ.type" placeholder="类型" clearable @change="loadLeads">
            <ElOption label="公开需求" value="public_demand" />
            <ElOption label="企业画像" value="profile" />
          </ElSelect>
          <ElSelect v-model="leadQ.industry" placeholder="行业" clearable @change="loadLeads">
            <ElOption v-for="d in dicts?.industry ?? []" :key="d.code" :label="d.name" :value="d.code" />
          </ElSelect>
          <ElSelect v-model="leadQ.region" placeholder="地区" clearable filterable @change="loadLeads">
            <ElOption v-for="d in dicts?.region ?? []" :key="d.code" :label="d.name" :value="d.code" />
          </ElSelect>
          <ElSelect v-model="leadQ.size" placeholder="规模" clearable @change="loadLeads">
            <ElOption v-for="d in dicts?.size_band ?? []" :key="d.code" :label="d.name" :value="d.code" />
          </ElSelect>
        </div>
        <ElTable v-loading="leadLoading" :data="leads">
          <ElTableColumn label="企业" prop="company_name" width="170" />
          <ElTableColumn label="类型" width="90">
            <template #default="{ row }">{{ row.type === 'public_demand' ? '公开需求' : '企业画像' }}</template>
          </ElTableColumn>
          <ElTableColumn label="内容" min-width="260">
            <template #default="{ row }">
              <template v-if="row.demand">
                <strong>{{ row.demand.title || dictName(dicts, 'demand_type', row.demand.type_code) }}</strong>
                · 预算 {{ dictName(dicts, 'price_band', row.demand.budget_band) }}
                <div class="pcp-desc">{{ row.demand.description }}</div>
              </template>
              <span v-else class="pp-muted">企业接受服务商推荐</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="画像" width="200">
            <template #default="{ row }">
              {{ [dictName(dicts, 'industry', row.industry_code), dictName(dicts, 'region', row.region_code), dictName(dicts, 'size_band', row.size_band), row.age_band]
                .filter(Boolean)
                .join(' · ') }}
            </template>
          </ElTableColumn>
          <ElTableColumn label="已领" width="80">
            <template #default="{ row }">{{ row.claim_count }}/{{ row.max_claims }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="90">
            <template #default="{ row }">
              <ElButton link type="primary" :disabled="row.claim_count >= row.max_claims" @click="claim(row)">领取</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="我的领取" name="claims">
        <ElTable :data="claims">
          <ElTableColumn label="企业" min-width="160">
            <template #default="{ row }">{{ row.lead?.company_name }}</template>
          </ElTableColumn>
          <ElTableColumn label="内容" min-width="200">
            <template #default="{ row }">{{ row.lead?.demand?.title || (row.lead?.type === 'profile' ? '企业画像' : '') }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="140">
            <template #default="{ row }">
              <ElTag size="small" :type="row.status === 'released' ? 'info' : 'primary'">{{ CLAIM_STATUS[row.status] || row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="期限" width="170">
            <template #default="{ row }">
              <span v-if="row.status === 'claimed'" :class="{ 'pcp-danger': leftText(row.followup_due_at).danger }">邀约{{ leftText(row.followup_due_at).text }}</span>
              <span v-else-if="row.protect_until">保护至 {{ fmtTime(row.protect_until) }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="180">
            <template #default="{ row }">
              <ElButton
                v-if="row.status === 'claimed'"
                link
                type="primary"
                @click="openOutreach(`向 ${row.lead?.company_name} 发邀约`, { source: 'pool', claim_id: row.claim_id })"
              >
                发邀约
              </ElButton>
              <ElButton v-if="row.status === 'claimed'" link @click="release(row)">释放</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="新客线索" name="new">
        <ElAlert type="info" :closable="false" title="分给你的新客户需在 24 小时内首次联系（电话或在线沟通后在此记录一条跟进），超时会被收回并扣分。14 天内未转化将转给其他服务商。" />
        <ElTable :data="ncs">
          <ElTableColumn label="企业" prop="company_name" min-width="160" />
          <ElTableColumn label="联系人" width="170">
            <template #default="{ row }">{{ row.contact_name || '' }} {{ row.contact_mobile || '' }}</template>
          </ElTableColumn>
          <ElTableColumn label="地区 / 行业" width="170">
            <template #default="{ row }">{{ row.region || '' }} {{ dictName(dicts, 'industry', row.industry_code) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="120">
            <template #default="{ row }">
              <ElTag size="small">{{ NC_STATUS[row.status] || row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="期限" width="170">
            <template #default="{ row }">
              <span v-if="row.status === 'assigned'" :class="{ 'pcp-danger': leftText(row.first_contact_due_at).danger }">首次联系{{ leftText(row.first_contact_due_at).text }}</span>
              <span v-else-if="row.status === 'contacted'">保护至 {{ fmtTime(row.protect_until) }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="跟进" min-width="200">
            <template #default="{ row }">
              <ElTimeline v-if="row.followups.length" class="pcp-tl">
                <ElTimelineItem v-for="(f, i) in row.followups" :key="i" :timestamp="fmtTime(f.created_at)">
                  {{ FOLLOWUP_KINDS[f.kind] || f.kind }}：{{ f.content }}
                </ElTimelineItem>
              </ElTimeline>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="160">
            <template #default="{ row }">
              <template v-if="row.status === 'assigned' || row.status === 'contacted'">
                <ElButton link type="primary" @click="openFollowup(row)">记跟进</ElButton>
                <ElButton link @click="openOutreach(`向 ${row.company_name} 发邀约`, { source: 'lead', assignment_id: row.assignment_id })">发邀约</ElButton>
              </template>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="搜索企业" name="search">
        <div class="pcp-filter">
          <ElInput v-model="sq.keyword" placeholder="企业名称关键词" clearable class="pcp-kw" @keyup.enter="doSearch" />
          <ElSelect v-model="sq.industry" placeholder="行业" clearable>
            <ElOption v-for="d in dicts?.industry ?? []" :key="d.code" :label="d.name" :value="d.code" />
          </ElSelect>
          <ElSelect v-model="sq.region" placeholder="地区" clearable filterable>
            <ElOption v-for="d in dicts?.region ?? []" :key="d.code" :label="d.name" :value="d.code" />
          </ElSelect>
          <ElSelect v-model="sq.size" placeholder="规模" clearable>
            <ElOption v-for="d in dicts?.size_band ?? []" :key="d.code" :label="d.name" :value="d.code" />
          </ElSelect>
          <ElButton type="primary" :loading="searching" @click="doSearch">搜索</ElButton>
        </div>
        <ElTable :data="hits">
          <ElTableColumn label="企业" prop="name" min-width="180" />
          <ElTableColumn label="行业" width="140">
            <template #default="{ row }">{{ dictName(dicts, 'industry', row.industry_code) }}</template>
          </ElTableColumn>
          <ElTableColumn label="地区" width="140">
            <template #default="{ row }">{{ dictName(dicts, 'region', row.region_code) || row.city }}</template>
          </ElTableColumn>
          <ElTableColumn label="规模" width="120">
            <template #default="{ row }">{{ dictName(dicts, 'size_band', row.size_band) }}</template>
          </ElTableColumn>
          <ElTableColumn label="注册时长" prop="age_band" width="120" />
          <ElTableColumn label="" width="100">
            <template #default="{ row }">
              <ElButton link type="primary" @click="openOutreach(`向 ${row.name} 发邀约`, { source: 'search', company_ref: row.company_ref })">发邀约</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>
    </ElTabs>

    <ElDialog v-model="outOpen" :title="outTitle" width="520px">
      <ElForm label-width="80px">
        <ElFormItem label="合作方向">
          <ElInput v-model="outBody.direction" maxlength="64" placeholder="如：设备巡检系统搭建" />
        </ElFormItem>
        <ElFormItem label="邀约内容" required>
          <ElInput v-model="outBody.message" type="textarea" :rows="4" maxlength="300" show-word-limit placeholder="1–300 字，不能包含联系方式" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="outOpen = false">取消</ElButton>
        <ElButton type="primary" @click="submitOutreach">发送</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="fuOpen" title="记录跟进" width="480px">
      <ElForm label-width="70px">
        <ElFormItem label="方式">
          <ElSelect v-model="fu.kind">
            <ElOption v-for="(n, k) in FOLLOWUP_KINDS" :key="k" :label="n" :value="k" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="内容" required>
          <ElInput v-model="fu.content" type="textarea" :rows="3" maxlength="1000" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="fuOpen = false">取消</ElButton>
        <ElButton type="primary" @click="submitFollowup">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.pcp-quota {
  font-size: 13px;
}

.pcp-filter {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin: 10px 0;

  .el-select {
    width: 140px;
  }
}

.pcp-kw {
  width: 220px;
}

.pcp-desc {
  display: -webkit-box;
  overflow: hidden;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pcp-danger {
  color: var(--el-color-danger);
  font-weight: 600;
}

.pcp-tl {
  padding-left: 4px;
}
</style>
