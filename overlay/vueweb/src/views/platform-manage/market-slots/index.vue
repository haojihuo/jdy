<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElButton,
  ElDatePicker,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDate } from '@/components/billing/billing-format';
import { PROMOTION_STATUS, SellerFeatureOff, SellerStatusTag, featureName, handleSellerError, isFeatureOff } from '@/components/market-seller';
import { SLOT_PLACEMENTS, actAdminPromotion, disableSlot, fetchAdminPromotions, fetchSlots, fetchTopics, saveSlot, saveTopic } from '@/service/api/market-admin';

/**
 * 平台管理 · 应用市场 · 首页推荐位与专题（契约 §8 platform-manage_market-slots；后端 MB Discovery、MS2 Promotion）。
 *
 * - 首页推荐位（MB mks_slots，一行 = 一个排期条目）：位置 BANNER / RECOMMEND / TOPIC、标题、图、链接、指向商品或专题、排序、起止时间；停用即下线；
 * - 专题：标题、封面、摘要、商品清单（企业端 app-market_topic?id=）；
 * - 推广位审核（开关 paid_promotion）：伙伴购买后由平台审核内容；推广位加权 ≤ 15%、每页 ≤ 3、标「推广」由 MS2 服务端保证。
 * MB / MS2 未交付或开关关闭时各标签页显示占位，不影响其他标签。
 */
defineOptions({ name: 'PlatformManageMarketSlots' });

const route = useRoute();
/** ?sub= 指定页签；带活动号进来的都是看推广 */
const tab = ref(String(route.query.sub ?? (route.query.no ? 'promos' : 'slots')));
type Off = { off: boolean; feature?: string; notReady?: boolean };

// ---------------- 推荐位 ----------------
const slots = ref<Api.MarketAdmin.Slot[]>([]);
const slotsOff = ref<Off>({ off: false });
const slotsLoading = ref(false);

async function loadSlots() {
  slotsLoading.value = true;
  try {
    slots.value = await fetchSlots();
    slotsOff.value = { off: false };
  } catch (e) {
    slotsOff.value = isFeatureOff(e);
    if (!slotsOff.value.off) handleSellerError(e, '加载推荐位失败');
  } finally {
    slotsLoading.value = false;
  }
}

const slotVisible = ref(false);
const slotId = ref<number | undefined>();
const slotForm = reactive({
  placement: 'BANNER',
  title: '',
  image: '',
  link: '',
  product_id: undefined as number | undefined,
  topic_id: undefined as number | undefined,
  sort: 0,
  status: 'ACTIVE',
  range: null as [string, string] | null,
});

function openSlot(s?: Api.MarketAdmin.Slot) {
  slotId.value = s?.id;
  Object.assign(slotForm, {
    placement: s?.placement ?? 'BANNER',
    title: s?.title ?? '',
    image: s?.image ?? '',
    link: s?.link ?? '',
    product_id: s?.product_id ?? undefined,
    topic_id: s?.topic_id ?? undefined,
    sort: s?.sort ?? 0,
    status: s?.status ?? 'ACTIVE',
    range: s?.starts_at && s?.ends_at ? [String(s.starts_at).slice(0, 10), String(s.ends_at).slice(0, 10)] : null,
  });
  slotVisible.value = true;
}

async function submitSlot() {
  if (!slotForm.title.trim()) {
    ElMessage.warning('请填写标题');
    return;
  }
  try {
    await saveSlot(
      {
        placement: slotForm.placement,
        title: slotForm.title.trim(),
        image: slotForm.image || null,
        link: slotForm.link || null,
        product_id: slotForm.product_id || null,
        topic_id: slotForm.topic_id || null,
        sort: slotForm.sort,
        status: slotForm.status,
        starts_at: slotForm.range?.[0] ? `${slotForm.range[0]} 00:00:00` : null,
        ends_at: slotForm.range?.[1] ? `${slotForm.range[1]} 23:59:59` : null,
      },
      slotId.value,
    );
    ElMessage.success('已保存');
    slotVisible.value = false;
    loadSlots();
  } catch (e) {
    handleSellerError(e, '保存失败');
  }
}

async function offSlot(s: Api.MarketAdmin.Slot) {
  try {
    await ElMessageBox.confirm(`停用推荐位「${s.title}」？停用后首页不再展示。`, '停用', { type: 'warning' });
    await disableSlot(s.id);
    ElMessage.success('已停用');
    loadSlots();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '停用失败');
  }
}

// ---------------- 专题 ----------------
const topics = ref<Api.MarketAdmin.Topic[]>([]);
const topicsOff = ref<Off>({ off: false });

async function loadTopics() {
  try {
    topics.value = (await fetchTopics({ per_page: 100 })).items;
    topicsOff.value = { off: false };
  } catch (e) {
    topicsOff.value = isFeatureOff(e);
    if (!topicsOff.value.off) handleSellerError(e, '加载专题失败');
  }
}

const topicVisible = ref(false);
const topicId = ref<number | undefined>();
const topicForm = reactive({ code: '', title: '', cover: '', summary: '', status: 'DRAFT', product_ids: '' });

function openTopic(t?: Api.MarketAdmin.Topic) {
  topicId.value = t?.id;
  Object.assign(topicForm, {
    code: t?.code ?? '',
    title: t?.title ?? '',
    cover: t?.cover ?? '',
    summary: t?.summary ?? '',
    status: t?.status ?? 'DRAFT',
    product_ids: (t?.product_ids ?? []).join(','),
  });
  topicVisible.value = true;
}

async function submitTopic() {
  if (!topicForm.title.trim()) {
    ElMessage.warning('请填写专题标题');
    return;
  }
  const ids = topicForm.product_ids
    .split(/[,，\s]+/)
    .map((x) => Number(x))
    .filter((x) => Number.isInteger(x) && x > 0);
  try {
    await saveTopic(
      { code: topicForm.code.trim() || undefined, title: topicForm.title, cover: topicForm.cover || null, summary: topicForm.summary || null, status: topicForm.status, product_ids: ids },
      topicId.value,
    );
    ElMessage.success('已保存');
    topicVisible.value = false;
    loadTopics();
  } catch (e) {
    handleSellerError(e, '保存失败');
  }
}

// ---------------- 推广位审核 ----------------
const promos = ref<Api.MarketPartner.Promotion[]>([]);
const promosOff = ref<Off>({ off: false });
const promoStatus = ref('PENDING_REVIEW');

async function loadPromos() {
  try {
    promos.value = (await fetchAdminPromotions({ status: promoStatus.value || undefined, per_page: 100 })).items;
    promosOff.value = { off: false };
  } catch (e) {
    promosOff.value = isFeatureOff(e);
    if (!promosOff.value.off) handleSellerError(e, '加载推广位失败');
  }
}

async function actPromo(row: Api.MarketPartner.Promotion, act: 'approve' | 'reject') {
  try {
    let reason: string | undefined;
    if (act !== 'approve') {
      const r = await ElMessageBox.prompt('驳回原因（伙伴可见，已付款项会退回）', '驳回推广', {
        inputValidator: (v) => !!v?.trim() || '请填写原因',
      });
      reason = r.value;
    }
    const r = await actAdminPromotion(row, act, { reason });
    // 驳回 = 全额退款，要两个人（MS2_PROMO_REJECT），在「待我处理」由另一位平台人员批准
    ElMessage.success(r?.dual_review_id ? '已发起驳回退款，等另一位平台人员在「待我处理」批准' : '已处理');
    loadPromos();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

function loadAll() {
  loadSlots();
  loadTopics();
  loadPromos();
}

onMounted(loadAll);
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>首页推荐位与专题</h2>
        <p>推荐位排期、专题编排、付费推广位内容审核。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="loadAll">刷新</ElButton>
      </div>
    </div>

    <div class="pp-card">
      <ElTabs v-model="tab">
        <ElTabPane label="首页推荐位" name="slots">
          <SellerFeatureOff v-if="slotsOff.off" :feature="slotsOff.feature ? featureName(slotsOff.feature) : '首页推荐位'" :not-ready="slotsOff.notReady" @retry="loadSlots" />
          <template v-else>
            <div class="ms-toolbar">
              <span class="ms-toolbar__grow" />
              <ElButton :icon="Plus" type="primary" size="small" @click="openSlot()">新增推荐位</ElButton>
            </div>
            <ElTable v-loading="slotsLoading" :data="slots" size="small">
              <ElTableColumn label="位置" width="130">
                <template #default="{ row }">{{ SLOT_PLACEMENTS[row.placement]?.split('（')[0] ?? row.placement }}</template>
              </ElTableColumn>
              <ElTableColumn prop="title" label="标题" min-width="160" />
              <ElTableColumn label="指向" min-width="140">
                <template #default="{ row }">
                  <span v-if="row.product_id" class="msl-item">商品 #{{ row.product_id }}</span>
                  <span v-else-if="row.topic_id" class="msl-item">专题 #{{ row.topic_id }}</span>
                  <span v-else class="ms-sub">{{ row.link || '—' }}</span>
                </template>
              </ElTableColumn>
              <ElTableColumn prop="sort" label="排序" width="70" />
              <ElTableColumn label="排期" width="190">
                <template #default="{ row }">{{ row.starts_at ? formatDate(row.starts_at) : '即时' }} ~ {{ row.ends_at ? formatDate(row.ends_at) : '长期' }}</template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="90">
                <template #default="{ row }">
                  <ElTag size="small" :type="row.status === 'ACTIVE' ? 'success' : 'info'">{{ row.status === 'ACTIVE' ? '生效' : '停用' }}</ElTag>
                  <ElTag v-if="row.is_promoted" size="small" type="warning">推广</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="" width="110">
                <template #default="{ row }">
                  <ElButton link type="primary" @click="openSlot(row)">编辑</ElButton>
                  <ElButton v-if="row.status === 'ACTIVE'" link type="danger" @click="offSlot(row)">停用</ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
          </template>
        </ElTabPane>

        <ElTabPane label="专题" name="topics">
          <SellerFeatureOff v-if="topicsOff.off" :feature="topicsOff.feature ? featureName(topicsOff.feature) : '专题'" :not-ready="topicsOff.notReady" @retry="loadTopics" />
          <template v-else>
            <div class="ms-toolbar">
              <span class="ms-toolbar__grow" />
              <ElButton :icon="Plus" type="primary" size="small" @click="openTopic()">新增专题</ElButton>
            </div>
            <ElTable :data="topics" size="small">
              <ElTableColumn prop="title" label="标题" min-width="180" />
              <ElTableColumn prop="summary" label="摘要" min-width="220" show-overflow-tooltip />
              <ElTableColumn label="商品数" width="80">
                <template #default="{ row }">{{ row.product_ids?.length ?? 0 }}</template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="90">
                <template #default="{ row }">
                  <ElTag size="small" :type="row.status === 'ONLINE' ? 'success' : 'info'">{{ { ONLINE: '已上线', OFFLINE: '已下线' }[String(row.status)] ?? '草稿' }}</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="" width="80">
                <template #default="{ row }">
                  <ElButton link type="primary" @click="openTopic(row)">编辑</ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
          </template>
        </ElTabPane>

        <ElTabPane label="推广位审核" name="promos">
          <SellerFeatureOff v-if="promosOff.off" :feature="promosOff.feature ? featureName(promosOff.feature) : '付费推广位'" :not-ready="promosOff.notReady" @retry="loadPromos" />
          <template v-else>
            <div class="ms-toolbar">
              <ElSelect v-model="promoStatus" size="small" clearable placeholder="全部状态" @change="loadPromos">
                <ElOption v-for="(m, k) in PROMOTION_STATUS" :key="k" :value="k" :label="m.label" />
              </ElSelect>
              <span class="ms-sub">推广位加权 ≤ 15%、每页 ≤ 3 个，并标「推广」。</span>
            </div>
            <ElTable :data="promos" size="small">
              <ElTableColumn label="推广位" width="140">
                <template #default="{ row }">{{ row.slot_name || row.slot_code }}</template>
              </ElTableColumn>
              <ElTableColumn label="商品" min-width="180">
                <template #default="{ row }">{{ row.product_title || `#${row.product_id}` }}</template>
              </ElTableColumn>
              <ElTableColumn label="投放期" width="190">
                <template #default="{ row }">{{ formatDate(row.from) }} ~ {{ formatDate(row.to) }}</template>
              </ElTableColumn>
              <ElTableColumn label="金额" width="100">
                <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="100">
                <template #default="{ row }">
                  <SellerStatusTag :map="PROMOTION_STATUS" :value="row.status" />
                </template>
              </ElTableColumn>
              <ElTableColumn label="" width="160" fixed="right">
                <template #default="{ row }">
                  <template v-if="row.status === 'PENDING_REVIEW'">
                    <ElButton link type="primary" @click="actPromo(row, 'approve')">通过</ElButton>
                    <ElButton link type="danger" @click="actPromo(row, 'reject')">驳回</ElButton>
                  </template>
                  <ElButton v-if="row.status === 'SCHEDULED'" link type="danger" @click="actPromo(row, 'reject')">驳回退款</ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
          </template>
        </ElTabPane>
      </ElTabs>
    </div>

    <ElDialog v-model="slotVisible" :title="slotId ? '编辑推荐位' : '新增推荐位'" width="680px">
      <ElForm label-width="80px">
        <ElFormItem label="位置" required>
          <ElSelect v-model="slotForm.placement" :disabled="!!slotId">
            <ElOption v-for="(n, k) in SLOT_PLACEMENTS" :key="k" :value="k" :label="n" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="标题" required>
          <ElInput v-model="slotForm.title" maxlength="128" />
        </ElFormItem>
        <ElFormItem label="图片">
          <ElInput v-model="slotForm.image" placeholder="图片地址（平台上传）" />
        </ElFormItem>
        <ElFormItem label="指向">
          <div class="msl-items__row">
            <ElInputNumber v-model="slotForm.product_id" :min="1" :controls="false" placeholder="商品 ID" />
            <ElInputNumber v-model="slotForm.topic_id" :min="1" :controls="false" placeholder="或专题 ID" />
            <ElInput v-model="slotForm.link" placeholder="或链接" style="width: 200px" />
          </div>
        </ElFormItem>
        <ElFormItem label="排序">
          <ElInputNumber v-model="slotForm.sort" :min="0" controls-position="right" />
        </ElFormItem>
        <ElFormItem label="排期">
          <ElDatePicker v-model="slotForm.range" type="daterange" value-format="YYYY-MM-DD" start-placeholder="开始" end-placeholder="结束" />
        </ElFormItem>
        <ElFormItem label="状态">
          <ElSelect v-model="slotForm.status">
            <ElOption value="ACTIVE" label="生效" />
            <ElOption value="DISABLED" label="停用" />
          </ElSelect>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="slotVisible = false">取消</ElButton>
        <ElButton type="primary" @click="submitSlot">保存</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="topicVisible" :title="topicId ? '编辑专题' : '新增专题'" width="560px">
      <ElForm label-width="80px">
        <ElFormItem v-if="!topicId" label="编码">
          <ElInput v-model="topicForm.code" placeholder="小写字母、数字、横线（企业端地址），不填自动生成" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="标题" required>
          <ElInput v-model="topicForm.title" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="封面">
          <ElInput v-model="topicForm.cover" placeholder="图片地址（平台上传）" />
        </ElFormItem>
        <ElFormItem label="摘要">
          <ElInput v-model="topicForm.summary" type="textarea" :rows="3" maxlength="255" />
        </ElFormItem>
        <ElFormItem label="商品 ID">
          <ElInput v-model="topicForm.product_ids" placeholder="逗号分隔，按顺序展示" />
        </ElFormItem>
        <ElFormItem label="状态">
          <ElSelect v-model="topicForm.status">
            <ElOption value="DRAFT" label="草稿" :disabled="!!topicId && topicForm.status !== 'DRAFT'" />
            <ElOption value="ONLINE" label="上线" />
            <ElOption value="OFFLINE" label="下线" :disabled="topicForm.status === 'DRAFT'" />
          </ElSelect>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="topicVisible = false">取消</ElButton>
        <ElButton type="primary" @click="submitTopic">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.msl-item {
  display: inline-block;
  margin: 0 6px 4px 0;
  padding: 0 8px;
  border-radius: 4px;
  background: var(--el-fill-color-light);
  font-size: 12px;
}

.msl-items {
  display: flex;
  flex-direction: column;
  gap: 6px;
  width: 100%;

  &__row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }
}
</style>
