<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElDrawer,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import type { CoopDetail, CoopSummary, Report } from '@/service/api/partner-coop';
import {
  COOP_STATUS,
  ORIGIN_NAMES,
  REPORT_RESULTS,
  adminCoopAct,
  fetchAdminConversation,
  fetchAdminCooperation,
  fetchAdminCooperations,
  fetchReports,
  fmtTime,
  resolveReport,
} from '@/service/api/partner-coop';

/**
 * 平台：合作与对话监管（契约 §8 platform-manage_partner-coop；P3 §2.6、§5.4、§6）。
 *   合作：全平台合作列表（含超时未答复筛选）、冻结 / 解冻、争议裁决
 *   举报：消息举报带前后 20 条快照；处理结果：驳回 / 警告 / 扣分 / 限制主动联系 / 下架 / 提请清退
 * 平台看对话正文必须关联举报或争议并写明原因，后端记审计日志（隐私）。
 */
defineOptions({ name: 'PlatformManagePartnerCoop' });

const tab = ref('coops');

// —— 合作 ——
const q = reactive({ status: '', origin: '', overdue: 0, page: 1 });
const rows = ref<CoopSummary[]>([]);
const total = ref(0);
const stats = ref<Record<string, number>>({});
const loading = ref(false);
async function load() {
  loading.value = true;
  try {
    const r = await fetchAdminCooperations({ ...q, overdue: q.overdue || undefined });
    rows.value = r.items;
    total.value = r.total;
    stats.value = r.stats || {};
  } catch (e) {
    handlePartnerError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

const detail = ref<(CoopDetail & Record<string, unknown>) | null>(null);
async function openDetail(id: number) {
  try {
    detail.value = await fetchAdminCooperation(id);
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function freeze(id: number, on: boolean) {
  try {
    if (on) {
      const { value } = await ElMessageBox.prompt('冻结原因（双方可见）', '冻结合作', { inputValue: '平台风控核查' });
      await adminCoopAct(id, 'freeze', { reason: value });
    } else {
      await adminCoopAct(id, 'unfreeze');
    }
    ElMessage.success(on ? '已冻结' : '已解冻');
    openDetail(id);
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '操作失败');
  }
}

const ruling = reactive({ open: false, id: 0, result: 'no_fault', continue: true, note: '' });
async function submitRuling() {
  try {
    await adminCoopAct(ruling.id, 'resolve-dispute', { result: ruling.result, continue: ruling.continue, note: ruling.note });
    ElMessage.success('已裁决');
    ruling.open = false;
    openDetail(ruling.id);
    load();
  } catch (e) {
    handlePartnerError(e, '裁决失败');
  }
}

// —— 举报 ——
const reportStatus = ref('pending');
const reports = ref<Report[]>([]);
async function loadReports() {
  try {
    reports.value = await fetchReports({ status: reportStatus.value || undefined });
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

const rs = reactive({ open: false, id: 0, result_code: 'WARN', days: 30 as number | undefined, note: '' });
function openResolve(r: Report) {
  Object.assign(rs, { open: true, id: r.id, result_code: 'WARN', days: 30, note: '' });
}

async function submitResolve() {
  try {
    await resolveReport(rs.id, { result_code: rs.result_code, days: ['NO_OUTREACH', 'DELIST'].includes(rs.result_code) ? rs.days : null, note: rs.note });
    ElMessage.success('已处理');
    rs.open = false;
    loadReports();
  } catch (e) {
    handlePartnerError(e, '处理失败');
  }
}

// —— 查看会话（需原因） ——
/** 平台看到的是原始消息行（sender_side 等字段） */
const conv = ref<{ items: Record<string, any>[] } | null>(null);
async function viewConversation(id: number, hint: string) {
  try {
    const { value } = await ElMessageBox.prompt('查看对话正文会记入审计日志，请写明原因（关联的举报 / 争议编号）', '查看对话', { inputValue: hint });
    conv.value = await fetchAdminConversation(id, value || hint);
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '查看失败');
  }
}

function evidenceMessages(r: Report): { id?: number; sender_side?: string; side?: string; body?: string | null; created_at?: string; at?: string }[] {
  const ev = r.evidence as Record<string, unknown> | null;
  if (!ev) return [];
  const list = (ev.messages ?? ev.items ?? []) as unknown;
  return Array.isArray(list) ? list : [];
}

function onTab(name: string | number) {
  if (name === 'coops') load();
  if (name === 'reports') loadReports();
}

onMounted(load);
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>合作与对话监管</h2>
        <p>冻结 / 争议裁决 / 举报处理。查看对话正文仅限处理举报或争议，并记审计日志。</p>
      </div>
    </header>

    <ElTabs v-model="tab" class="pp-card" @tab-change="onTab">
      <ElTabPane label="合作" name="coops">
        <div class="pco-row">
          <ElSelect v-model="q.status" placeholder="状态" clearable @change="load">
            <ElOption v-for="(m, k) in COOP_STATUS" :key="k" :label="`${m.label}（${stats[k] ?? 0}）`" :value="k" />
          </ElSelect>
          <ElSelect v-model="q.origin" placeholder="来源" clearable @change="load">
            <ElOption v-for="(n, k) in ORIGIN_NAMES" :key="k" :label="n" :value="k" />
          </ElSelect>
          <ElSwitch v-model="q.overdue" :active-value="1" :inactive-value="0" active-text="只看超时未答复" @change="load" />
        </div>
        <ElTable v-loading="loading" :data="rows" @row-click="(r: CoopSummary) => openDetail(r.id)">
          <ElTableColumn label="#" prop="id" width="70" />
          <ElTableColumn label="企业" prop="company_name" min-width="160" />
          <ElTableColumn label="伙伴" prop="partner_name" min-width="160" />
          <ElTableColumn label="来源" width="100">
            <template #default="{ row }">{{ ORIGIN_NAMES[row.origin] || row.origin }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="130">
            <template #default="{ row }">
              <ElTag :type="COOP_STATUS[row.status]?.type || 'info'" size="small">{{ COOP_STATUS[row.status]?.label || row.status }}</ElTag>
              <ElTag v-if="row.overdue" size="small" type="danger">超时</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="创建" width="150">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
        </ElTable>
        <ElPagination v-if="total > 50" v-model:current-page="q.page" :page-size="50" :total="total" layout="prev, pager, next, total" @current-change="load" />
      </ElTabPane>

      <ElTabPane label="举报" name="reports">
        <ElSelect v-model="reportStatus" class="pco-mb" @change="loadReports">
          <ElOption label="待处理" value="pending" />
          <ElOption label="已处理" value="resolved" />
          <ElOption label="已驳回" value="rejected" />
          <ElOption label="全部" value="" />
        </ElSelect>
        <ElTable :data="reports">
          <ElTableColumn type="expand">
            <template #default="{ row }">
              <div class="pco-ev">
                <div v-for="(m, i) in evidenceMessages(row)" :key="i" :class="{ 'pco-hit': m.id === row.target_id }">
                  [{{ m.sender_side || m.side }}] {{ m.body }} <span class="pp-muted">{{ fmtTime(m.created_at || m.at) }}</span>
                </div>
                <span v-if="!evidenceMessages(row).length" class="pp-muted">无消息快照</span>
              </div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="#" prop="id" width="70" />
          <ElTableColumn label="举报方" prop="reporter_name" min-width="140" />
          <ElTableColumn label="被举报伙伴" prop="partner_name" min-width="140" />
          <ElTableColumn label="对象" width="90" prop="target_type" />
          <ElTableColumn label="类型" width="110" prop="category" />
          <ElTableColumn label="说明" prop="description" min-width="200" show-overflow-tooltip />
          <ElTableColumn label="状态" width="130">
            <template #default="{ row }">
              <ElTag size="small" :type="row.status === 'pending' ? 'warning' : 'info'">{{ row.result_code ? REPORT_RESULTS[row.result_code] : row.status }}</ElTag>
              <ElTag v-if="row.low_priority" size="small" type="info">低优先级</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="160">
            <template #default="{ row }">
              <ElButton v-if="row.status === 'pending'" link type="primary" @click="openResolve(row)">处理</ElButton>
              <ElButton v-if="row.conversation_id" link @click="viewConversation(Number(row.conversation_id), `举报 #${row.id}`)">看对话</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>
    </ElTabs>

    <ElDrawer :model-value="detail !== null" size="620px" :title="`合作 #${detail?.id ?? ''}`" @close="detail = null">
      <template v-if="detail">
        <p>
          <ElTag :type="COOP_STATUS[detail.status]?.type || 'info'">{{ COOP_STATUS[detail.status]?.label }}</ElTag>
          {{ detail.company_name }} ⇄ {{ detail.partner_name }} · {{ ORIGIN_NAMES[detail.origin] || detail.origin }}
        </p>
        <ElAlert v-if="detail.reason_text" type="info" :closable="false" :title="detail.reason_text" />
        <h4>进度</h4>
        <div v-for="(t, i) in detail.timeline ?? []" :key="i" class="pco-tl">
          {{ fmtTime(t.at) }} · {{ t.type }} <span class="pp-muted">{{ t.side }}</span>
          <div v-if="t.payload.description || t.payload.reason_code" class="pp-muted">{{ t.payload.description || t.payload.reason_code }}</div>
        </div>
        <div class="pco-row pco-ops">
          <ElButton v-if="['accepted', 'disputed'].includes(detail.status)" type="danger" plain @click="freeze(detail.id, true)">冻结</ElButton>
          <ElButton v-if="detail.status === 'frozen'" type="primary" @click="freeze(detail.id, false)">解冻</ElButton>
          <ElButton v-if="detail.status === 'disputed'" type="warning" @click="Object.assign(ruling, { open: true, id: detail.id, result: 'no_fault', continue: true, note: '' })">争议裁决</ElButton>
          <ElButton v-if="detail.conversation_id" @click="viewConversation(detail.conversation_id, `合作 #${detail.id} 争议`)">看对话</ElButton>
        </div>
      </template>
    </ElDrawer>

    <ElDialog v-model="ruling.open" title="争议裁决" width="480px">
      <ElForm label-width="90px">
        <ElFormItem label="责任方">
          <ElSelect v-model="ruling.result">
            <ElOption label="伙伴责任" value="partner_fault" />
            <ElOption label="企业责任" value="company_fault" />
            <ElOption label="无责 / 双方协商" value="no_fault" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="合作继续">
          <ElSwitch v-model="ruling.continue" />
        </ElFormItem>
        <ElFormItem label="说明">
          <ElInput v-model="ruling.note" type="textarea" :rows="3" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="ruling.open = false">取消</ElButton>
        <ElButton type="primary" @click="submitRuling">确定</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="rs.open" title="处理举报" width="480px">
      <ElForm label-width="90px">
        <ElFormItem label="处理结果">
          <ElSelect v-model="rs.result_code">
            <ElOption v-for="(n, k) in REPORT_RESULTS" :key="k" :label="n" :value="k" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="rs.result_code === 'NO_OUTREACH' || rs.result_code === 'DELIST'" label="天数">
          <ElInputNumber v-model="rs.days" :min="1" :max="365" />
        </ElFormItem>
        <ElFormItem label="说明">
          <ElInput v-model="rs.note" type="textarea" :rows="3" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="rs.open = false">取消</ElButton>
        <ElButton type="primary" @click="submitResolve">确定</ElButton>
      </template>
    </ElDialog>

    <ElDialog :model-value="conv !== null" title="对话记录（已记审计）" width="620px" @close="conv = null">
      <div v-for="m in conv?.items ?? []" :key="m.id" class="pco-msg">
        <strong>{{ m.sender_side === 'company' ? '企业' : m.sender_side === 'partner' ? '伙伴' : '系统' }}</strong>
        <span class="pp-muted">{{ fmtTime(m.created_at) }}</span>
        <ElTag v-if="m.masked" size="small" type="warning">已打码</ElTag>
        <div>{{ m.body || m.file_name || '' }}</div>
      </div>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.pco-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
}

.pco-mb {
  margin-bottom: 10px;
}

.pco-ops {
  margin-top: 16px;
}

.pco-tl {
  padding: 4px 0;
  font-size: 13px;
}

.pco-ev {
  padding: 6px 16px;
  font-size: 13px;
}

.pco-hit {
  background: var(--el-color-danger-light-9);
}

.pco-msg {
  padding: 6px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);
}
</style>
