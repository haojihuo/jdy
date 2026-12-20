<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElButton,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElOption,
  ElPagination,
  ElRate,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  vLoading,
} from 'element-plus';
import { formatDateTime } from '@/components/billing/billing-format';
import { SellerFeatureOff, featureName, handleSellerError, isFeatureOff } from '@/components/market-seller';
import {
  answerPartnerQuestion,
  appealPartnerReview,
  fetchPartnerQuestions,
  fetchPartnerReviews,
  replyPartnerReview,
} from '@/service/api/market-partner';
import { leftText } from './seller-roles';

/**
 * 商品管理 ·「评价与问答」（M2 §6.4）：
 *   - 每条评价公开回复一次；买家追评后可以再回复一次（机审敏感词，不能出现买家企业名、联系方式、诱导线下交易）；
 *   - 恶意评价可申诉（举证，平台 3 个工作日裁定；同一商品 30 天最多 5 次，滥用申诉会扣分）——申诉须伙伴管理员；
 *   - 问答 48 小时内回答，超时计入响应维度扣分（market.qa.response_timeout）；问答受开关 qa 控制。
 */
defineOptions({ name: 'MarketFeedbackPanel' });

const props = defineProps<{ canReply: boolean; isAdmin: boolean; products: { id: number; title: string }[] }>();

const tab = ref<'reviews' | 'questions'>('reviews');

// ---------------- 评价 ----------------

const rv = reactive({ product_id: null as number | null, status: '', page: 1, per_page: 20 });
const rvLoading = ref(false);
const rvRows = ref<Api.MarketPartner.Review[]>([]);
const rvTotal = ref(0);
const rvOff = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function loadReviews() {
  rvLoading.value = true;
  try {
    const params: Record<string, any> = { page: rv.page, per_page: rv.per_page };
    if (rv.product_id) params.product_id = rv.product_id;
    if (rv.status) params.status = rv.status;
    const r = await fetchPartnerReviews(params);
    rvRows.value = r.items;
    rvTotal.value = r.total;
    rvOff.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) rvOff.value = f;
    else handleSellerError(e, '评价加载失败');
  } finally {
    rvLoading.value = false;
  }
}

/** 首次回复 or 追评后的再次回复 */
function replyMode(r: Api.MarketPartner.Review): 'first' | 'append' | null {
  if (!r.reply) return 'first';
  if (r.append && !r.append_reply) return 'append';
  return null;
}

const replyVisible = ref(false);
const replyTarget = ref<Api.MarketPartner.Review | null>(null);
const replyText = ref('');
const replying = ref(false);
const FORBIDDEN = /(1[3-9]\d{9})|(微信|vx|VX|QQ|qq|加我|私聊|线下)/;

function openReply(r: Api.MarketPartner.Review) {
  replyTarget.value = r;
  replyText.value = '';
  replyVisible.value = true;
}

async function submitReply() {
  const r = replyTarget.value;
  if (!r || !replyText.value.trim()) return;
  if (FORBIDDEN.test(replyText.value)) {
    ElMessage.warning('回复里不能出现联系方式或引导线下交易');
    return;
  }
  replying.value = true;
  try {
    await replyPartnerReview(r.id, { content: replyText.value.trim() });
    ElMessage.success('已回复');
    replyVisible.value = false;
    loadReviews();
  } catch (e) {
    handleSellerError(e, '回复失败');
  } finally {
    replying.value = false;
  }
}

const appealVisible = ref(false);
const appealTarget = ref<Api.MarketPartner.Review | null>(null);
const appealForm = reactive({ reason: '', evidence: '' });
const appealing = ref(false);

function openAppeal(r: Api.MarketPartner.Review) {
  appealTarget.value = r;
  appealForm.reason = '';
  appealForm.evidence = '';
  appealVisible.value = true;
}

async function submitAppeal() {
  const r = appealTarget.value;
  if (!r || !appealForm.reason.trim()) return;
  appealing.value = true;
  try {
    const evidence = appealForm.evidence
      .split(/\n+/)
      .map((s) => s.trim())
      .filter(Boolean);
    await appealPartnerReview(r.id, { reason: appealForm.reason.trim(), evidence });
    ElMessage.success('申诉已提交，平台会在 3 个工作日内裁定');
    appealVisible.value = false;
    loadReviews();
  } catch (e) {
    handleSellerError(e, '申诉失败');
  } finally {
    appealing.value = false;
  }
}

// ---------------- 问答 ----------------

const qa = reactive({ product_id: null as number | null, status: 'unanswered', page: 1, per_page: 20 });
const qaLoading = ref(false);
const qaRows = ref<Api.MarketPartner.Question[]>([]);
const qaTotal = ref(0);
const qaOff = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const qaLoaded = ref(false);

async function loadQuestions() {
  qaLoading.value = true;
  try {
    const params: Record<string, any> = { page: qa.page, per_page: qa.per_page };
    if (qa.product_id) params.product_id = qa.product_id;
    if (qa.status) params.status = qa.status;
    const r = await fetchPartnerQuestions(params);
    qaRows.value = r.items;
    qaTotal.value = r.total;
    qaOff.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) qaOff.value = { ...f, feature: f.feature || 'qa' };
    else handleSellerError(e, '问答加载失败');
  } finally {
    qaLoading.value = false;
    qaLoaded.value = true;
  }
}

const answerVisible = ref(false);
const answerTarget = ref<Api.MarketPartner.Question | null>(null);
const answerText = ref('');
const answering = ref(false);

function openAnswer(q: Api.MarketPartner.Question) {
  answerTarget.value = q;
  answerText.value = q.answer ?? '';
  answerVisible.value = true;
}

async function submitAnswer() {
  const q = answerTarget.value;
  if (!q || !answerText.value.trim()) return;
  if (FORBIDDEN.test(answerText.value)) {
    ElMessage.warning('回答里不能出现联系方式或引导线下交易');
    return;
  }
  answering.value = true;
  try {
    await answerPartnerQuestion(q.id, { content: answerText.value.trim() });
    ElMessage.success('已回答');
    answerVisible.value = false;
    loadQuestions();
  } catch (e) {
    handleSellerError(e, '回答失败');
  } finally {
    answering.value = false;
  }
}

function dueLeft(q: Api.MarketPartner.Question): string {
  if (q.answer) return '';
  if (q.due_at) return leftText(q.due_at);
  if (q.created_at) {
    const ts = Date.parse(String(q.created_at).replace(' ', 'T')) + 48 * 3_600_000;
    return Number.isFinite(ts) ? leftText(new Date(ts).toISOString()) : '';
  }
  return '';
}

const productOptions = computed(() => props.products);

function onTab(name: string | number) {
  if (name === 'questions' && !qaLoaded.value) loadQuestions();
}

onMounted(loadReviews);
</script>

<template>
  <ElTabs v-model="tab" @tab-change="onTab">
    <ElTabPane label="评价" name="reviews">
      <SellerFeatureOff v-if="rvOff.off" :feature="featureName(rvOff.feature) || '评价'" :not-ready="rvOff.notReady" @retry="loadReviews" />
      <template v-else>
        <div class="ms-toolbar">
          <ElSelect v-model="rv.product_id" placeholder="全部商品" clearable filterable @change="(rv.page = 1), loadReviews()">
            <ElOption v-for="p in productOptions" :key="p.id" :label="p.title" :value="p.id" />
          </ElSelect>
          <ElSelect v-model="rv.status" placeholder="全部评价" clearable @change="(rv.page = 1), loadReviews()">
            <ElOption label="待回复" value="unreplied" />
            <ElOption label="有追评待回复" value="append_unreplied" />
            <ElOption label="差评（≤ 2 星）" value="low" />
            <ElOption label="申诉中" value="appealing" />
          </ElSelect>
        </div>
        <ElTable v-loading="rvLoading" :data="rvRows" empty-text="暂无评价">
          <ElTableColumn label="评价" min-width="320">
            <template #default="{ row }">
              <div class="fb-head">
                <ElRate :model-value="row.rating" disabled size="small" />
                <span class="ms-sub">{{ row.product_title }} · {{ row.buyer_label ?? '买家' }} · {{ formatDateTime(row.created_at) }}</span>
                <ElTag v-if="row.hidden" size="small" type="info">已隐藏（不计分）</ElTag>
                <ElTag v-if="row.appeal_status" size="small" type="warning">申诉：{{ row.appeal_status }}</ElTag>
              </div>
              <p class="fb-text">{{ row.content || '（无文字）' }}</p>
              <p v-if="row.reply" class="fb-reply">我的回复：{{ row.reply }}</p>
              <p v-if="row.append" class="fb-text">追评：{{ row.append }}</p>
              <p v-if="row.append_reply" class="fb-reply">再次回复：{{ row.append_reply }}</p>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="160">
            <template #default="{ row }">
              <ElButton v-if="canReply && replyMode(row)" link type="primary" @click="openReply(row)">
                {{ replyMode(row) === 'append' ? '回复追评' : '回复' }}
              </ElButton>
              <ElButton v-if="isAdmin && !row.appeal_status && !row.hidden" link type="warning" @click="openAppeal(row)">申诉</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <div class="ms-pager">
          <ElPagination v-model:current-page="rv.page" :page-size="rv.per_page" :total="rvTotal" layout="total, prev, pager, next" @current-change="loadReviews" />
        </div>
      </template>
    </ElTabPane>

    <ElTabPane label="问答" name="questions">
      <SellerFeatureOff v-if="qaOff.off" :feature="featureName(qaOff.feature)" :not-ready="qaOff.notReady" @retry="loadQuestions" />
      <template v-else>
        <div class="ms-toolbar">
          <ElSelect v-model="qa.product_id" placeholder="全部商品" clearable filterable @change="(qa.page = 1), loadQuestions()">
            <ElOption v-for="p in productOptions" :key="p.id" :label="p.title" :value="p.id" />
          </ElSelect>
          <ElSelect v-model="qa.status" placeholder="全部问题" clearable @change="(qa.page = 1), loadQuestions()">
            <ElOption label="待回答" value="unanswered" />
            <ElOption label="已回答" value="answered" />
          </ElSelect>
          <span class="ms-sub">请在 48 小时内回答，超时会影响响应分。</span>
        </div>
        <ElTable v-loading="qaLoading" :data="qaRows" empty-text="暂无问题">
          <ElTableColumn label="问题" min-width="320">
            <template #default="{ row }">
              <div class="ms-sub">{{ row.product_title }} · {{ formatDateTime(row.created_at) }}</div>
              <p class="fb-text">问：{{ row.question }}</p>
              <p v-if="row.answer" class="fb-reply">答：{{ row.answer }}</p>
            </template>
          </ElTableColumn>
          <ElTableColumn label="时限" width="120">
            <template #default="{ row }">
              <ElTag v-if="!row.answer" :type="dueLeft(row) === '已超时' ? 'danger' : 'warning'" size="small">{{ dueLeft(row) || '待回答' }}</ElTag>
              <span v-else class="ms-sub">已回答</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="110">
            <template #default="{ row }">
              <ElButton v-if="canReply" link type="primary" @click="openAnswer(row)">{{ row.answer ? '修改' : '回答' }}</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <div class="ms-pager">
          <ElPagination v-model:current-page="qa.page" :page-size="qa.per_page" :total="qaTotal" layout="total, prev, pager, next" @current-change="loadQuestions" />
        </div>
      </template>
    </ElTabPane>
  </ElTabs>

  <ElDialog v-model="replyVisible" title="回复评价" width="520px">
    <p class="ms-sub">回复公开展示，每条评价只能回复一次（买家追评后可再回复一次）；不能出现买家企业名、联系方式或引导线下交易。</p>
    <ElInput v-model="replyText" type="textarea" :rows="4" maxlength="500" show-word-limit />
    <template #footer>
      <ElButton @click="replyVisible = false">取消</ElButton>
      <ElButton type="primary" :loading="replying" :disabled="!replyText.trim()" @click="submitReply">发布回复</ElButton>
    </template>
  </ElDialog>

  <ElDialog v-model="appealVisible" title="评价申诉" width="560px">
    <p class="ms-sub">
      适用于竞争对手恶评、未真实使用、与商品无关、含辱骂。成立后该评价不计分并隐藏内容（保留留痕）。同一商品 30 天最多申诉 5 次，滥用申诉会扣分。
    </p>
    <ElForm label-width="80px">
      <ElFormItem label="理由" required>
        <ElInput v-model="appealForm.reason" type="textarea" :rows="3" maxlength="500" show-word-limit />
      </ElFormItem>
      <ElFormItem label="证据">
        <ElInput v-model="appealForm.evidence" type="textarea" :rows="3" placeholder="每行一个附件地址或说明（选填）" />
      </ElFormItem>
    </ElForm>
    <template #footer>
      <ElButton @click="appealVisible = false">取消</ElButton>
      <ElButton type="primary" :loading="appealing" :disabled="!appealForm.reason.trim()" @click="submitAppeal">提交申诉</ElButton>
    </template>
  </ElDialog>

  <ElDialog v-model="answerVisible" title="回答问题" width="520px">
    <p class="fb-text">问：{{ answerTarget?.question }}</p>
    <ElInput v-model="answerText" type="textarea" :rows="4" maxlength="500" show-word-limit />
    <template #footer>
      <ElButton @click="answerVisible = false">取消</ElButton>
      <ElButton type="primary" :loading="answering" :disabled="!answerText.trim()" @click="submitAnswer">发布</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.fb-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.fb-text {
  margin: 6px 0 0;
  line-height: 1.6;
  color: var(--el-text-color-primary);
}

.fb-reply {
  margin: 6px 0 0;
  padding: 6px 10px;
  border-radius: 6px;
  background: var(--el-fill-color-light);
  color: var(--el-text-color-regular);
  font-size: 13px;
}
</style>
