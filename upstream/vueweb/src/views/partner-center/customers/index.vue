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
  ElOption,
  ElPagination,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { handlePartnerError, partnerErrorText } from '@/components/partner';
import type { BlockItem, CoopSummary, Dicts, Outreach } from '@/service/api/partner-coop';
import {
  COOP_STATUS,
  ORIGIN_NAMES,
  OUTREACH_STATUS,
  applyOutreach,
  dictName,
  fetchDicts,
  fetchPartnerBlocks,
  fetchPartnerCooperations,
  fetchPartnerOutreaches,
  fmtTime,
  leftText,
  partnerBlock,
  partnerUnblock,
} from '@/service/api/partner-coop';
import ChatDrawer from '@/views/service-provider/cooperations/modules/chat-drawer.vue';
import CoopDetail from '@/views/service-provider/cooperations/modules/coop-detail.vue';

/**
 * 伙伴：合作与客户（契约 §8 partner-center_customers；P3 §2、§3）。
 *   合作申请与客户：企业发来的申请（48 小时内答复，周末不计；超时会扣分）、合作中客户、历史
 *   我的邀约：主动联系企业的记录；企业点「有意向」后 14 天内可提交正式合作申请（之前不能申请）
 *   拉黑：在对话里拉黑的企业
 * ?id= 打开合作详情；?tab=outreach 打开邀约页（通知里的链接）。
 */
defineOptions({ name: 'PartnerCenterCustomers' });

const route = useRoute();
const tab = ref<'coop' | 'outreach' | 'blocks'>('coop');
const dicts = ref<Dicts | null>(null);
const notPartner = ref('');

const coops = ref<CoopSummary[]>([]);
const total = ref(0);
const q = reactive({ status: 'pending,need_info', initiator: '', page: 1, page_size: 20 });
const loading = ref(false);
const detailId = ref<number | null>(null);

async function loadCoops() {
  loading.value = true;
  try {
    const r = await fetchPartnerCooperations({ ...q });
    coops.value = r.items;
    total.value = r.total;
  } catch (e) {
    notPartner.value = partnerErrorText(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

const chatId = ref<number | null>(null);
const chatTitle = ref('');
function openChat(id: number, title: string) {
  chatTitle.value = title;
  chatId.value = id;
}

const outreaches = ref<Outreach[]>([]);
async function loadOutreaches() {
  try {
    outreaches.value = await fetchPartnerOutreaches();
  } catch (e) {
    handlePartnerError(e, '加载邀约失败');
  }
}

const applyOpen = ref(false);
const applying = ref(false);
const applyForm = reactive({ id: 0, direction: '', summary: '', price_band: '' });
function openApply(o: Outreach) {
  Object.assign(applyForm, { id: o.id, direction: o.direction || '', summary: '', price_band: '' });
  applyOpen.value = true;
}

async function submitApply() {
  if (!applyForm.summary.trim()) {
    ElMessage.warning('请填写方案摘要');
    return;
  }
  applying.value = true;
  try {
    const r = await applyOutreach(applyForm.id, {
      summary: applyForm.summary.trim(),
      direction: applyForm.direction || undefined,
      price_band: applyForm.price_band || undefined,
    });
    ElMessage.success('已提交合作申请，等待企业确认（7 天内）');
    applyOpen.value = false;
    loadOutreaches();
    detailId.value = r.cooperation_id;
  } catch (e) {
    handlePartnerError(e, '提交失败');
  } finally {
    applying.value = false;
  }
}

async function blockFromOutreach(o: Outreach) {
  if (!o.conversation_id) return;
  try {
    await partnerBlock(o.conversation_id);
    ElMessage.success('已拉黑该企业');
  } catch (e) {
    handlePartnerError(e, '操作失败');
  }
}

const blocks = ref<BlockItem[]>([]);
async function loadBlocks() {
  try {
    blocks.value = await fetchPartnerBlocks();
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

async function unblock(b: BlockItem) {
  try {
    await partnerUnblock(b.id);
    loadBlocks();
  } catch (e) {
    handlePartnerError(e, '操作失败');
  }
}

function onTab(name: string | number) {
  if (name === 'outreach') loadOutreaches();
  if (name === 'blocks') loadBlocks();
}

onMounted(async () => {
  dicts.value = await fetchDicts().catch(() => null);
  if (route.query.tab === 'outreach') {
    tab.value = 'outreach';
    loadOutreaches();
  }
  if (route.query.id) {
    q.status = '';
    detailId.value = Number(route.query.id);
  }
  loadCoops();
});
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>合作与客户</h2>
        <p>请在答复时限内处理企业的合作申请（周末不计时）；超时会影响评分与名录排序。合作建立前请勿私下交换联系方式。</p>
      </div>
    </header>
    <ElAlert v-if="notPartner" type="warning" :closable="false" :title="notPartner" />

    <ElTabs v-else v-model="tab" class="pp-card" @tab-change="onTab">
      <ElTabPane label="合作申请与客户" name="coop">
        <div class="pcu-filter">
          <ElSelect v-model="q.status" placeholder="状态" clearable @change="loadCoops">
            <ElOption label="待处理" value="pending,need_info" />
            <ElOption label="合作中" value="accepted,disputed,frozen" />
            <ElOption label="已结束" value="ended" />
            <ElOption label="未成立" value="rejected,expired,withdrawn" />
          </ElSelect>
        </div>
        <ElTable v-loading="loading" :data="coops" @row-click="(r: CoopSummary) => (detailId = r.id)">
          <ElTableColumn label="企业" prop="company_name" min-width="180" />
          <ElTableColumn label="需求" min-width="150">
            <template #default="{ row }">{{ row.demand?.title || dictName(dicts, 'demand_type', row.demand?.type_code) || '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="预算" width="110">
            <template #default="{ row }">{{ dictName(dicts, 'price_band', row.demand?.budget_band) }}</template>
          </ElTableColumn>
          <ElTableColumn label="来源" width="100">
            <template #default="{ row }">{{ ORIGIN_NAMES[row.origin] || row.origin }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="130">
            <template #default="{ row }">
              <ElTag :type="COOP_STATUS[row.status]?.type || 'info'" size="small">{{ COOP_STATUS[row.status]?.label || row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="答复时限" width="150">
            <template #default="{ row }">
              <span v-if="row.status === 'pending' && row.initiator_side === 'company'" :class="{ 'pcu-danger': leftText(row.sla_due_at).danger || row.overdue }">
                {{ row.overdue ? '已超时，请尽快答复' : leftText(row.sla_due_at).text }}
              </span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="90">
            <template #default="{ row }">
              <ElButton v-if="row.conversation_id" link type="primary" @click.stop="openChat(row.conversation_id, row.company_name || '')">对话</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-if="total > q.page_size"
          v-model:current-page="q.page"
          :page-size="q.page_size"
          :total="total"
          layout="prev, pager, next, total"
          @current-change="loadCoops"
        />
      </ElTabPane>

      <ElTabPane label="我的邀约" name="outreach">
        <ElTable :data="outreaches">
          <ElTableColumn label="企业" prop="company_name" min-width="160" />
          <ElTableColumn label="来源" width="90">
            <template #default="{ row }">{{ { search: '搜索', pool: '公海', lead: '新客' }[row.source as 'search'] || row.source }}</template>
          </ElTableColumn>
          <ElTableColumn label="邀约内容" prop="message" min-width="220" show-overflow-tooltip />
          <ElTableColumn label="状态" width="120">
            <template #default="{ row }">
              <ElTag :type="OUTREACH_STATUS[row.status]?.type || 'info'" size="small">{{ OUTREACH_STATUS[row.status]?.label || row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="期限" width="160">
            <template #default="{ row }">
              <span v-if="row.status === 'intent'">申请截止 {{ fmtTime(row.protect_until) }}</span>
              <span v-else-if="row.status === 'pending'">回应截止 {{ fmtTime(row.expire_at) }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="230">
            <template #default="{ row }">
              <ElButton v-if="row.can_apply" link type="primary" @click="openApply(row)">提交合作申请</ElButton>
              <ElButton v-if="row.conversation_id" link @click="openChat(row.conversation_id, row.company_name || '')">对话</ElButton>
              <ElButton v-if="row.cooperation_id" link @click="detailId = row.cooperation_id">查看申请</ElButton>
              <ElButton v-if="row.conversation_id && row.status !== 'blocked'" link type="danger" @click="blockFromOutreach(row)">拉黑</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="拉黑" name="blocks">
        <ElTable :data="blocks">
          <ElTableColumn label="企业" prop="name" />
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

    <ElDialog v-model="applyOpen" title="提交合作申请" width="560px">
      <ElForm label-width="90px">
        <ElFormItem label="合作方向">
          <ElInput v-model="applyForm.direction" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="方案摘要" required>
          <ElInput v-model="applyForm.summary" type="textarea" :rows="5" maxlength="2000" show-word-limit placeholder="不要留联系方式，合作成立后双方可见联系方式" />
        </ElFormItem>
        <ElFormItem label="报价区间">
          <ElSelect v-model="applyForm.price_band" clearable>
            <ElOption v-for="d in dicts?.price_band ?? []" :key="d.code" :label="d.name" :value="d.code" />
          </ElSelect>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="applyOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="applying" @click="submitApply">提交</ElButton>
      </template>
    </ElDialog>

    <CoopDetail
      :id="detailId"
      side="partner"
      :dicts="dicts"
      @closed="detailId = null"
      @changed="loadCoops"
      @chat="(id: number, title: string) => openChat(id, title)"
    />
    <ChatDrawer :conversation-id="chatId" :title="chatTitle" @closed="chatId = null" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.pcu-filter {
  margin-bottom: 10px;
}

.pcu-danger {
  color: var(--el-color-danger);
  font-weight: 600;
}
</style>
