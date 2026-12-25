<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElButton,
  ElDatePicker,
  ElDialog,
  ElDropdown,
  ElDropdownItem,
  ElDropdownMenu,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
  vLoading,
} from 'element-plus';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import {
  MoneyInput,
  PRODUCT_STATUS,
  PRODUCT_TYPES,
  SellerFeatureOff,
  SellerStatusTag,
  featureName,
  handleSellerError,
  isFeatureOff,
  labelOf,
  optionsOf,
} from '@/components/market-seller';
import {
  changePartnerProductStatus,
  derivePartnerProduct,
  fetchPartnerProducts,
  schedulePartnerProduct,
  updatePartnerProduct,
} from '@/service/api/market-partner';
import { unpublishProduct } from '@/service/api/market-govern';
import type { ProductHold } from '@/service/api/market-govern';
import HoldNote from './hold-note.vue';
import { leftText, pctText } from './seller-roles';

/**
 * 商品管理 ·「在售与全部商品」：状态、价格状态（规则变更越界 → 宽限倒计时）、销量 / 评分 / 退款率；
 * 上架 / 下架 / 限时上下架 / 派生 / 参与平台组合。编辑资料与打包走作品编辑器（partner-center_market-work-editor）。
 * 状态只经后端 ProductStateMachine 改（M2 §2.5），前端只在合法的起点摆按钮，非法跳转由后端 STATE_CONFLICT 兜底。
 */
defineOptions({ name: 'MarketProductList' });

const props = defineProps<{ canEdit: boolean }>();
const emit = defineEmits<{ skus: [product: Api.MarketPartner.Product]; changed: [] }>();

const router = useRouter();

const loading = ref(false);
const rows = ref<Api.MarketPartner.Product[]>([]);
const total = ref(0);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
/** 已删除的单独一栏，只能看 */
const deleted = ref(false);
const query = reactive({ q: '', status: '', product_type: '', page: 1, per_page: 20 });

async function load() {
  loading.value = true;
  try {
    const params: Record<string, any> = { page: query.page, per_page: query.per_page };
    if (query.q) params.keyword = query.q; // 后端只认 keyword
    if (query.status) params.status = query.status;
    if (query.product_type) params.product_type = query.product_type;
    params.deleted = deleted.value ? 1 : 0;
    const r = await fetchPartnerProducts(params);
    // 后端没认 deleted 参数时，也不能把已删除的和正常的混在一起
    rows.value = r.items.filter((p) => Boolean((p as { deleted_at?: string | null }).deleted_at) === deleted.value);
    total.value = r.total;
    off.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = f;
    else handleSellerError(e, '商品加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(load);
defineExpose({ reload: load });

function search() {
  query.page = 1;
  load();
}

function pickView(v: unknown) {
  deleted.value = Boolean(v);
  search();
}

/** 平台正在处理的，伙伴不能自己重新上架（后端也会拦） */
const holdOf = (p: Api.MarketPartner.Product) => ((p as { hold?: ProductHold | null }).hold ?? null);

function edit(p: Api.MarketPartner.Product) {
  router.push(`/partner-center/market-work-editor?id=${p.id}`);
}

// —— 上架 / 下架 ——
const ON_SALE_FROM = ['APPROVED', 'OFF_SHELF'];

async function toSale(p: Api.MarketPartner.Product) {
  try {
    await ElMessageBox.confirm(
      p.status === 'OFF_SHELF' ? '内容未变的重新上架免审，但价格要符合当前定价规则。确定上架？' : '确定上架？上架后买家即可购买。',
      '上架',
      { type: 'info' },
    );
  } catch {
    return;
  }
  try {
    await changePartnerProductStatus(p.id, { to: 'ON_SALE' });
    ElMessage.success('已上架');
    load();
    emit('changed');
  } catch (e) {
    handleSellerError(e, '上架失败');
  }
}

const offing = ref(0);
async function toOff(p: Api.MarketPartner.Product) {
  if (offing.value) return;
  let reason = '';
  try {
    const r = await ElMessageBox.prompt('下架不影响已经买了的企业；你对他们的售后照常要做。请写下架原因：', `下架「${p.title}」`, {
      inputPlaceholder: '例如：版本整改',
      inputValidator: (v) => {
        const n = [...String(v ?? '').trim()].length;
        return n < 2 ? '原因至少写 2 个字' : n > 200 ? '原因最多 200 个字' : true;
      },
      confirmButtonText: '确认下架',
      cancelButtonText: '取消',
      type: 'warning',
    });
    reason = String((r as { value?: string }).value ?? '').trim();
  } catch {
    return;
  }
  offing.value = p.id;
  try {
    await unpublishProduct(p.id, reason);
    ElMessage.success('已下架');
    load();
    emit('changed');
  } catch (e) {
    handleSellerError(e, '下架失败');
  } finally {
    offing.value = 0;
  }
}

// —— 限时上下架 ——
const scheduleVisible = ref(false);
const scheduleTarget = ref<Api.MarketPartner.Product | null>(null);
const scheduleForm = reactive<{ from: string | null; to: string | null }>({ from: null, to: null });
const scheduling = ref(false);

function openSchedule(p: Api.MarketPartner.Product) {
  scheduleTarget.value = p;
  scheduleForm.from = p.on_sale_from ?? null;
  scheduleForm.to = p.on_sale_to ?? null;
  scheduleVisible.value = true;
}

async function saveSchedule() {
  const p = scheduleTarget.value;
  if (!p) return;
  if (scheduleForm.from && scheduleForm.to && scheduleForm.from >= scheduleForm.to) {
    ElMessage.warning('下架时间要晚于上架时间');
    return;
  }
  scheduling.value = true;
  try {
    await schedulePartnerProduct(p.id, { on_sale_from: scheduleForm.from, on_sale_to: scheduleForm.to });
    ElMessage.success('已保存定时，切换前 24 小时会通知你');
    scheduleVisible.value = false;
    load();
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    scheduling.value = false;
  }
}

// —— 派生新商品（M2 §2.1 derived：只能派生自有商品；差异 < 10% 后端会提示改成新增规格） ——
const deriveVisible = ref(false);
const deriveTarget = ref<Api.MarketPartner.Product | null>(null);
const deriveForm = reactive({ title: '', note: '' });
const deriving = ref(false);

function openDerive(p: Api.MarketPartner.Product) {
  deriveTarget.value = p;
  deriveForm.title = `${p.title}（行业版）`;
  deriveForm.note = '';
  deriveVisible.value = true;
}

async function saveDerive() {
  const p = deriveTarget.value;
  if (!p || !deriveForm.title.trim()) return;
  deriving.value = true;
  try {
    const np = await derivePartnerProduct(p.id, { title: deriveForm.title.trim(), note: deriveForm.note || undefined });
    deriveVisible.value = false;
    ElMessage.success('已生成派生商品草稿，去编辑器调整内容后打包提审');
    if (np?.id) router.push(`/partner-center/market-work-editor?id=${np.id}`);
    else load();
  } catch (e) {
    handleSellerError(e, '派生失败');
  } finally {
    deriving.value = false;
  }
}

// —— 参与平台组合（allow_curated + 底价；平台组合里本商品的分摊不会低于底价） ——
const curatedVisible = ref(false);
const curatedTarget = ref<Api.MarketPartner.Product | null>(null);
const curatedForm = reactive<{ allow: boolean; floor: number | null }>({ allow: false, floor: null });
const curatedSaving = ref(false);

function openCurated(p: Api.MarketPartner.Product) {
  curatedTarget.value = p;
  curatedForm.allow = Boolean(p.allow_curated);
  curatedForm.floor = p.curated_floor_cents ?? null;
  curatedVisible.value = true;
}

async function saveCurated() {
  const p = curatedTarget.value;
  if (!p) return;
  curatedSaving.value = true;
  try {
    await updatePartnerProduct(p.id, { allow_curated: curatedForm.allow, curated_floor_cents: curatedForm.allow ? curatedForm.floor : null });
    ElMessage.success('已保存');
    curatedVisible.value = false;
    load();
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    curatedSaving.value = false;
  }
}

function onMore(cmd: string, p: Api.MarketPartner.Product) {
  if (cmd === 'schedule') openSchedule(p);
  else if (cmd === 'derive') openDerive(p);
  else if (cmd === 'curated') openCurated(p);
}
</script>

<template>
  <div>
    <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature) || '商品管理'" :not-ready="off.notReady" @retry="load" />
    <template v-else>
      <div class="ms-toolbar">
        <ElRadioGroup :model-value="deleted" aria-label="商品范围" @change="pickView">
          <ElRadioButton :value="false">全部商品</ElRadioButton>
          <ElRadioButton :value="true">已删除</ElRadioButton>
        </ElRadioGroup>
        <ElInput v-model="query.q" placeholder="商品名称 / 编码" clearable @keyup.enter="search" @clear="search" />
        <ElSelect v-model="query.status" placeholder="全部状态" clearable @change="search">
          <ElOption v-for="o in optionsOf(PRODUCT_STATUS)" :key="o.value" :label="o.label" :value="o.value" />
        </ElSelect>
        <ElSelect v-model="query.product_type" placeholder="全部类型" clearable @change="search">
          <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :label="o.label" :value="o.value" />
        </ElSelect>
        <span class="ms-toolbar__grow" />
        <ElButton v-if="props.canEdit" type="primary" @click="router.push('/partner-center/market-works')">新建作品并上架</ElButton>
      </div>

      <ElTable v-loading="loading" :data="rows" size="default" :empty-text="deleted ? '没有已删除的商品' : '还没有商品：到「作品与上架」从作品打包提审'">
        <ElTableColumn label="商品" min-width="240">
          <template #default="{ row }">
            <div class="pl-title">
              <img v-if="row.icon" :src="row.icon" alt="" class="pl-icon" />
              <div>
                <div class="pl-name">{{ row.title }}</div>
                <div class="ms-sub">
                  {{ labelOf(PRODUCT_TYPES, row.product_type) }} · <span class="ms-mono">{{ row.code }}</span>
                  <ElTag v-if="row.ai_generated" size="small" type="info" effect="plain">AI 生成</ElTag>
                  <ElTag v-if="row.allow_curated" size="small" type="success" effect="plain">参与平台组合</ElTag>
                </div>
              </div>
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" min-width="220">
          <template #default="{ row }">
            <ElTag v-if="row.deleted_at" type="info" size="small">已删除 {{ formatDateTime(row.deleted_at) }}</ElTag>
            <SellerStatusTag v-else :map="PRODUCT_STATUS" :value="row.status" />
            <HoldNote v-if="holdOf(row)" :hold="holdOf(row)!" :title="row.title" :can-edit="props.canEdit" @changed="load" />
            <div v-if="row.on_sale_from || row.on_sale_to" class="ms-sub">
              定时 {{ formatDateTime(row.on_sale_from) }} ~ {{ formatDateTime(row.on_sale_to) }}
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="价格状态" width="150">
          <template #default="{ row }">
            <template v-if="row.price_status === 'NEEDS_ADJUST'">
              <ElTag type="warning" size="small">待调整</ElTag>
              <div class="ms-sub pl-warn">{{ leftText(row.price_adjust_deadline) || '宽限期内' }}，逾期暂停销售</div>
            </template>
            <span v-else class="ms-sub">正常</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="起售价" width="110" align="right">
          <template #default="{ row }">{{ formatCents(row.min_price_cents) }}</template>
        </ElTableColumn>
        <ElTableColumn label="近 90 天销量" width="110" align="right">
          <template #default="{ row }">{{ row.sales_90d ?? '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="评分" width="80" align="right">
          <template #default="{ row }">{{ row.rating ? Number(row.rating).toFixed(1) : '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="质量退款率" width="110" align="right">
          <template #default="{ row }">{{ pctText(row.refund_rate) }}</template>
        </ElTableColumn>
        <ElTableColumn v-if="!deleted" label="操作" width="260" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="emit('skus', row)">规格与价格</ElButton>
            <template v-if="props.canEdit">
              <ElButton link type="primary" @click="edit(row)">编辑</ElButton>
              <ElButton v-if="ON_SALE_FROM.includes(row.status) && !holdOf(row)" link type="success" @click="toSale(row)">上架</ElButton>
              <ElButton v-if="row.status === 'ON_SALE'" link type="warning" :loading="offing === row.id" @click="toOff(row)">下架</ElButton>
              <ElDropdown trigger="click" @command="(c: string) => onMore(c, row)">
                <ElButton link type="primary">更多</ElButton>
                <template #dropdown>
                  <ElDropdownMenu>
                    <ElDropdownItem command="schedule">限时上下架</ElDropdownItem>
                    <ElDropdownItem command="derive" :disabled="row.product_type === 'BUNDLE'">派生新商品</ElDropdownItem>
                    <ElDropdownItem command="curated" :disabled="row.product_type === 'BUNDLE'">参与平台组合</ElDropdownItem>
                  </ElDropdownMenu>
                </template>
              </ElDropdown>
            </template>
          </template>
        </ElTableColumn>
      </ElTable>
      <div class="ms-pager">
        <ElPagination
          v-model:current-page="query.page"
          v-model:page-size="query.per_page"
          :total="total"
          :page-sizes="[20, 50, 100]"
          layout="total, sizes, prev, pager, next"
          @current-change="load"
          @size-change="search"
        />
      </div>
    </template>

    <ElDialog v-model="scheduleVisible" title="限时上下架" width="480px">
      <p class="ms-sub">到点由平台定时切换，切换前 24 小时通知你；定时上架时价格若已越界则不上架并通知。留空表示不定时。</p>
      <ElForm label-width="90px">
        <ElFormItem label="上架时间">
          <ElDatePicker v-model="scheduleForm.from" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="不定时" clearable />
        </ElFormItem>
        <ElFormItem label="下架时间">
          <ElDatePicker v-model="scheduleForm.to" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="不定时" clearable />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="scheduleVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="scheduling" @click="saveSchedule">保存</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="deriveVisible" title="派生新商品" width="520px">
      <p class="ms-sub">
        适合做精简版、行业版、加强版。派生商品与原商品结构差异小于 10% 时，建议改为在原商品里新增规格，不另占上架名额。
      </p>
      <ElForm label-width="90px">
        <ElFormItem label="新商品名" required>
          <ElInput v-model="deriveForm.title" maxlength="64" show-word-limit />
        </ElFormItem>
        <ElFormItem label="说明">
          <ElInput v-model="deriveForm.note" type="textarea" :rows="3" placeholder="和原商品有什么不同（选填）" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="deriveVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="deriving" :disabled="!deriveForm.title.trim()" @click="saveDerive">生成草稿</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="curatedVisible" title="参与平台组合" width="480px">
      <p class="ms-sub">
        开启后，平台可以把本商品放进「平台组合」一起售卖；组合价按子项标价比例分摊，你这件分到的金额不会低于下面的底价，结算照常走你的结算单。
      </p>
      <ElForm label-width="100px">
        <ElFormItem label="允许参与">
          <ElSwitch v-model="curatedForm.allow" />
        </ElFormItem>
        <ElFormItem v-if="curatedForm.allow" label="分摊底价">
          <MoneyInput v-model="curatedForm.floor" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="curatedVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="curatedSaving" @click="saveCurated">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.pl-title {
  display: flex;
  align-items: center;
  gap: 10px;
}

.pl-icon {
  width: 36px;
  height: 36px;
  border-radius: 8px;
  object-fit: cover;
  border: 1px solid var(--el-border-color-lighter);
}

.pl-name {
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.pl-warn {
  color: var(--el-color-warning);
}
</style>
