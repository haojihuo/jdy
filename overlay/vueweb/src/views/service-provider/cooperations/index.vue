<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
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
import type { BlockItem, CoopSummary, Dicts, Outreach, Prefs } from '@/service/api/partner-coop';
import {
  COOP_STATUS,
  ORIGIN_NAMES,
  OUTREACH_STATUS,
  companyOutreachAct,
  companyUnblock,
  confirmEmailToken,
  dictName,
  fetchCompanyBlocks,
  fetchCompanyCooperations,
  fetchCompanyOutreaches,
  fetchDicts,
  fetchPrefs,
  fmtTime,
  leftText,
  savePrefs,
  sendPrefsVerifyEmail,
} from '@/service/api/partner-coop';
import ChatDrawer from './modules/chat-drawer.vue';
import CoopDetail from './modules/coop-detail.vue';
import ReferralBanner from './modules/referral-banner.vue';

/**
 * 我的服务商与合作（契约 §8 service-provider_cooperations；P3 §2、§3.3、§4.2）。
 *   合作：我发起的申请、服务商发来的申请（需我确认）、合作中 / 已结束；?id= 直接打开详情
 *   服务商邀约：服务商主动发来的意向邀约，点「有意向」后对方才能提交正式合作申请
 *   合作偏好：是否允许服务商主动联系、是否接受推荐进公海池、新客联系、短信通知、合作邮箱（需验证）——只有超管能改
 *   拉黑名单
 * ?verify_email=<token> 是邮箱验证链接的落地参数（企业合作邮箱和伙伴主页邮箱共用这个入口）。
 */
defineOptions({ name: 'ServiceProviderCooperations' });

const route = useRoute();
const router = useRouter();
const tab = ref<'coop' | 'outreach' | 'prefs' | 'blocks'>('coop');
const dicts = ref<Dicts | null>(null);

// —— 合作 ——
const coops = ref<CoopSummary[]>([]);
const coopTotal = ref(0);
const coopQ = reactive({ status: '', initiator: '', page: 1, page_size: 20 });
const coopLoading = ref(false);
const detailId = ref<number | null>(null);

async function loadCoops() {
  coopLoading.value = true;
  try {
    const r = await fetchCompanyCooperations({ ...coopQ });
    coops.value = r.items;
    coopTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载合作失败');
  } finally {
    coopLoading.value = false;
  }
}

// —— 对话 ——
const chatId = ref<number | null>(null);
const chatTitle = ref('');
const chatOutreach = ref<number | null>(null);
function openChat(id: number, title: string, outreachId: number | null = null) {
  chatTitle.value = title;
  chatOutreach.value = outreachId;
  chatId.value = id;
}

// —— 邀约 ——
const outreaches = ref<Outreach[]>([]);
const outLoading = ref(false);
async function loadOutreaches() {
  outLoading.value = true;
  try {
    outreaches.value = await fetchCompanyOutreaches();
  } catch (e) {
    handlePartnerError(e, '加载邀约失败');
  } finally {
    outLoading.value = false;
  }
}

async function outreachAct(o: Outreach, action: 'intent' | 'decline' | 'block') {
  try {
    await companyOutreachAct(o.id, action);
    ElMessage.success({ intent: '已告知服务商你有意向', decline: '已回复暂不需要（90 天内对方不能再邀约）', block: '已拉黑' }[action]);
    loadOutreaches();
  } catch (e) {
    handlePartnerError(e, '操作失败');
  }
}

function partnerName(o: Outreach) {
  return o.partner && 'name' in o.partner ? o.partner.name || '' : '';
}

// —— 偏好 ——
const prefs = ref<Prefs | null>(null);
const prefSaving = ref(false);
async function loadPrefs() {
  try {
    prefs.value = await fetchPrefs();
  } catch (e) {
    handlePartnerError(e, '加载合作偏好失败');
  }
}

async function savePref() {
  if (!prefs.value) return;
  prefSaving.value = true;
  try {
    const { can_edit: _c, contact_email_verified: _v, ...body } = prefs.value;
    prefs.value = { ...(await savePrefs(body)), can_edit: prefs.value.can_edit };
    ElMessage.success('已保存');
  } catch (e) {
    handlePartnerError(e, '保存失败');
  } finally {
    prefSaving.value = false;
  }
}

async function verifyEmail() {
  try {
    await sendPrefsVerifyEmail();
    ElMessage.success('验证邮件已发送，请到邮箱点击链接');
  } catch (e) {
    handlePartnerError(e, '发送失败');
  }
}

// —— 拉黑 ——
const blocks = ref<BlockItem[]>([]);
async function loadBlocks() {
  try {
    blocks.value = await fetchCompanyBlocks();
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function unblock(b: BlockItem) {
  try {
    await companyUnblock(b.subject_id);
    ElMessage.success('已取消拉黑');
    loadBlocks();
  } catch (e) {
    handlePartnerError(e, '操作失败');
  }
}

function onTab(name: string | number) {
  if (name === 'outreach') loadOutreaches();
  if (name === 'prefs') loadPrefs();
  if (name === 'blocks') loadBlocks();
}

onMounted(async () => {
  dicts.value = await fetchDicts().catch(() => null);
  const token = String(route.query.verify_email || '');
  if (token) {
    try {
      await confirmEmailToken(token);
      ElMessage.success('邮箱验证成功');
    } catch (e) {
      handlePartnerError(e, '验证链接无效或已过期');
    }
    router.replace({ query: {} });
  }
  if (route.query.tab === 'outreach') {
    tab.value = 'outreach';
    loadOutreaches();
  }
  loadCoops();
  if (route.query.id) detailId.value = Number(route.query.id);
});
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>我的服务商与合作</h2>
        <p>服务商需在 48 小时内（周末不计）答复你的申请；合作建立前请通过平台对话沟通，双方联系方式会被隐藏。</p>
        <ReferralBanner />
      </div>
      <div class="pp-head__actions">
        <ElButton type="primary" @click="router.push({ name: 'service-provider_directory' as never })">找服务商</ElButton>
      </div>
    </header>

    <ElTabs v-model="tab" class="pp-card" @tab-change="onTab">
      <ElTabPane label="合作" name="coop">
        <div class="sc-filter">
          <ElSelect v-model="coopQ.status" placeholder="状态" clearable @change="loadCoops">
            <ElOption label="待答复 / 待补充" value="pending,need_info" />
            <ElOption label="合作中" value="accepted,disputed,frozen" />
            <ElOption label="已结束" value="ended" />
            <ElOption label="未成立" value="rejected,expired,withdrawn" />
          </ElSelect>
          <ElSelect v-model="coopQ.initiator" placeholder="发起方" clearable @change="loadCoops">
            <ElOption label="我发起的" value="company" />
            <ElOption label="服务商发起（需我确认）" value="partner" />
          </ElSelect>
        </div>
        <ElTable v-loading="coopLoading" :data="coops" @row-click="(r: CoopSummary) => (detailId = r.id)">
          <ElTableColumn label="服务商" prop="partner_name" min-width="160" />
          <ElTableColumn label="需求" min-width="160">
            <template #default="{ row }">{{ row.demand?.title || dictName(dicts, 'demand_type', row.demand?.type_code) || '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="来源" width="100">
            <template #default="{ row }">{{ ORIGIN_NAMES[row.origin] || row.origin }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="150">
            <template #default="{ row }">
              <ElTag :type="COOP_STATUS[row.status]?.type || 'info'" size="small">{{ COOP_STATUS[row.status]?.label || row.status }}</ElTag>
              <ElTag v-if="row.status === 'pending' && row.initiator_side === 'partner'" size="small" type="danger">待我确认</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="时限" width="150">
            <template #default="{ row }">
              <span :class="{ 'sc-danger': leftText(row.sla_due_at).danger }">{{ row.status === 'pending' ? leftText(row.sla_due_at).text : '' }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="更新" width="150">
            <template #default="{ row }">{{ fmtTime(row.updated_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="110">
            <template #default="{ row }">
              <ElButton v-if="row.conversation_id" link type="primary" @click.stop="openChat(row.conversation_id, row.partner_name)">
                对话<span v-if="row.unread" class="sc-dot"></span>
              </ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-if="coopTotal > coopQ.page_size"
          v-model:current-page="coopQ.page"
          :page-size="coopQ.page_size"
          :total="coopTotal"
          layout="prev, pager, next, total"
          @current-change="loadCoops"
        />
      </ElTabPane>

      <ElTabPane label="服务商邀约" name="outreach">
        <ElAlert type="info" :closable="false" title="服务商只能看到你的脱敏信息；点「有意向」后对方才能看到企业名称并提交正式合作申请。不想被联系可在「合作偏好」关闭。" />
        <ElTable v-loading="outLoading" :data="outreaches">
          <ElTableColumn label="服务商" min-width="150">
            <template #default="{ row }">{{ partnerName(row) }}</template>
          </ElTableColumn>
          <ElTableColumn label="邀约内容" prop="message" min-width="240" show-overflow-tooltip />
          <ElTableColumn label="状态" width="120">
            <template #default="{ row }">
              <ElTag :type="OUTREACH_STATUS[row.status]?.type || 'info'" size="small">{{ OUTREACH_STATUS[row.status]?.label || row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="时间" width="150">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="260">
            <template #default="{ row }">
              <template v-if="row.status === 'pending'">
                <ElButton link type="primary" @click="outreachAct(row, 'intent')">有意向</ElButton>
                <ElButton link @click="outreachAct(row, 'decline')">暂不需要</ElButton>
              </template>
              <ElButton v-if="row.status === 'pending' || row.status === 'intent'" link type="danger" @click="outreachAct(row, 'block')">拉黑</ElButton>
              <ElButton v-if="row.conversation_id" link @click="openChat(row.conversation_id, partnerName(row), row.id)">对话</ElButton>
              <ElButton v-if="row.cooperation_id" link type="primary" @click="detailId = row.cooperation_id">查看申请</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="合作偏好" name="prefs">
        <ElForm v-if="prefs" label-width="200px" :disabled="!prefs.can_edit" class="sc-prefs">
          <ElAlert v-if="!prefs.can_edit" type="info" :closable="false" title="只有企业超管可以修改合作偏好" />
          <ElFormItem label="允许服务商主动联系">
            <ElSwitch v-model="prefs.allow_outreach" />
            <span class="sc-hint">关闭后服务商搜索不到你，也不能发邀约</span>
          </ElFormItem>
          <ElFormItem label="接受服务商推荐（进公海池）">
            <ElSwitch v-model="prefs.in_pool" />
            <span class="sc-hint">开启后，你的脱敏画像（行业、地区、规模）会出现在服务商公海池，最多 3 家可领取联系</span>
          </ElFormItem>
          <ElFormItem label="允许平台及授权服务商回访">
            <ElSwitch v-model="prefs.allow_new_lead" />
          </ElFormItem>
          <ElFormItem label="短信通知新邀约">
            <ElSwitch v-model="prefs.sms_notify" />
          </ElFormItem>
          <ElFormItem label="所属行业">
            <ElSelect v-model="prefs.industry_code" clearable>
              <ElOption v-for="d in dicts?.industry ?? []" :key="d.code" :label="d.name" :value="d.code" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="所在地区">
            <ElSelect v-model="prefs.region_code" clearable filterable>
              <ElOption v-for="d in dicts?.region ?? []" :key="d.code" :label="d.name" :value="d.code" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="企业规模">
            <ElSelect v-model="prefs.size_band" clearable>
              <ElOption v-for="d in dicts?.size_band ?? []" :key="d.code" :label="d.name" :value="d.code" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="合作联系邮箱">
            <ElInput v-model="prefs.contact_email" class="sc-email" placeholder="接收合作进展邮件" />
            <ElTag v-if="prefs.contact_email_verified" type="success" size="small">已验证</ElTag>
            <ElButton v-else-if="prefs.contact_email" link type="primary" @click="verifyEmail">发送验证邮件</ElButton>
          </ElFormItem>
          <ElFormItem>
            <ElButton type="primary" :loading="prefSaving" @click="savePref">保存</ElButton>
          </ElFormItem>
        </ElForm>
      </ElTabPane>

      <ElTabPane label="拉黑名单" name="blocks">
        <ElTable :data="blocks">
          <ElTableColumn label="服务商" prop="name" />
          <ElTableColumn label="时间" width="180">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="120">
            <template #default="{ row }">
              <ElButton link type="primary" @click="unblock(row)">取消拉黑</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>
    </ElTabs>

    <CoopDetail
      :id="detailId"
      side="company"
      :dicts="dicts"
      @closed="detailId = null"
      @changed="loadCoops"
      @chat="(id: number, title: string) => openChat(id, title)"
    />
    <ChatDrawer :conversation-id="chatId" :title="chatTitle" :outreach-id="chatOutreach" @closed="chatId = null" @changed="loadOutreaches" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.sc-filter {
  display: flex;
  gap: 8px;
  margin-bottom: 10px;
}

.sc-danger {
  color: var(--el-color-danger);
}

.sc-dot {
  display: inline-block;
  width: 6px;
  height: 6px;
  margin-left: 3px;
  border-radius: 50%;
  background: var(--el-color-danger);
}

.sc-prefs {
  max-width: 760px;
}

.sc-hint {
  margin-left: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.sc-email {
  width: 280px;
  margin-right: 8px;
}
</style>
