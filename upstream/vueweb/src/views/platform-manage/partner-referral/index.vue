<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDescriptions,
  ElDescriptionsItem,
  ElDialog,
  ElDrawer,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElOption,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import type { Anomaly, BindingChange, BindingDetail, BindingRow, ReferralFunnel } from '@/service/api/partner-referral';
import {
  BINDING_SOURCE,
  BINDING_STATUS,
  CHANGE_ACTION,
  CHANGE_STATUS,
  approveAdminChange,
  createAdminChange,
  fetchAdminAnomalies,
  fetchAdminBinding,
  fetchAdminBindings,
  fetchAdminChanges,
  fetchAdminFunnel,
  fmtTime,
  rejectAdminChange,
  searchReferralSubjects,
} from '@/service/api/partner-referral';

/**
 * 平台：推荐归属（PR 包；方案 18 §3.4、契约 19 D4）。
 *   归属查询：按企业 / 服务商查推荐归属，看注册票据与拒绝记录
 *   改绑解绑审核：发起人 = 初审，另一位平台管理员复核才执行（双人审核 + 理由 + 审计）；企业「申请更换」也在这里，初审时定为改绑或解绑
 *   异常看板：同 IP / 同设备 / 手机号段集中 / 注册后不活跃比例高——只标记，不自动处理
 *   推广漏斗：按服务商看 点击 → 票据 → 注册 → 建企业 → 绑定 → 有效
 */
defineOptions({ name: 'PlatformManagePartnerReferral' });

const tab = ref('bindings');

// ------------------------------------------------------------------ 归属查询
const bq = reactive({ company_id: '', partner_keyword: '', status: '', page: 1, page_size: 20 });
const bindings = ref<BindingRow[]>([]);
const btotal = ref(0);
const bloading = ref(false);

async function loadBindings() {
  bloading.value = true;
  try {
    const d = await fetchAdminBindings({ ...bq, company_id: bq.company_id || undefined, status: bq.status || undefined, partner_keyword: bq.partner_keyword || undefined });
    bindings.value = d.items;
    btotal.value = d.total;
  } catch (e) {
    handlePartnerError(e, '加载失败');
  } finally {
    bloading.value = false;
  }
}

const detailOpen = ref(false);
const detail = ref<BindingDetail | null>(null);
async function openDetail(companyId: number) {
  detailOpen.value = true;
  detail.value = null;
  try {
    detail.value = await fetchAdminBinding(companyId);
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

// 发起改绑 / 解绑（发起人即初审）
const reqOpen = ref(false);
const reqForm = reactive<{ company_id: number; action: 'REBIND' | 'UNBIND'; to_subject_id: number | null; reason: string }>({
  company_id: 0,
  action: 'REBIND',
  to_subject_id: null,
  reason: '',
});
const subjects = ref<{ subject_id: number; name: string }[]>([]);
const subjectsLoading = ref(false);
async function searchSubjects(kw: string) {
  subjectsLoading.value = true;
  try {
    subjects.value = await searchReferralSubjects(kw);
  } catch {
    subjects.value = [];
  } finally {
    subjectsLoading.value = false;
  }
}
function openRequest(companyId: number, action: 'REBIND' | 'UNBIND' = 'REBIND') {
  Object.assign(reqForm, { company_id: companyId, action, to_subject_id: null, reason: '' });
  reqOpen.value = true;
  searchSubjects('');
}
async function submitRequest() {
  if (reqForm.reason.trim().length < 4) {
    ElMessage.warning('请填写理由（至少 4 个字）');
    return;
  }
  if (reqForm.action === 'REBIND' && !reqForm.to_subject_id) {
    ElMessage.warning('请选择改绑到的服务商');
    return;
  }
  try {
    await createAdminChange({ ...reqForm, to_subject_id: reqForm.action === 'REBIND' ? reqForm.to_subject_id : null });
    ElMessage.success('已提交，需另一位平台管理员复核后生效');
    reqOpen.value = false;
    loadChanges();
    if (detailOpen.value && detail.value) openDetail(detail.value.company_id);
  } catch (e) {
    handlePartnerError(e, '提交失败');
  }
}

// ------------------------------------------------------------------ 审核
const cq = reactive({ status: 'PENDING', company_id: '', page: 1, page_size: 20 });
const changes = ref<BindingChange[]>([]);
const ctotal = ref(0);
const me = ref(0);
const cloading = ref(false);
async function loadChanges() {
  cloading.value = true;
  try {
    const d = await fetchAdminChanges({ ...cq, status: cq.status || undefined, company_id: cq.company_id || undefined });
    changes.value = d.items;
    ctotal.value = d.total;
    me.value = d.me;
  } catch (e) {
    handlePartnerError(e, '加载失败');
  } finally {
    cloading.value = false;
  }
}

const reviewOpen = ref(false);
const reviewing = ref<BindingChange | null>(null);
const reviewForm = reactive<{ note: string; action: 'REBIND' | 'UNBIND'; to_subject_id: number | null }>({ note: '', action: 'UNBIND', to_subject_id: null });
const needDecide = ref(false);
function openReview(c: BindingChange) {
  reviewing.value = c;
  needDecide.value = c.action === 'COMPANY_REQUEST' && c.next_step === 'first_review';
  Object.assign(reviewForm, { note: '', action: c.to_subject_id ? 'REBIND' : 'UNBIND', to_subject_id: c.to_subject_id });
  if (needDecide.value) searchSubjects('');
  reviewOpen.value = true;
}
function selfReviewBlocked(c: BindingChange): boolean {
  return c.next_step === 'second_review' && (c.first_reviewer_id === me.value || c.requested_by === me.value);
}
async function approve() {
  const c = reviewing.value;
  if (!c) return;
  if (needDecide.value && reviewForm.action === 'REBIND' && !reviewForm.to_subject_id) {
    ElMessage.warning('请选择改绑到的服务商');
    return;
  }
  try {
    const r = await approveAdminChange(c.id, needDecide.value ? { ...reviewForm } : { note: reviewForm.note || undefined });
    ElMessage.success(r.stage === 'executed' ? '已复核并执行' : '初审通过，等待另一位管理员复核');
    reviewOpen.value = false;
    loadChanges();
    loadBindings();
  } catch (e) {
    handlePartnerError(e, '审核失败');
  }
}
async function reject() {
  const c = reviewing.value;
  if (!c) return;
  if (!reviewForm.note.trim()) {
    ElMessage.warning('驳回请写明原因');
    return;
  }
  try {
    await rejectAdminChange(c.id, reviewForm.note);
    ElMessage.success('已驳回');
    reviewOpen.value = false;
    loadChanges();
  } catch (e) {
    handlePartnerError(e, '驳回失败');
  }
}

// ------------------------------------------------------------------ 异常
const adays = ref(7);
const anomalies = ref<Anomaly[]>([]);
const aloading = ref(false);
async function loadAnomalies() {
  aloading.value = true;
  try {
    anomalies.value = (await fetchAdminAnomalies(adays.value)).items;
  } catch (e) {
    handlePartnerError(e, '加载失败');
  } finally {
    aloading.value = false;
  }
}

// ------------------------------------------------------------------ 漏斗
const fq = reactive<{ subject_id: number | null; range: [string, string] | null; s: string }>({ subject_id: null, range: null, s: '' });
const funnel = ref<ReferralFunnel | null>(null);
async function loadFunnel() {
  if (!fq.subject_id) {
    ElMessage.warning('请选择服务商');
    return;
  }
  try {
    funnel.value = await fetchAdminFunnel({
      subject_id: fq.subject_id,
      from: fq.range?.[0],
      to: fq.range?.[1],
      s: fq.s || undefined,
    });
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}
const FUNNEL_STEPS: { key: keyof ReferralFunnel; label: string }[] = [
  { key: 'clicks', label: '扫码 / 点击' },
  { key: 'tickets', label: '发出票据' },
  { key: 'registered', label: '完成注册' },
  { key: 'companies', label: '创建企业' },
  { key: 'bound', label: '绑定成功' },
  { key: 'effective', label: '有效客户' },
];

function onTab(name: string | number) {
  if (name === 'changes') loadChanges();
  if (name === 'anomalies') loadAnomalies();
}

onMounted(() => {
  loadBindings();
  loadChanges();
});
</script>

<template>
  <div class="pr-page">
    <header class="pr-head">
      <h2>推荐归属</h2>
      <p>服务商通过邀请码带来的新企业归属。改绑、解绑必须两位平台管理员（发起 / 初审 + 复核）并写明理由，全程审计；异常只标记，不自动处理。</p>
    </header>

    <ElTabs v-model="tab" @tab-change="onTab">
      <ElTabPane label="归属查询" name="bindings">
        <div class="pr-filter">
          <ElInput v-model="bq.company_id" placeholder="企业 ID" clearable class="w-160px" @keyup.enter="loadBindings" />
          <ElInput v-model="bq.partner_keyword" placeholder="服务商名称 / 主体 ID" clearable class="w-220px" @keyup.enter="loadBindings" />
          <ElSelect v-model="bq.status" placeholder="状态" clearable class="w-160px" @change="loadBindings">
            <ElOption v-for="(v, k) in BINDING_STATUS" :key="k" :label="v.label" :value="k" />
          </ElSelect>
          <ElButton type="primary" @click="(bq.page = 1), loadBindings()">查询</ElButton>
        </div>
        <ElTable v-loading="bloading" :data="bindings" border>
          <ElTableColumn label="企业" min-width="200">
            <template #default="{ row }">{{ row.company_name }}（#{{ row.company_id }}）</template>
          </ElTableColumn>
          <ElTableColumn label="推荐服务商" min-width="180">
            <template #default="{ row }">{{ row.partner_name }}（#{{ row.subject_id }}）</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="120">
            <template #default="{ row }">
              <ElTag :type="BINDING_STATUS[row.status]?.type" size="small">{{ BINDING_STATUS[row.status]?.label || row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="来源" width="110">
            <template #default="{ row }">{{ BINDING_SOURCE[row.source] || row.source }}</template>
          </ElTableColumn>
          <ElTableColumn label="渠道" width="90" prop="s" />
          <ElTableColumn label="有效客户" width="90">
            <template #default="{ row }">{{ row.effective ? '是' : '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="绑定时间" width="150">
            <template #default="{ row }">{{ fmtTime(row.bound_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="200" fixed="right">
            <template #default="{ row }">
              <ElButton link type="primary" @click="openDetail(row.company_id)">详情</ElButton>
              <ElButton link type="warning" @click="openRequest(row.company_id, 'REBIND')">改绑</ElButton>
              <ElButton v-if="row.status === 'ACTIVE'" link type="danger" @click="openRequest(row.company_id, 'UNBIND')">解绑</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-model:current-page="bq.page"
          class="pr-pager"
          layout="total, prev, pager, next"
          :page-size="bq.page_size"
          :total="btotal"
          @current-change="loadBindings"
        />
      </ElTabPane>

      <ElTabPane label="改绑解绑审核" name="changes">
        <div class="pr-filter">
          <ElRadioGroup v-model="cq.status" @change="loadChanges">
            <ElRadioButton value="PENDING">待审核</ElRadioButton>
            <ElRadioButton value="EXECUTED">已执行</ElRadioButton>
            <ElRadioButton value="REJECTED">已驳回</ElRadioButton>
            <ElRadioButton value="">全部</ElRadioButton>
          </ElRadioGroup>
          <ElInput v-model="cq.company_id" placeholder="企业 ID" clearable class="w-160px" @keyup.enter="loadChanges" />
        </div>
        <ElTable v-loading="cloading" :data="changes" border>
          <ElTableColumn label="企业" min-width="180">
            <template #default="{ row }">{{ row.company_name }}（#{{ row.company_id }}）</template>
          </ElTableColumn>
          <ElTableColumn label="类型" width="120">
            <template #default="{ row }">{{ CHANGE_ACTION[row.action] || row.action }}</template>
          </ElTableColumn>
          <ElTableColumn label="原服务商 → 新服务商" min-width="220">
            <template #default="{ row }">{{ row.from_subject_name || '—' }} → {{ row.to_subject_name || (row.action === 'UNBIND' ? '（解除）' : '待定') }}</template>
          </ElTableColumn>
          <ElTableColumn label="理由" min-width="200" prop="reason" show-overflow-tooltip />
          <ElTableColumn label="状态" width="150">
            <template #default="{ row }">
              <ElTag :type="CHANGE_STATUS[row.status]?.type" size="small">{{ CHANGE_STATUS[row.status]?.label || row.status }}</ElTag>
              <span v-if="row.next_step" class="pr-sub">{{ row.next_step === 'first_review' ? '待初审' : '待复核' }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="提交时间" width="150">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="110" fixed="right">
            <template #default="{ row }">
              <ElButton v-if="row.status === 'PENDING'" link type="primary" @click="openReview(row)">审核</ElButton>
              <ElButton link @click="openDetail(row.company_id)">归属</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-model:current-page="cq.page"
          class="pr-pager"
          layout="total, prev, pager, next"
          :page-size="cq.page_size"
          :total="ctotal"
          @current-change="loadChanges"
        />
      </ElTabPane>

      <ElTabPane label="异常看板" name="anomalies">
        <div class="pr-filter">
          <ElRadioGroup v-model="adays" @change="loadAnomalies">
            <ElRadioButton :value="7">近 7 天</ElRadioButton>
            <ElRadioButton :value="30">近 30 天</ElRadioButton>
          </ElRadioGroup>
          <span class="pr-sub">只做标记供人工判断，不会自动解绑或处罚。</span>
        </div>
        <ElTable v-loading="aloading" :data="anomalies" border>
          <ElTableColumn label="类型" width="170" prop="label" />
          <ElTableColumn label="服务商" min-width="180">
            <template #default="{ row }">{{ row.subject_name }}（#{{ row.subject_id }}）</template>
          </ElTableColumn>
          <ElTableColumn label="日期" width="110">
            <template #default="{ row }">{{ row.day || '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="数量" width="140">
            <template #default="{ row }">
              {{ row.count }}
              <span v-if="row.kind === 'inactive_ratio'" class="pr-sub">不活跃 {{ row.idle }}（{{ Math.round((row.ratio || 0) * 100) }}%）</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="特征" width="120">
            <template #default="{ row }">{{ row.key || '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="涉及企业" min-width="200">
            <template #default="{ row }">
              <ElButton v-for="cid in row.company_ids" :key="cid" link type="primary" @click="openDetail(cid)">#{{ cid }}</ElButton>
              <span v-if="!row.company_ids.length">—</span>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="推广漏斗" name="funnel">
        <div class="pr-filter">
          <ElSelect
            v-model="fq.subject_id"
            filterable
            remote
            :remote-method="searchSubjects"
            :loading="subjectsLoading"
            placeholder="搜索服务商"
            class="w-260px"
            @focus="!subjects.length && searchSubjects('')"
          >
            <ElOption v-for="s in subjects" :key="s.subject_id" :label="`${s.name}（#${s.subject_id}）`" :value="s.subject_id" />
          </ElSelect>
          <ElDatePicker v-model="fq.range" type="daterange" value-format="YYYY-MM-DD" start-placeholder="开始" end-placeholder="结束" />
          <ElInput v-model="fq.s" placeholder="渠道（选填）" class="w-140px" />
          <ElButton type="primary" @click="loadFunnel">查看</ElButton>
        </div>
        <div v-if="funnel" class="pr-funnel">
          <div v-for="st in FUNNEL_STEPS" :key="st.key" class="pr-funnel__step">
            <div class="pr-funnel__num">{{ funnel[st.key] }}</div>
            <div class="pr-funnel__label">{{ st.label }}</div>
          </div>
        </div>
        <ElAlert v-else title="选择服务商和日期查看（默认近 30 天；90 天前的点击只保留按天汇总）" type="info" :closable="false" />
      </ElTabPane>
    </ElTabs>

    <!-- 归属详情 -->
    <ElDrawer v-model="detailOpen" title="推荐归属详情" size="560px">
      <template v-if="detail">
        <ElDescriptions :column="1" border size="small">
          <ElDescriptionsItem label="企业">{{ detail.company_name }}（#{{ detail.company_id }}）</ElDescriptionsItem>
          <ElDescriptionsItem label="推荐服务商">
            <template v-if="detail.binding">
              {{ detail.binding.partner_name }}（#{{ detail.binding.subject_id }}）
              <ElTag :type="BINDING_STATUS[detail.binding.status]?.type" size="small">{{ BINDING_STATUS[detail.binding.status]?.label }}</ElTag>
            </template>
            <template v-else>无</template>
          </ElDescriptionsItem>
          <ElDescriptionsItem v-if="detail.binding" label="绑定">
            {{ fmtTime(detail.binding.bound_at) }} · {{ BINDING_SOURCE[detail.binding.source] || detail.binding.source }}
            <span v-if="detail.binding.changed_reason" class="pr-sub">（{{ detail.binding.changed_reason }}）</span>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="创建人">
            <template v-if="detail.creator">{{ detail.creator.name || '—' }} {{ detail.creator.mobile || '' }} · 注册 {{ fmtTime(detail.creator.created_at) }}</template>
            <template v-else>—</template>
          </ElDescriptionsItem>
          <ElDescriptionsItem v-if="detail.ticket" label="扫码">
            码 {{ detail.ticket.code || '—' }} · 渠道 {{ detail.ticket.s || '—' }} · 扫码 {{ fmtTime(detail.ticket.issued_at) }} · 注册 {{ fmtTime(detail.ticket.attached_at) }}
          </ElDescriptionsItem>
        </ElDescriptions>
        <div class="pr-drawer-actions">
          <ElButton type="warning" size="small" @click="openRequest(detail.company_id, 'REBIND')">发起改绑</ElButton>
          <ElButton v-if="detail.binding?.status === 'ACTIVE'" type="danger" size="small" @click="openRequest(detail.company_id, 'UNBIND')">发起解绑</ElButton>
        </div>
        <h4>变更记录</h4>
        <ElTable :data="detail.changes" size="small" border>
          <ElTableColumn label="类型" width="110">
            <template #default="{ row }">{{ CHANGE_ACTION[row.action] || row.action }}</template>
          </ElTableColumn>
          <ElTableColumn label="内容" min-width="160">
            <template #default="{ row }">{{ row.from_subject_name || '—' }} → {{ row.to_subject_name || '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="80">
            <template #default="{ row }">{{ CHANGE_STATUS[row.status]?.label || row.status }}</template>
          </ElTableColumn>
          <ElTableColumn label="时间" width="130">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
        </ElTable>
        <h4>未通过的推荐</h4>
        <ElTable :data="detail.rejections" size="small" border>
          <ElTableColumn label="服务商" prop="subject_name" min-width="140" />
          <ElTableColumn label="原因码" prop="reason" width="160" />
          <ElTableColumn label="时间" width="130">
            <template #default="{ row }">{{ fmtTime(row.at) }}</template>
          </ElTableColumn>
        </ElTable>
      </template>
    </ElDrawer>

    <!-- 发起改绑 / 解绑 -->
    <ElDialog v-model="reqOpen" title="发起改绑 / 解绑" width="520px">
      <ElAlert title="你是发起人，同时算初审；需要另一位平台管理员复核后才会执行。" type="info" :closable="false" class="mb-12px" />
      <ElForm label-width="90px">
        <ElFormItem label="企业">#{{ reqForm.company_id }}</ElFormItem>
        <ElFormItem label="操作">
          <ElRadioGroup v-model="reqForm.action">
            <ElRadioButton value="REBIND">改绑</ElRadioButton>
            <ElRadioButton value="UNBIND">解绑</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="reqForm.action === 'REBIND'" label="新服务商">
          <ElSelect v-model="reqForm.to_subject_id" filterable remote :remote-method="searchSubjects" :loading="subjectsLoading" placeholder="搜索服务商" class="w-full">
            <ElOption v-for="s in subjects" :key="s.subject_id" :label="`${s.name}（#${s.subject_id}）`" :value="s.subject_id" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="理由">
          <ElInput v-model="reqForm.reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="必填，至少 4 个字，会进审计" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="reqOpen = false">取消</ElButton>
        <ElButton type="primary" @click="submitRequest">提交</ElButton>
      </template>
    </ElDialog>

    <!-- 审核 -->
    <ElDialog v-model="reviewOpen" title="审核归属变更" width="540px">
      <template v-if="reviewing">
        <ElDescriptions :column="1" border size="small">
          <ElDescriptionsItem label="企业">{{ reviewing.company_name }}（#{{ reviewing.company_id }}）</ElDescriptionsItem>
          <ElDescriptionsItem label="类型">{{ CHANGE_ACTION[reviewing.action] }}{{ reviewing.source === 'company' ? '（企业申请）' : '' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="当前服务商">{{ reviewing.from_subject_name || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="!needDecide" label="变更为">{{ reviewing.to_subject_name || (reviewing.action === 'UNBIND' ? '解除归属' : '—') }}</ElDescriptionsItem>
          <ElDescriptionsItem label="理由">{{ reviewing.reason }}</ElDescriptionsItem>
          <ElDescriptionsItem label="进度">{{ reviewing.next_step === 'first_review' ? '待初审' : '待复核（初审已通过）' }}</ElDescriptionsItem>
        </ElDescriptions>
        <ElAlert
          v-if="selfReviewBlocked(reviewing)"
          title="你是这条申请的发起人或初审人，不能自己复核，请让另一位平台管理员处理。"
          type="warning"
          :closable="false"
          class="mt-12px"
        />
        <ElForm label-width="90px" class="mt-12px">
          <template v-if="needDecide">
            <ElFormItem label="初审决定">
              <ElRadioGroup v-model="reviewForm.action">
                <ElRadioButton value="REBIND">改绑</ElRadioButton>
                <ElRadioButton value="UNBIND">解绑</ElRadioButton>
              </ElRadioGroup>
            </ElFormItem>
            <ElFormItem v-if="reviewForm.action === 'REBIND'" label="新服务商">
              <ElSelect v-model="reviewForm.to_subject_id" filterable remote :remote-method="searchSubjects" :loading="subjectsLoading" class="w-full">
                <ElOption v-for="s in subjects" :key="s.subject_id" :label="`${s.name}（#${s.subject_id}）`" :value="s.subject_id" />
              </ElSelect>
            </ElFormItem>
          </template>
          <ElFormItem label="审核意见">
            <ElInput v-model="reviewForm.note" type="textarea" :rows="2" maxlength="500" placeholder="驳回时必填" />
          </ElFormItem>
        </ElForm>
      </template>
      <template #footer>
        <ElButton @click="reviewOpen = false">取消</ElButton>
        <ElButton type="danger" plain @click="reject">驳回</ElButton>
        <ElButton type="primary" :disabled="!!reviewing && selfReviewBlocked(reviewing)" @click="approve">
          {{ reviewing?.next_step === 'first_review' ? '初审通过' : '复核通过并执行' }}
        </ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.pr-page {
  padding: 16px;
}
.pr-head h2 {
  margin: 0 0 4px;
  font-size: 18px;
}
.pr-head p {
  margin: 0 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.pr-filter {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-bottom: 12px;
}
.pr-pager {
  margin-top: 12px;
  justify-content: flex-end;
}
.pr-sub {
  margin-left: 6px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.pr-drawer-actions {
  margin: 12px 0;
  display: flex;
  gap: 8px;
}
.pr-funnel {
  display: flex;
  gap: 12px;
  flex-wrap: wrap;
}
.pr-funnel__step {
  min-width: 120px;
  padding: 14px 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  text-align: center;
}
.pr-funnel__num {
  font-size: 24px;
  font-weight: 600;
}
.pr-funnel__label {
  margin-top: 4px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
</style>
