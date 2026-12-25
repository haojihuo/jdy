<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDialog,
  ElDrawer,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import type { Hold, Listing, Promotion, ReviewDetail, ReviewItem, SensitiveWord } from '@/service/api/partner-coop';
import {
  decideProfileReview,
  deleteAdminDict,
  deletePromotion,
  deleteSensitiveWord,
  fetchAdminConfig,
  fetchAdminDicts,
  fetchHolds,
  fetchListings,
  fetchProfileReview,
  fetchProfileReviews,
  fetchPromotions,
  fetchSensitiveWords,
  fmtTime,
  liftHold,
  recomputeDirectory,
  saveAdminConfig,
  saveAdminDict,
  savePromotion,
  saveSensitiveWord,
} from '@/service/api/partner-coop';
import PartnerAuthImage from '@/components/partner/auth-image.vue';
import { openAuthFile } from '@/components/partner/auth-file';
import { jdy2SanitizeRichHtml } from '@/utils/jdy2-rich-html';

/**
 * 平台：名录与推广位（契约 §8 platform-manage_partner-directory；P3 §1、§6）。
 *   主页审核：新旧版本对照，逐字段写驳回原因（2 个工作日内审完，超时标红）
 *   名录：每个伙伴是否上名录、未上的原因、排序分构成；可手动触发重算（每天 02:00 自动全量）
 *   推广位：付费推广（每页最多 3 个，第 1/5/9 位，且伙伴本身必须在名录中）
 *   处罚限制：下架、限制主动联系（含举报自动触发的），可提前解除
 *   规则与字典：排序权重（付费加权硬上限 15%）、答复时限等；字典、敏感词
 */
defineOptions({ name: 'PlatformManagePartnerDirectory' });

const tab = ref('reviews');

// —— 审核 ——
const reviewStatus = ref('pending');
const reviews = ref<ReviewItem[]>([]);
const review = ref<ReviewDetail | null>(null);
const reviewId = ref<number | null>(null);
const reasons = reactive<Record<string, string>>({ logo: '', brand_name: '', slogan: '', intro: '', qualifications: '', cases: '' });
const REASON_FIELDS: Record<string, string> = { logo: 'Logo', brand_name: '品牌名', slogan: '一句话介绍', intro: '公司简介', qualifications: '资质证书', cases: '服务案例' };

async function loadReviews() {
  try {
    reviews.value = await fetchProfileReviews(reviewStatus.value);
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function openReview(r: ReviewItem) {
  reviewId.value = r.id;
  Object.keys(reasons).forEach(k => (reasons[k] = ''));
  try {
    review.value = await fetchProfileReview(r.id);
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function decide(approve: boolean) {
  if (!reviewId.value) return;
  const filled = Object.fromEntries(Object.entries(reasons).filter(([, v]) => v.trim()));
  if (!approve && !Object.keys(filled).length) {
    ElMessage.warning('驳回请至少写一个字段的原因');
    return;
  }
  try {
    await decideProfileReview(reviewId.value, approve, filled);
    ElMessage.success(approve ? '已通过，新版本即时生效' : '已驳回');
    reviewId.value = null;
    review.value = null;
    loadReviews();
  } catch (e) {
    handlePartnerError(e, '操作失败');
  }
}

// —— 名录 ——
const listed = ref<'' | '0' | '1'>('');
const listings = ref<Listing[]>([]);
const listLoading = ref(false);
async function loadListings() {
  listLoading.value = true;
  try {
    listings.value = await fetchListings(listed.value);
  } catch (e) {
    handlePartnerError(e, '加载失败');
  } finally {
    listLoading.value = false;
  }
}

async function recompute(sid?: number) {
  try {
    await recomputeDirectory(sid);
    ElMessage.success('已重算');
    loadListings();
  } catch (e) {
    handlePartnerError(e, '重算失败');
  }
}

// —— 推广 ——
const promotions = ref<Promotion[]>([]);
const promoOpen = ref(false);
const promo = reactive({ subject_id: undefined as number | undefined, range: [] as string[], note: '' });
async function loadPromotions() {
  try {
    promotions.value = await fetchPromotions();
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function addPromotion() {
  if (!promo.subject_id || promo.range.length !== 2) {
    ElMessage.warning('请填写伙伴主体 id 和起止时间');
    return;
  }
  try {
    await savePromotion({ subject_id: promo.subject_id, starts_at: promo.range[0], ends_at: promo.range[1], note: promo.note });
    promoOpen.value = false;
    loadPromotions();
  } catch (e) {
    handlePartnerError(e, '保存失败');
  }
}

async function removePromotion(p: Promotion) {
  try {
    await ElMessageBox.confirm(`删除 ${p.partner_name} 的推广？`, '删除推广');
    await deletePromotion(p.id);
    loadPromotions();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '删除失败');
  }
}

// —— 处罚 ——
const holds = ref<Hold[]>([]);
async function loadHolds() {
  try {
    holds.value = await fetchHolds();
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function lift(h: Hold) {
  try {
    await ElMessageBox.confirm(`提前解除 ${h.partner_name} 的「${h.kind === 'DELIST' ? '下架' : '限制主动联系'}」？`, '解除限制');
    await liftHold(h.id);
    loadHolds();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '操作失败');
  }
}

// —— 规则 ——
const cfg = ref<Record<string, unknown>>({});
const defaults = ref<Record<string, unknown>>({});
const hardCap = ref(15);
const weights = reactive({ score: 35, match: 25, response: 15, activity: 10 });
const NUM_KEYS: Record<string, string> = {
  paid_weight_max: '付费加权上限（%，≤15）',
  sla_hours_default: '默认答复时限（小时）',
  overdue_to_expire_hours: '超时后多久关闭（小时）',
  need_info_days: '待补充信息有效期（天）',
  confirm_days: '伙伴发起申请企业确认期（天）',
  max_partners_per_demand: '一张需求单最多发给几家',
  max_pending_per_company: '企业同时待答复上限',
  coop_reject_cooldown_days: '被拒后再次发起冷却（天）',
  outreach_decline_cooldown_days: '邀约被拒冷却（天）',
  outreach_weekly_fallback: '企业每周接收邀约默认上限',
  outreach_daily_default: '伙伴每日邀约默认上限',
  search_min_score: '搜索企业最低评分',
  listing_min_score: '上名录最低评分',
  pool_claim_max_per_lead: '每条线索最多领取家数',
  pool_followup_hours: '领取后发邀约时限（小时）',
  promo_slots_per_page: '每页推广位数（≤3）',
  frozen_auto_end_days: '冻结多久自动结束（天）',
  report_auto_threshold: '一周内被几家举报 / 拉黑自动限制',
  newcomer_slots: '第一页新入驻曝光位',
};
const weightSum = computed(() => weights.score + weights.match + weights.response + weights.activity + Number(cfg.value.paid_weight_max ?? 0));

async function loadConfig() {
  try {
    const r = await fetchAdminConfig();
    cfg.value = { ...r.values };
    defaults.value = r.defaults;
    hardCap.value = r.paid_hard_cap;
    Object.assign(weights, (r.values.weights as Record<string, number>) ?? {});
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function saveConfig() {
  const values: Record<string, unknown> = { weights: { ...weights } };
  Object.keys(NUM_KEYS).forEach(k => {
    if (cfg.value[k] !== undefined) values[k] = Number(cfg.value[k]);
  });
  values.sla_skip_weekend = Boolean(cfg.value.sla_skip_weekend);
  try {
    await saveAdminConfig(values);
    ElMessage.success('已保存，次日全量重算后排序生效（或手动重算）');
    loadConfig();
  } catch (e) {
    handlePartnerError(e, '保存失败');
  }
}

// —— 字典与敏感词 ——
const dictKind = ref('capability_tag');
const dictRows = ref<{ id: number; kind: string; code: string; name: string; sort: number; enabled: boolean | number; parent_code?: string | null }[]>([]);
const DICT_KINDS: Record<string, string> = {
  capability_tag: '能力标签',
  industry: '行业',
  region: '地区',
  qualification_type: '资质类型',
  demand_type: '需求类型',
  price_band: '报价区间',
  size_band: '规模',
  reject_reason: '拒绝原因',
  end_reason: '结束原因',
  report_category: '举报类型',
};
async function loadDicts() {
  try {
    dictRows.value = await fetchAdminDicts(dictKind.value);
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function addDict() {
  try {
    const { value: code } = await ElMessageBox.prompt('编码（英文 / 数字）', '新增字典项');
    const { value: name } = await ElMessageBox.prompt('名称', '新增字典项');
    await saveAdminDict({ kind: dictKind.value, code, name, sort: (dictRows.value.length + 1) * 10, enabled: true });
    loadDicts();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '保存失败');
  }
}

async function toggleDict(row: { id: number; kind: string; code: string; name: string; sort: number; enabled: boolean | number }) {
  try {
    await saveAdminDict({ id: row.id, kind: row.kind, code: row.code, name: row.name, sort: row.sort, enabled: !row.enabled });
    loadDicts();
  } catch (e) {
    handlePartnerError(e, '保存失败');
  }
}

async function removeDict(id: number) {
  try {
    await deleteAdminDict(id);
    loadDicts();
  } catch (e) {
    handlePartnerError(e, '删除失败');
  }
}

const words = ref<SensitiveWord[]>([]);
const wordForm = reactive<SensitiveWord>({ pattern: '', kind: 'word', scope: 'all', action: 'block', enabled: true });
async function loadWords() {
  try {
    words.value = await fetchSensitiveWords();
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function addWord() {
  if (!wordForm.pattern.trim()) return;
  try {
    await saveSensitiveWord({ ...wordForm, pattern: wordForm.pattern.trim() });
    wordForm.pattern = '';
    loadWords();
  } catch (e) {
    handlePartnerError(e, '保存失败');
  }
}

async function removeWord(id?: number) {
  if (!id) return;
  try {
    await deleteSensitiveWord(id);
    loadWords();
  } catch (e) {
    handlePartnerError(e, '删除失败');
  }
}

function onTab(name: string | number) {
  const loaders: Record<string, () => void> = {
    reviews: loadReviews,
    listings: loadListings,
    promotions: loadPromotions,
    holds: loadHolds,
    config: loadConfig,
    dicts: () => {
      loadDicts();
      loadWords();
    },
  };
  loaders[String(name)]?.();
}

onMounted(() => onTab(tab.value));
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>名录与推广位</h2>
        <p>主页审核、名录状态与排序、付费推广、处罚限制和规则配置。</p>
      </div>
    </header>

    <ElTabs v-model="tab" class="pp-card" @tab-change="onTab">
      <ElTabPane label="主页审核" name="reviews">
        <ElSelect v-model="reviewStatus" class="pd-mb" @change="loadReviews">
          <ElOption label="待审核" value="pending" />
          <ElOption label="已通过" value="approved" />
          <ElOption label="已驳回" value="rejected" />
        </ElSelect>
        <ElTable :data="reviews">
          <ElTableColumn label="伙伴" prop="partner_name" min-width="180" />
          <ElTableColumn label="提交时间" width="170">
            <template #default="{ row }">
              <span :class="{ 'pd-danger': row.overdue }">{{ fmtTime(row.submitted_at) }}</span>
              <ElTag v-if="row.overdue" type="danger" size="small">超 2 个工作日</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="100">
            <template #default="{ row }">
              <ElButton link type="primary" @click="openReview(row)">{{ row.status === 'pending' ? '审核' : '查看' }}</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="名录" name="listings">
        <div class="pd-mb pd-row">
          <ElSelect v-model="listed" @change="loadListings">
            <ElOption label="全部" value="" />
            <ElOption label="在名录" value="1" />
            <ElOption label="未上名录" value="0" />
          </ElSelect>
          <ElButton @click="recompute()">全量重算</ElButton>
        </div>
        <ElTable v-loading="listLoading" :data="listings">
          <ElTableColumn label="伙伴" prop="name" min-width="160" />
          <ElTableColumn label="主体 id" prop="subject_id" width="90" />
          <ElTableColumn label="状态" width="100">
            <template #default="{ row }">
              <ElTag :type="row.listed ? 'success' : 'info'" size="small">{{ row.listed ? '在名录' : '未上' }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="未上原因" min-width="220">
            <template #default="{ row }">{{ row.reasons.map((x: { text: string }) => x.text).join('；') }}</template>
          </ElTableColumn>
          <ElTableColumn label="评分 / 档" width="110">
            <template #default="{ row }">{{ row.score }} / {{ row.tier || (row.in_protection ? '保护期' : '—') }}</template>
          </ElTableColumn>
          <ElTableColumn label="排序分" width="90" prop="rank_base" />
          <ElTableColumn label="付费加权" width="90">
            <template #default="{ row }">{{ row.paid_boost }}<ElTag v-if="row.promo" size="small" type="warning">推广</ElTag></template>
          </ElTableColumn>
          <ElTableColumn label="重算" width="150">
            <template #default="{ row }">{{ fmtTime(row.recomputed_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="80">
            <template #default="{ row }">
              <ElButton link @click="recompute(row.subject_id)">重算</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="推广位" name="promotions">
        <ElButton class="pd-mb" type="primary" @click="promoOpen = true">新增推广</ElButton>
        <ElTable :data="promotions">
          <ElTableColumn label="伙伴" prop="partner_name" min-width="160" />
          <ElTableColumn label="开始" width="170">
            <template #default="{ row }">{{ fmtTime(row.starts_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="结束" width="170">
            <template #default="{ row }">{{ fmtTime(row.ends_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="备注" prop="note" />
          <ElTableColumn label="" width="80">
            <template #default="{ row }">
              <ElButton link type="danger" @click="removePromotion(row)">删除</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="处罚限制" name="holds">
        <ElTable :data="holds">
          <ElTableColumn label="伙伴" prop="partner_name" min-width="160" />
          <ElTableColumn label="类型" width="130">
            <template #default="{ row }">
              <ElTag :type="row.kind === 'DELIST' ? 'danger' : 'warning'" size="small">{{ row.kind === 'DELIST' ? '下架' : '限制主动联系' }}</ElTag>
              <ElTag v-if="row.ref === 'auto'" size="small" type="info">自动</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="至" width="170">
            <template #default="{ row }">{{ fmtTime(row.until) }}</template>
          </ElTableColumn>
          <ElTableColumn label="原因" prop="reason" min-width="200" />
          <ElTableColumn label="" width="100">
            <template #default="{ row }">
              <ElButton link type="primary" @click="lift(row)">提前解除</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="规则配置" name="config">
        <ElForm label-width="230px" class="pd-cfg">
          <ElAlert type="info" :closable="false" :title="`四项权重 + 付费加权上限之和不能超过 100；付费加权硬上限 ${hardCap}%（当前合计 ${weightSum}）`" />
          <ElFormItem label="评分权重">
            <ElInputNumber v-model="weights.score" :min="0" :max="100" />
          </ElFormItem>
          <ElFormItem label="匹配度权重">
            <ElInputNumber v-model="weights.match" :min="0" :max="100" />
          </ElFormItem>
          <ElFormItem label="响应速度权重">
            <ElInputNumber v-model="weights.response" :min="0" :max="100" />
          </ElFormItem>
          <ElFormItem label="活跃度权重">
            <ElInputNumber v-model="weights.activity" :min="0" :max="100" />
          </ElFormItem>
          <ElFormItem label="答复时限跳过周末">
            <ElSwitch :model-value="Boolean(cfg.sla_skip_weekend)" @update:model-value="(v: string | number | boolean) => (cfg.sla_skip_weekend = Boolean(v))" />
          </ElFormItem>
          <ElFormItem v-for="(label, key) in NUM_KEYS" :key="key" :label="label">
            <ElInputNumber
              :model-value="Number(cfg[key] ?? defaults[key] ?? 0)"
              :min="0"
              :max="key === 'paid_weight_max' ? hardCap : undefined"
              @update:model-value="(v: number | undefined) => (cfg[key] = v ?? 0)"
            />
          </ElFormItem>
          <ElFormItem>
            <ElButton type="primary" @click="saveConfig">保存</ElButton>
          </ElFormItem>
        </ElForm>
      </ElTabPane>

      <ElTabPane label="字典与敏感词" name="dicts">
        <div class="pd-split">
          <div>
            <div class="pd-row pd-mb">
              <ElSelect v-model="dictKind" @change="loadDicts">
                <ElOption v-for="(n, k) in DICT_KINDS" :key="k" :label="n" :value="k" />
              </ElSelect>
              <ElButton @click="addDict">新增</ElButton>
            </div>
            <ElTable :data="dictRows" max-height="520">
              <ElTableColumn label="编码" prop="code" width="140" />
              <ElTableColumn label="名称" prop="name" />
              <ElTableColumn label="启用" width="80">
                <template #default="{ row }">
                  <ElSwitch :model-value="Boolean(row.enabled)" @change="toggleDict(row)" />
                </template>
              </ElTableColumn>
              <ElTableColumn label="" width="70">
                <template #default="{ row }">
                  <ElButton link type="danger" @click="removeDict(row.id)">删除</ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
          </div>
          <div>
            <ElAlert type="info" :closable="false" title="电话、微信、QQ、邮箱、网址由内置规则识别；这里配置额外的违禁词 / 导流说法。block=主页拦截，mask=对话打码，flag=只记录。" />
            <div class="pd-row pd-mb">
              <ElInput v-model="wordForm.pattern" placeholder="词或正则" class="pd-w200" />
              <ElSelect v-model="wordForm.kind" class="pd-w100">
                <ElOption label="词" value="word" />
                <ElOption label="正则" value="regex" />
              </ElSelect>
              <ElSelect v-model="wordForm.scope" class="pd-w100">
                <ElOption label="全部" value="all" />
                <ElOption label="主页" value="profile" />
                <ElOption label="对话" value="message" />
              </ElSelect>
              <ElSelect v-model="wordForm.action" class="pd-w100">
                <ElOption label="拦截" value="block" />
                <ElOption label="打码" value="mask" />
                <ElOption label="记录" value="flag" />
              </ElSelect>
              <ElButton @click="addWord">添加</ElButton>
            </div>
            <ElTable :data="words" max-height="480">
              <ElTableColumn label="词" prop="pattern" />
              <ElTableColumn label="范围" prop="scope" width="90" />
              <ElTableColumn label="动作" prop="action" width="80" />
              <ElTableColumn label="" width="70">
                <template #default="{ row }">
                  <ElButton link type="danger" @click="removeWord(row.id)">删除</ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
          </div>
        </div>
      </ElTabPane>
    </ElTabs>

    <ElDrawer :model-value="reviewId !== null" size="900px" title="主页审核" @close="reviewId = null">
      <template v-if="review">
        <h3>{{ review.partner_name }}</h3>
        <div class="pd-compare">
          <section v-for="(v, idx) in [review.live, review.version]" :key="idx" class="pd-col">
            <h4>{{ idx === 0 ? '当前线上版本' : '本次提交' }}</h4>
            <template v-if="v">
              <PartnerAuthImage v-if="v.logo_url" :src="v.logo_url" class="pd-logo" alt="logo" />
              <div><strong>{{ v.brand_name }}</strong> {{ v.slogan }}</div>
              <!-- eslint-disable-next-line vue/no-v-html -->
              <div class="pd-intro" v-html="jdy2SanitizeRichHtml(v.intro)"></div>
              <h5>资质（{{ v.qualifications.length }}）</h5>
              <div v-for="(q, i) in v.qualifications" :key="i">
                {{ q.name }} · {{ q.cert_no }} · 至 {{ q.valid_to || '长期' }}
                <a v-for="(u, j) in q.images ?? []" :key="j" href="#" @click.prevent="openAuthFile(u)">[图{{ j + 1 }}]</a>
              </div>
              <h5>案例（{{ v.cases.length }}）</h5>
              <div v-for="(c, i) in v.cases" :key="i">{{ c.title }} — {{ c.client_name }}：{{ c.summary }}</div>
            </template>
            <span v-else class="pp-muted">无</span>
          </section>
        </div>
        <template v-if="review.version.status === 'pending'">
          <h4>驳回原因（逐字段，留空表示该字段无问题）</h4>
          <ElForm label-width="100px">
            <ElFormItem v-for="(n, k) in REASON_FIELDS" :key="k" :label="n">
              <ElInput v-model="reasons[k]" />
            </ElFormItem>
          </ElForm>
          <div class="pd-row">
            <ElButton type="primary" @click="decide(true)">通过</ElButton>
            <ElButton type="danger" @click="decide(false)">驳回</ElButton>
          </div>
        </template>
      </template>
    </ElDrawer>

    <ElDialog v-model="promoOpen" title="新增推广" width="520px">
      <ElForm label-width="90px">
        <ElFormItem label="伙伴主体 id">
          <ElInputNumber v-model="promo.subject_id" :min="1" />
        </ElFormItem>
        <ElFormItem label="起止时间">
          <ElDatePicker v-model="promo.range" type="datetimerange" value-format="YYYY-MM-DD HH:mm:ss" />
        </ElFormItem>
        <ElFormItem label="备注">
          <ElInput v-model="promo.note" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="promoOpen = false">取消</ElButton>
        <ElButton type="primary" @click="addPromotion">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.pd-mb {
  margin-bottom: 10px;
}

.pd-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.pd-danger {
  color: var(--el-color-danger);
}

.pd-cfg {
  max-width: 720px;
}

.pd-split {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 20px;
}

.pd-w100 {
  width: 100px;
}

.pd-w200 {
  width: 200px;
}

.pd-compare {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 16px;
}

.pd-col {
  padding: 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  font-size: 13px;
}

.pd-logo {
  width: 60px;
  height: 60px;
  border-radius: 8px;
  object-fit: cover;
}

.pd-intro {
  max-height: 240px;
  overflow: auto;
}
</style>
