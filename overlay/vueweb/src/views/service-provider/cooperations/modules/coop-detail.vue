<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDescriptions,
  ElDescriptionsItem,
  ElDrawer,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElTag,
  ElTimeline,
  ElTimelineItem,
  ElUpload,
} from 'element-plus';
import type { UploadRequestOptions } from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import { uploadOssFile } from '@/service/api/oss';
import type { CoopDetail, Dicts } from '@/service/api/partner-coop';
import {
  COOP_STATUS,
  ORIGIN_NAMES,
  companyConfirmContract,
  companyCoopAct,
  dictName,
  fetchCompanyCooperation,
  fetchPartnerCooperation,
  fmtTime,
  leftText,
  partnerConfirmContract,
  partnerCoopAct,
} from '@/service/api/partner-coop';
import { openAuthFile } from '@/components/partner/auth-file';

/**
 * 合作详情抽屉（企业端 / 伙伴端共用，side 决定调哪组接口）。
 * 按钮只显示后端 actions 给的（状态机在后端）；每个操作后端都会再校验一次，冲突时显示后端原因。
 * 伙伴看企业联系方式：合作成立且企业同意公开才显示原文，否则打码（后端已处理）。
 */
defineOptions({ name: 'CoopDetailDrawer' });

const props = defineProps<{ id: number | null; side: 'company' | 'partner'; dicts: Dicts | null }>();
const emit = defineEmits<{ (e: 'closed'): void; (e: 'changed'): void; (e: 'chat', conversationId: number, title: string): void }>();

const d = ref<CoopDetail | null>(null);
const loading = ref(false);
const busy = ref(false);

const left = computed(() => leftText(d.value?.status === 'pending' ? d.value.sla_due_at : null));
const counterpart = computed(() => (props.side === 'company' ? d.value?.partner_name : d.value?.customer?.name) || '');
const proposal = computed(() => {
  const p = d.value?.proposal;
  return p && !Array.isArray(p) ? p : null;
});

async function load() {
  if (!props.id) return;
  loading.value = true;
  try {
    d.value = props.side === 'company' ? await fetchCompanyCooperation(props.id) : await fetchPartnerCooperation(props.id);
  } catch (e) {
    handlePartnerError(e, '加载合作失败');
  } finally {
    loading.value = false;
  }
}

watch(
  () => props.id,
  id => {
    d.value = null;
    if (id) load();
  },
  { immediate: true },
);

function has(a: string) {
  return d.value?.actions.includes(a as never) ?? false;
}

async function run(fn: () => Promise<unknown>, ok: string) {
  busy.value = true;
  try {
    await fn();
    ElMessage.success(ok);
    emit('changed');
    await load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '操作失败');
  } finally {
    busy.value = false;
  }
}

function act(action: string, body: Record<string, unknown> = {}) {
  const id = props.id as number;
  return props.side === 'company' ? companyCoopAct(id, action as never, body) : partnerCoopAct(id, action as never, body);
}

// —— 伙伴：接受 / 拒绝 / 需补充 ——
const rejectReason = ref('');
const rejectText = ref('');
const question = ref('');
const mode = ref<'' | 'reject' | 'need_info' | 'supply' | 'end' | 'dispute' | 'decline'>('');
const endReason = ref('');
const formText = ref('');
const disputeType = ref('quality');

function accept() {
  run(() => act('accept'), '已接受，合作成立');
}

function submitMode() {
  const m = mode.value;
  if (m === 'reject') {
    if (!rejectReason.value) return ElMessage.warning('请选择拒绝原因');
    run(() => act('reject', { reason_code: rejectReason.value, reason_text: rejectText.value }), '已拒绝');
  } else if (m === 'need_info') {
    if (!question.value.trim()) return ElMessage.warning('请写明需要企业补充的问题');
    run(() => act('need-info', { question: question.value.trim() }), '已请企业补充信息，答复计时暂停');
  } else if (m === 'supply') {
    if (!formText.value.trim()) return ElMessage.warning('请填写补充内容');
    run(() => act('supply-info', { content: formText.value.trim() }), '已补充，服务商重新获得完整答复时限');
  } else if (m === 'end') {
    if (!endReason.value) return ElMessage.warning('请选择结束原因');
    run(() => act('end', { reason_code: endReason.value, reason_text: formText.value }), '合作已结束');
  } else if (m === 'dispute') {
    if (!formText.value.trim()) return ElMessage.warning('请描述争议');
    run(() => act('dispute', { type: disputeType.value, description: formText.value.trim() }), '已提交争议，平台会介入处理');
  } else if (m === 'decline') {
    run(() => act('decline', { reason_text: formText.value }), '已拒绝该申请');
  }
  mode.value = '';
  formText.value = '';
  return undefined;
}

async function withdraw() {
  await ElMessageBox.confirm('撤回后对方不再看到这条申请。确定撤回？', '撤回申请', { type: 'warning' })
    .then(() => run(() => act('withdraw'), '已撤回'))
    .catch(() => undefined);
}

function confirmApply() {
  run(() => act('confirm'), '已确认，合作成立');
}

async function uploadContract(opts: UploadRequestOptions) {
  try {
    const rec = await uploadOssFile(opts.file, 'partner-contract', { visibility: 'private' });
    await run(() => act('contracts', { file_ids: [String(rec.id)] }), '合同附件已上传，等待对方确认');
  } catch (e) {
    handlePartnerError(e, '上传失败');
  }
}

function confirmContract(cid: number) {
  run(() => (props.side === 'company' ? companyConfirmContract(cid) : partnerConfirmContract(cid)), '已确认合同');
}

const TIMELINE_NAMES: Record<string, string> = {
  submitted: '提交申请',
  demand_added: '追加需求单',
  accepted: '服务商接受',
  confirmed: '企业确认',
  rejected: '服务商拒绝',
  declined: '企业拒绝',
  need_info: '服务商请求补充信息',
  info_supplied: '企业补充信息',
  withdrawn: '撤回',
  overdue: '超过答复时限',
  expired: '超时关闭',
  ended: '合作结束',
  disputed: '发起争议',
  dispute_resolved: '平台裁决',
  frozen: '平台冻结',
  unfrozen: '解除冻结',
  contract_uploaded: '上传合同',
  contract_confirmed: '确认合同',
  partner_exiting: '服务商退出中',
};
</script>

<template>
  <ElDrawer :model-value="Boolean(id)" size="640px" :title="`合作详情 #${id ?? ''}`" destroy-on-close @close="emit('closed')">
    <div v-loading="loading" class="cdd">
      <template v-if="d">
        <div class="cdd-head">
          <ElTag :type="COOP_STATUS[d.status]?.type || 'info'">{{ COOP_STATUS[d.status]?.label || d.status }}</ElTag>
          <span>{{ ORIGIN_NAMES[d.origin] || d.origin }} · {{ d.initiator_side === 'company' ? '企业发起' : '服务商发起' }}</span>
          <span v-if="left.text" :class="{ 'cdd-danger': left.danger }">{{ left.text }}</span>
          <ElTag v-if="d.overdue" type="danger" size="small">已超时</ElTag>
        </div>
        <ElDescriptions :column="2" border size="small">
          <ElDescriptionsItem :label="side === 'company' ? '服务商' : '客户企业'">{{ counterpart }}</ElDescriptionsItem>
          <ElDescriptionsItem label="答复截止">{{ fmtTime(d.sla_due_at) || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="成立时间">{{ fmtTime(d.accepted_at) || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="结束时间">{{ fmtTime(d.ended_at) || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="d.reason_code" label="原因">{{ dictName(dicts, 'reject_reason', d.reason_code) || dictName(dicts, 'end_reason', d.reason_code) }} {{ d.reason_text || '' }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="side === 'partner' && d.customer?.contact_email" label="企业邮箱">{{ d.customer.contact_email }}</ElDescriptionsItem>
        </ElDescriptions>

        <ElAlert v-if="d.status === 'need_info' && d.need_info_question" type="warning" :closable="false" :title="`服务商的问题：${d.need_info_question}`" />
        <ElAlert v-if="d.status === 'frozen'" type="error" :closable="false" title="合作已被平台冻结，暂停一切操作；冻结满 30 天未解除将自动结束。" />

        <section v-for="dm in d.demands" :key="dm.id" class="cdd-block">
          <h4>需求单：{{ dm.title || dictName(dicts, 'demand_type', dm.type_code) }}</h4>
          <div class="pp-muted">
            {{ dictName(dicts, 'demand_type', dm.type_code) }} · 预算 {{ dictName(dicts, 'price_band', dm.budget_band) }}
            <template v-if="dm.expect_start">· 期望 {{ dm.expect_start }} ~ {{ dm.expect_end }}</template>
          </div>
          <p class="cdd-pre">{{ dm.description }}</p>
          <div v-if="dm.attachments.length" class="cdd-files">
            <a v-for="f in dm.attachments" :key="f.file_id" href="#" @click.prevent="openAuthFile(f.url)">📎 附件 {{ f.file_id }}</a>
          </div>
          <div class="pp-muted">对接人：{{ dm.contact_name || '—' }} {{ dm.contact_mobile || '' }} {{ dm.contact_email || '' }}</div>
        </section>

        <section v-if="proposal" class="cdd-block">
          <h4>服务商方案</h4>
          <div class="pp-muted">{{ proposal.direction || '' }} {{ proposal.price_band ? '· ' + dictName(dicts, 'price_band', proposal.price_band) : '' }}</div>
          <p class="cdd-pre">{{ proposal.summary }}</p>
        </section>

        <section v-if="d.contracts.length || has('contract')" class="cdd-block">
          <h4>线下合同</h4>
          <div v-for="k in d.contracts" :key="k.id" class="cdd-contract">
            <a v-for="f in k.files" :key="f.file_id" href="#" @click.prevent="openAuthFile(f.url)">📄 合同 {{ k.id }}</a>
            <span class="pp-muted">{{ k.uploader_side === 'company' ? '企业上传' : '服务商上传' }} · {{ fmtTime(k.created_at) }}</span>
            <ElTag v-if="k.confirmed" size="small" type="success">对方已确认</ElTag>
            <ElButton v-else-if="k.uploader_side !== side" size="small" link type="primary" @click="confirmContract(k.id)">确认</ElButton>
          </div>
          <ElUpload v-if="has('contract')" :show-file-list="false" :http-request="uploadContract">
            <ElButton size="small">上传合同附件</ElButton>
          </ElUpload>
        </section>

        <section class="cdd-block">
          <h4>进度</h4>
          <ElTimeline>
            <ElTimelineItem v-for="(t, i) in d.timeline" :key="i" :timestamp="fmtTime(t.at)">
              {{ TIMELINE_NAMES[t.type] || t.type }}
              <span class="pp-muted">{{ t.side === 'company' ? '（企业）' : t.side === 'partner' ? '（服务商）' : t.side === 'platform' ? '（平台）' : '' }}</span>
              <div v-if="t.payload.question || t.payload.content || t.payload.description" class="pp-muted">
                {{ t.payload.question || t.payload.content || t.payload.description }}
              </div>
            </ElTimelineItem>
          </ElTimeline>
        </section>

        <section v-if="mode" class="cdd-block">
          <template v-if="mode === 'reject'">
            <ElSelect v-model="rejectReason" placeholder="拒绝原因">
              <ElOption v-for="o in dicts?.reject_reason ?? []" :key="o.code" :label="o.name" :value="o.code" />
            </ElSelect>
            <ElInput v-model="rejectText" type="textarea" :rows="2" placeholder="补充说明（可选）" />
          </template>
          <ElInput v-else-if="mode === 'need_info'" v-model="question" type="textarea" :rows="3" placeholder="需要企业补充什么？（不要留联系方式）" />
          <template v-else-if="mode === 'end'">
            <ElSelect v-model="endReason" placeholder="结束原因">
              <ElOption v-for="o in (dicts?.end_reason ?? []).filter(x => !x.name.includes('系统'))" :key="o.code" :label="o.name" :value="o.code" />
            </ElSelect>
            <ElInput v-model="formText" type="textarea" :rows="2" placeholder="补充说明（可选）" />
          </template>
          <template v-else-if="mode === 'dispute'">
            <ElSelect v-model="disputeType">
              <ElOption label="服务质量" value="quality" />
              <ElOption label="进度延误" value="delay" />
              <ElOption label="费用争议" value="payment" />
              <ElOption label="其他" value="other" />
            </ElSelect>
            <ElInput v-model="formText" type="textarea" :rows="3" placeholder="描述争议经过" />
          </template>
          <ElInput v-else v-model="formText" type="textarea" :rows="3" :placeholder="mode === 'supply' ? '补充的信息' : '说明（可选）'" />
          <div class="cdd-ops">
            <ElButton @click="mode = ''">取消</ElButton>
            <ElButton type="primary" :loading="busy" @click="submitMode">提交</ElButton>
          </div>
        </section>
      </template>
    </div>
    <template v-if="d" #footer>
      <div class="cdd-ops">
        <ElButton v-if="d.conversation_id" @click="emit('chat', d.conversation_id, counterpart)">对话</ElButton>
        <ElButton v-if="has('accept')" type="primary" :loading="busy" @click="accept">接受</ElButton>
        <ElButton v-if="has('need_info')" @click="mode = 'need_info'">请企业补充</ElButton>
        <ElButton v-if="has('reject')" type="danger" plain @click="mode = 'reject'">拒绝</ElButton>
        <ElButton v-if="has('confirm')" type="primary" :loading="busy" @click="confirmApply">确认合作</ElButton>
        <ElButton v-if="has('decline')" type="danger" plain @click="mode = 'decline'">拒绝</ElButton>
        <ElButton v-if="has('supply') && d.status === 'need_info'" type="primary" @click="mode = 'supply'">补充信息</ElButton>
        <ElButton v-if="has('withdraw')" @click="withdraw">撤回</ElButton>
        <ElButton v-if="has('dispute') && d.status === 'accepted'" type="warning" plain @click="mode = 'dispute'">发起争议</ElButton>
        <ElButton v-if="has('end')" type="danger" plain @click="mode = 'end'">结束合作</ElButton>
      </div>
    </template>
  </ElDrawer>
</template>

<style scoped lang="scss">
.cdd {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.cdd-head {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
}

.cdd-danger {
  color: var(--el-color-danger);
  font-weight: 600;
}

.cdd-block {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 10px 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;

  h4 {
    margin: 0;
  }
}

.cdd-pre {
  margin: 0;
  white-space: pre-wrap;
}

.cdd-files,
.cdd-contract {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.cdd-ops {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 8px;
}

.pp-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
