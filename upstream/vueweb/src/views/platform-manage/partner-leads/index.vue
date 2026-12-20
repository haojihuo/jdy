<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { handlePartnerError, partnerErrorText } from '@/components/partner';
import type { Lead, NcAssignment, NcLeadAdmin, NcStats, Staff } from '@/service/api/partner-coop';
import {
  CLAIM_STATUS,
  FOLLOWUP_KINDS,
  NC_STATUS,
  adminAssignPool,
  adminNcAssign,
  adminNcConvert,
  adminNcScan,
  deleteStaff,
  fetchAdminConfig,
  fetchAdminNcLeads,
  fetchAdminPool,
  fetchNcStats,
  fetchStaff,
  fetchStaffLeads,
  fmtTime,
  leftText,
  saveAdminConfig,
  saveStaff,
  staffConvert,
  staffFollowup,
} from '@/service/api/partner-coop';

/**
 * 平台：公海与新客线索（契约 §8 platform-manage_partner-leads；12 §7.1，P3 §3）。
 *   新客线索：每 10 分钟从中心库只读扫描新注册企业（跳过平台企业、伙伴企业、关闭了回访的企业）；
 *             按「分配规则」分给平台客服（轮询 / 按地区）或授权伙伴（评分加权轮询），24 小时内首次联系，超时收回重分
 *   我的线索：平台客服（平台企业成员、在客服名单里）处理分给自己的线索
 *   转化统计：按客服、按伙伴的首联及时率与转化率
 *   客服名单 / 分配规则 / 公海池总览
 */
defineOptions({ name: 'PlatformManagePartnerLeads' });

const tab = ref('nc');

// —— 新客线索 ——
const ncQ = reactive({ status: '', stage: '', page: 1 });
const ncRows = ref<NcLeadAdmin[]>([]);
const ncTotal = ref(0);
const ncLoading = ref(false);
async function loadNc() {
  ncLoading.value = true;
  try {
    const r = await fetchAdminNcLeads(ncQ);
    ncRows.value = r.items;
    ncTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载失败');
  } finally {
    ncLoading.value = false;
  }
}

async function scan() {
  try {
    const r = await adminNcScan();
    ElMessage.success(`扫描完成，新增 ${r.created} 条线索`);
    loadNc();
  } catch (e) {
    handlePartnerError(e, '扫描失败（检查中心库只读账号配置）');
  }
}

const assignOpen = ref(false);
const assign = reactive({ id: 0, to: 'staff' as 'staff' | 'partner', user_id: undefined as number | undefined, subject_id: undefined as number | undefined });
function openAssign(id: number) {
  Object.assign(assign, { id, to: 'staff', user_id: undefined, subject_id: undefined });
  assignOpen.value = true;
  if (!staff.value.length) loadStaff();
}

async function doAssign() {
  try {
    if (tab.value === 'pool') {
      if (!assign.subject_id) return;
      await adminAssignPool(assign.id, assign.subject_id);
    } else {
      await adminNcAssign(assign.id, assign.to === 'staff' ? { user_id: assign.user_id } : { subject_id: assign.subject_id });
    }
    ElMessage.success('已指派');
    assignOpen.value = false;
    if (tab.value === 'pool') loadPool();
    else loadNc();
  } catch (e) {
    handlePartnerError(e, '指派失败');
  }
}

async function convert(id: number) {
  try {
    await ElMessageBox.confirm('标记该线索已转化（企业已付费 / 签约）？', '标记转化');
    await adminNcConvert(id);
    loadNc();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '操作失败');
  }
}

// —— 我的线索（平台客服） ——
const mine = ref<NcAssignment[]>([]);
const mineError = ref('');
async function loadMine() {
  try {
    mine.value = await fetchStaffLeads();
    mineError.value = '';
  } catch (e) {
    mineError.value = partnerErrorText(e, '你不在平台客服名单里');
  }
}

const fuOpen = ref(false);
const fu = reactive({ leadId: 0, kind: 'phone', content: '' });
async function submitFu() {
  if (!fu.content.trim()) return;
  try {
    await staffFollowup(fu.leadId, fu.kind, fu.content.trim());
    fuOpen.value = false;
    loadMine();
  } catch (e) {
    handlePartnerError(e, '保存失败');
  }
}

async function mineConvert(leadId: number) {
  try {
    await staffConvert(leadId);
    loadMine();
  } catch (e) {
    handlePartnerError(e, '操作失败');
  }
}

// —— 统计 ——
const statDays = ref(90);
const stats = ref<NcStats | null>(null);
async function loadStats() {
  try {
    stats.value = await fetchNcStats(statDays.value);
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

function pct(v: number) {
  return `${(v * 100).toFixed(1)}%`;
}

// —— 客服名单 ——
const staff = ref<Staff[]>([]);
const staffOpen = ref(false);
const staffForm = reactive({ id: undefined as number | undefined, user_id: undefined as number | undefined, name: '', regions: '', enabled: true });
async function loadStaff() {
  try {
    staff.value = await fetchStaff();
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

function editStaff(s?: Staff) {
  Object.assign(staffForm, s ? { id: s.id, user_id: s.user_id, name: s.name, regions: s.regions.join(','), enabled: Boolean(s.enabled) } : { id: undefined, user_id: undefined, name: '', regions: '', enabled: true });
  staffOpen.value = true;
}

async function submitStaff() {
  if (!staffForm.user_id || !staffForm.name.trim()) {
    ElMessage.warning('请填写用户 id 和姓名');
    return;
  }
  try {
    await saveStaff({
      id: staffForm.id,
      user_id: staffForm.user_id,
      name: staffForm.name.trim(),
      regions: staffForm.regions.split(/[,，\s]+/).filter(Boolean),
      enabled: staffForm.enabled,
    });
    staffOpen.value = false;
    loadStaff();
  } catch (e) {
    handlePartnerError(e, '保存失败（用户必须是平台企业成员）');
  }
}

async function removeStaff(s: Staff) {
  try {
    await ElMessageBox.confirm(`移出客服名单：${s.name}？已分给他的线索不受影响。`, '移出');
    await deleteStaff(s.id);
    loadStaff();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '操作失败');
  }
}

// —— 分配规则 ——
const rule = reactive({
  nc_enabled: true,
  nc_mode: 'platform_then_partner',
  nc_platform_strategy: 'round_robin',
  nc_platform_days: 7,
  nc_first_contact_hours: 24,
  nc_protect_days: 14,
  nc_partner_min_score: 70,
  nc_backfill_days: 3,
  nc_max_reassign: 5,
});
async function loadRule() {
  try {
    const r = await fetchAdminConfig();
    (Object.keys(rule) as (keyof typeof rule)[]).forEach(k => {
      if (r.values[k] !== undefined) (rule as Record<string, unknown>)[k] = r.values[k];
    });
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function saveRule() {
  try {
    await saveAdminConfig({ ...rule });
    ElMessage.success('已保存，新分配按新规则执行');
  } catch (e) {
    handlePartnerError(e, '保存失败');
  }
}

// —— 公海池 ——
const pool = ref<Lead[]>([]);
const poolStatus = ref('');
async function loadPool() {
  try {
    pool.value = (await fetchAdminPool({ status: poolStatus.value || undefined })).items;
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

function onTab(name: string | number) {
  const m: Record<string, () => void> = { nc: loadNc, mine: loadMine, stats: loadStats, staff: loadStaff, rule: loadRule, pool: loadPool };
  m[String(name)]?.();
}

onMounted(() => onTab(tab.value));
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>公海与新客线索</h2>
        <p>新客线索由系统扫描新注册企业自动生成；企业可在合作偏好里关闭回访，关闭后线索自动关闭。</p>
      </div>
    </header>

    <ElTabs v-model="tab" class="pp-card" @tab-change="onTab">
      <ElTabPane label="新客线索" name="nc">
        <div class="pl-row">
          <ElSelect v-model="ncQ.status" placeholder="状态" clearable @change="loadNc">
            <ElOption v-for="(n, k) in NC_STATUS" :key="k" :label="n" :value="k" />
          </ElSelect>
          <ElSelect v-model="ncQ.stage" placeholder="阶段" clearable @change="loadNc">
            <ElOption label="平台客服阶段" value="platform" />
            <ElOption label="伙伴阶段" value="partner" />
          </ElSelect>
          <ElButton @click="scan">立即扫描</ElButton>
        </div>
        <ElTable v-loading="ncLoading" :data="ncRows">
          <ElTableColumn type="expand">
            <template #default="{ row }">
              <div v-for="a in row.assignments" :key="a.id" class="pl-assign">
                <ElTag size="small">{{ a.assignee_type === 'platform' ? '客服' : '伙伴' }}</ElTag>
                {{ a.staff_name || a.partner_name }} · {{ NC_STATUS[a.status] || a.status }} · 分配 {{ fmtTime(a.assigned_at) }} · 首联
                {{ a.contacted_at ? fmtTime(a.contacted_at) : '未联系' }}
                <span v-if="a.end_reason" class="pp-muted">（{{ a.end_reason }}）</span>
                <div v-for="(f, i) in a.followups" :key="i" class="pp-muted pl-fu">{{ FOLLOWUP_KINDS[f.kind] || f.kind }}：{{ f.content }} · {{ fmtTime(f.created_at) }}</div>
              </div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="企业" prop="company_name" min-width="180" />
          <ElTableColumn label="联系人" width="170">
            <template #default="{ row }">{{ row.contact_name || '' }} {{ row.contact_mobile || '' }}</template>
          </ElTableColumn>
          <ElTableColumn label="地区" prop="region" width="120" />
          <ElTableColumn label="阶段" width="90">
            <template #default="{ row }">{{ row.stage === 'platform' ? '平台' : row.stage === 'partner' ? '伙伴' : '结束' }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">
              <ElTag size="small">{{ NC_STATUS[row.status] || row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="分配次数" prop="assign_count" width="90" />
          <ElTableColumn label="创建" width="150">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="150">
            <template #default="{ row }">
              <template v-if="row.status !== 'converted' && row.status !== 'closed'">
                <ElButton link type="primary" @click="openAssign(row.id)">指派</ElButton>
                <ElButton link @click="convert(row.id)">标记转化</ElButton>
              </template>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElPagination v-if="ncTotal > 50" v-model:current-page="ncQ.page" :page-size="50" :total="ncTotal" layout="prev, pager, next, total" @current-change="loadNc" />
      </ElTabPane>

      <ElTabPane label="我的线索" name="mine">
        <ElAlert v-if="mineError" type="info" :closable="false" :title="mineError" />
        <ElTable v-else :data="mine">
          <ElTableColumn label="企业" prop="company_name" min-width="180" />
          <ElTableColumn label="联系人" width="170">
            <template #default="{ row }">{{ row.contact_name || '' }} {{ row.contact_mobile || '' }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">{{ NC_STATUS[row.status] || row.status }}</template>
          </ElTableColumn>
          <ElTableColumn label="首联期限" width="170">
            <template #default="{ row }">
              <span v-if="row.status === 'assigned'" :class="{ 'pl-danger': leftText(row.first_contact_due_at).danger }">{{ leftText(row.first_contact_due_at).text }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="跟进" min-width="200">
            <template #default="{ row }">
              <div v-for="(f, i) in row.followups" :key="i" class="pp-muted">{{ FOLLOWUP_KINDS[f.kind] || f.kind }}：{{ f.content }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="160">
            <template #default="{ row }">
              <template v-if="row.status === 'assigned' || row.status === 'contacted'">
                <ElButton link type="primary" @click="Object.assign(fu, { leadId: row.lead_id, kind: 'phone', content: '' }); fuOpen = true">记跟进</ElButton>
                <ElButton link @click="mineConvert(row.lead_id)">已转化</ElButton>
              </template>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="转化统计" name="stats">
        <div class="pl-row">
          <ElSelect v-model="statDays" @change="loadStats">
            <ElOption label="近 30 天" :value="30" />
            <ElOption label="近 90 天" :value="90" />
            <ElOption label="近 365 天" :value="365" />
          </ElSelect>
          <span v-if="stats">线索 {{ stats.total }} 条，转化 {{ stats.converted }} 条，转化率 {{ pct(stats.conversion_rate) }}</span>
        </div>
        <template v-if="stats">
          <h4>按平台客服</h4>
          <ElTable :data="stats.by_staff">
            <ElTableColumn label="客服" min-width="140">
              <template #default="{ row }">{{ row.name || row.key }}</template>
            </ElTableColumn>
            <ElTableColumn label="分配" prop="assigned" />
            <ElTableColumn label="已联系" prop="contacted" />
            <ElTableColumn label="24h 首联率">
              <template #default="{ row }">{{ pct(row.on_time_rate) }}</template>
            </ElTableColumn>
            <ElTableColumn label="转化" prop="converted" />
            <ElTableColumn label="转化率">
              <template #default="{ row }">{{ pct(row.conversion_rate) }}</template>
            </ElTableColumn>
          </ElTable>
          <h4>按伙伴</h4>
          <ElTable :data="stats.by_partner">
            <ElTableColumn label="伙伴" min-width="140">
              <template #default="{ row }">{{ row.name || row.key }}</template>
            </ElTableColumn>
            <ElTableColumn label="分配" prop="assigned" />
            <ElTableColumn label="已联系" prop="contacted" />
            <ElTableColumn label="24h 首联率">
              <template #default="{ row }">{{ pct(row.on_time_rate) }}</template>
            </ElTableColumn>
            <ElTableColumn label="转化" prop="converted" />
            <ElTableColumn label="转化率">
              <template #default="{ row }">{{ pct(row.conversion_rate) }}</template>
            </ElTableColumn>
          </ElTable>
        </template>
      </ElTabPane>

      <ElTabPane label="客服名单" name="staff">
        <ElAlert type="info" :closable="false" title="平台客服必须是平台企业的成员（由平台管理员在组织权限里维护）；这里决定谁参与新客线索分配，以及按地区分配时负责的地区。" />
        <ElButton class="pl-mt" type="primary" @click="editStaff()">添加客服</ElButton>
        <ElTable :data="staff">
          <ElTableColumn label="用户 id" prop="user_id" width="100" />
          <ElTableColumn label="姓名" prop="name" />
          <ElTableColumn label="负责地区">
            <template #default="{ row }">{{ row.regions.join('、') || '不限' }}</template>
          </ElTableColumn>
          <ElTableColumn label="启用" width="80">
            <template #default="{ row }">{{ row.enabled ? '是' : '否' }}</template>
          </ElTableColumn>
          <ElTableColumn label="最近分配" width="160">
            <template #default="{ row }">{{ fmtTime(row.last_assigned_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="130">
            <template #default="{ row }">
              <ElButton link type="primary" @click="editStaff(row)">编辑</ElButton>
              <ElButton link type="danger" @click="removeStaff(row)">移出</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="分配规则" name="rule">
        <ElForm label-width="220px" class="pl-rule">
          <ElFormItem label="启用新客线索">
            <ElSwitch v-model="rule.nc_enabled" />
          </ElFormItem>
          <ElFormItem label="分配方式">
            <ElRadioGroup v-model="rule.nc_mode">
              <ElRadioButton value="platform">只给平台客服</ElRadioButton>
              <ElRadioButton value="partner">只给授权伙伴</ElRadioButton>
              <ElRadioButton value="platform_then_partner">先平台 N 天，再转伙伴</ElRadioButton>
            </ElRadioGroup>
          </ElFormItem>
          <ElFormItem label="平台客服分配策略">
            <ElRadioGroup v-model="rule.nc_platform_strategy">
              <ElRadioButton value="round_robin">轮询</ElRadioButton>
              <ElRadioButton value="region">按地区</ElRadioButton>
            </ElRadioGroup>
          </ElFormItem>
          <ElFormItem label="平台阶段天数（N）">
            <ElInputNumber v-model="rule.nc_platform_days" :min="1" :max="60" />
          </ElFormItem>
          <ElFormItem label="首次联系时限（小时）">
            <ElInputNumber v-model="rule.nc_first_contact_hours" :min="1" :max="168" />
          </ElFormItem>
          <ElFormItem label="伙伴保护期（天）">
            <ElInputNumber v-model="rule.nc_protect_days" :min="1" :max="90" />
          </ElFormItem>
          <ElFormItem label="伙伴最低评分">
            <ElInputNumber v-model="rule.nc_partner_min_score" :min="0" :max="100" />
          </ElFormItem>
          <ElFormItem label="首次启用回扫天数">
            <ElInputNumber v-model="rule.nc_backfill_days" :min="0" :max="30" />
          </ElFormItem>
          <ElFormItem label="最多重分次数">
            <ElInputNumber v-model="rule.nc_max_reassign" :min="1" :max="20" />
          </ElFormItem>
          <ElFormItem>
            <ElButton type="primary" @click="saveRule">保存</ElButton>
          </ElFormItem>
        </ElForm>
      </ElTabPane>

      <ElTabPane label="公海池" name="pool">
        <ElSelect v-model="poolStatus" placeholder="状态" clearable class="pl-mt" @change="loadPool">
          <ElOption label="开放" value="open" />
          <ElOption label="已领满" value="full" />
          <ElOption label="已关闭" value="closed" />
        </ElSelect>
        <ElTable :data="pool">
          <ElTableColumn type="expand">
            <template #default="{ row }">
              <div v-for="c in row.claims ?? []" :key="c.id" class="pl-assign">
                {{ c.partner_name }} · {{ CLAIM_STATUS[c.status] || c.status }} · {{ fmtTime(c.claimed_at) }}
                <span v-if="c.release_reason" class="pp-muted">（{{ c.release_reason }}）</span>
              </div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="企业" prop="company_name" min-width="180" />
          <ElTableColumn label="类型" width="100">
            <template #default="{ row }">{{ row.type === 'public_demand' ? '公开需求' : '企业画像' }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" prop="status" width="90" />
          <ElTableColumn label="领取" width="80">
            <template #default="{ row }">{{ row.claim_count }}/{{ row.max_claims }}</template>
          </ElTableColumn>
          <ElTableColumn label="到期" width="150">
            <template #default="{ row }">{{ fmtTime(row.expire_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="90">
            <template #default="{ row }">
              <ElButton v-if="row.status !== 'closed'" link type="primary" @click="openAssign(row.id)">指派</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>
    </ElTabs>

    <ElDialog v-model="assignOpen" title="指派线索" width="460px">
      <ElForm label-width="90px">
        <ElFormItem v-if="tab !== 'pool'" label="指派给">
          <ElRadioGroup v-model="assign.to">
            <ElRadioButton value="staff">平台客服</ElRadioButton>
            <ElRadioButton value="partner">伙伴</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="tab !== 'pool' && assign.to === 'staff'" label="客服">
          <ElSelect v-model="assign.user_id">
            <ElOption v-for="s in staff" :key="s.user_id" :label="s.name" :value="s.user_id" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-else label="伙伴主体 id">
          <ElInputNumber v-model="assign.subject_id" :min="1" />
          <div class="pp-muted">占用该伙伴本月领取额度</div>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="assignOpen = false">取消</ElButton>
        <ElButton type="primary" @click="doAssign">确定</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="fuOpen" title="记录跟进" width="460px">
      <ElForm label-width="60px">
        <ElFormItem label="方式">
          <ElSelect v-model="fu.kind">
            <ElOption v-for="(n, k) in FOLLOWUP_KINDS" :key="k" :label="n" :value="k" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="内容">
          <ElInput v-model="fu.content" type="textarea" :rows="3" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="fuOpen = false">取消</ElButton>
        <ElButton type="primary" @click="submitFu">保存</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="staffOpen" title="平台客服" width="460px">
      <ElForm label-width="90px">
        <ElFormItem label="用户 id">
          <ElInputNumber v-model="staffForm.user_id" :min="1" :disabled="Boolean(staffForm.id)" />
        </ElFormItem>
        <ElFormItem label="姓名">
          <ElInput v-model="staffForm.name" />
        </ElFormItem>
        <ElFormItem label="负责地区">
          <ElInput v-model="staffForm.regions" placeholder="逗号分隔，如 浙江,江苏；留空=不限" />
        </ElFormItem>
        <ElFormItem label="启用">
          <ElSwitch v-model="staffForm.enabled" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="staffOpen = false">取消</ElButton>
        <ElButton type="primary" @click="submitStaff">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.pl-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
}

.pl-mt {
  margin: 10px 0;
}

.pl-assign {
  padding: 4px 16px;
  font-size: 13px;
}

.pl-fu {
  padding-left: 20px;
}

.pl-danger {
  color: var(--el-color-danger);
}

.pl-rule {
  max-width: 760px;
}
</style>
