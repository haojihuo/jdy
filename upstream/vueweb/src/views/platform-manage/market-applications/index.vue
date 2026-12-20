<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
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
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import { formatDateTime } from '@/components/billing/billing-format';
import {
  APPLICATION_STATUS,
  PRODUCT_TYPES,
  SellerFeatureOff,
  SellerStatusTag,
  featureName,
  handleSellerError,
  isFeatureOff,
  labelOf,
  optionsOf,
} from '@/components/market-seller';
import { actApplication, addWhitelist, fetchApplications, fetchCategories, fetchWhitelist, removeWhitelist } from '@/service/api/market-admin';

/**
 * 平台管理 · 应用市场 · 上架申请与白名单（契约 §8 platform-manage_market-applications；K1 白名单邀请制）。
 *
 * - 自助申请（MS2 SelfApply，开关 self_apply）：伙伴提交 → 平台审核；通过时可勾选授权类目（主营类目白名单），并进上架白名单；
 * - 白名单（MB listing/whitelist）：邀请制下平台直接加人（伙伴 id + 类目 + 商品类型）或移出（写原因，已上架商品不受影响）。
 * 四道闸门里「状态 / 能力 / 权益 / 保证金」由 partner-service 判，这里只管「是否在白名单、授权哪些类目」。
 */
defineOptions({ name: 'PlatformManageMarketApplications' });

const tab = ref<'apps' | 'whitelist'>('apps');
type Off = { off: boolean; feature?: string; notReady?: boolean };
const appsOff = ref<Off>({ off: false });
const wlOff = ref<Off>({ off: false });
const cats = ref<Api.MarketAdmin.Category[]>([]);

const SOFT_TYPES = ['APP_SYSTEM', 'TEMPLATE', 'AI_TOOL', 'BUNDLE', 'SERVICE'];
const catName = (id: number) => cats.value.find((c) => c.id === id)?.name ?? `#${id}`;

// ---------------- 申请 ----------------
const appsLoading = ref(false);
const apps = ref<(Api.MarketPartner.Application & { partner_name?: string })[]>([]);
const appStatus = ref('SUBMITTED');

async function loadApps() {
  appsLoading.value = true;
  try {
    apps.value = (await fetchApplications({ status: appStatus.value || undefined, per_page: 100 })).items;
    appsOff.value = { off: false };
  } catch (e) {
    appsOff.value = isFeatureOff(e);
    if (!appsOff.value.off) handleSellerError(e, '加载申请失败');
  } finally {
    appsLoading.value = false;
  }
}

const detail = ref<(Api.MarketPartner.Application & { partner_name?: string }) | null>(null);
const approveCats = ref<number[]>([]);

function openApp(a: Api.MarketPartner.Application) {
  detail.value = a;
  approveCats.value = [...(a.category_ids ?? [])];
}

async function approve() {
  if (!detail.value?.id) return;
  try {
    await actApplication(detail.value, 'approve', { category_ids: approveCats.value });
    ElMessage.success('已通过并加入上架白名单');
    detail.value = null;
    loadApps();
  } catch (e) {
    handleSellerError(e, '操作失败');
  }
}

async function reject() {
  if (!detail.value?.id) return;
  try {
    const { value } = await ElMessageBox.prompt('驳回原因（伙伴可见，修改后可重新申请）', '驳回申请', {
      inputValidator: (v) => !!v?.trim() || '请填写原因',
    });
    await actApplication(detail.value, 'reject', { reason: value });
    ElMessage.success('已驳回');
    detail.value = null;
    loadApps();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

// ---------------- 白名单 ----------------
const wlLoading = ref(false);
const whitelist = ref<Record<string, any>[]>([]);

async function loadWhitelist() {
  wlLoading.value = true;
  try {
    whitelist.value = (await fetchWhitelist({ per_page: 200 })).items;
    wlOff.value = { off: false };
  } catch (e) {
    wlOff.value = isFeatureOff(e);
    if (!wlOff.value.off) handleSellerError(e, '加载白名单失败');
  } finally {
    wlLoading.value = false;
  }
}

const addVisible = ref(false);
const addForm = reactive({ partner_id: undefined as number | undefined, category_ids: [] as number[], product_types: ['APP_SYSTEM', 'TEMPLATE', 'AI_TOOL'], note: '' });

async function submitAdd() {
  if (!addForm.partner_id) {
    ElMessage.warning('请填写伙伴 ID（伙伴列表里的主体 ID）');
    return;
  }
  try {
    await addWhitelist({ ...addForm });
    ElMessage.success('已加入白名单');
    addVisible.value = false;
    loadWhitelist();
  } catch (e) {
    handleSellerError(e, '加入失败');
  }
}

async function remove(row: Record<string, any>) {
  try {
    const { value } = await ElMessageBox.prompt('移出后不能新上架；已上架商品不受影响。请写原因：', '移出白名单', {
      inputValidator: (v) => !!v?.trim() || '请填写原因',
      type: 'warning',
    });
    await removeWhitelist(Number(row.partner_id), value);
    ElMessage.success('已移出');
    loadWhitelist();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

function onTab(name: string | number) {
  if (name === 'apps') loadApps();
  else loadWhitelist();
}

onMounted(async () => {
  fetchCategories({ kind: 'BACK' })
    .then((c) => (cats.value = c))
    .catch(() => {});
  loadApps();
});
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>上架申请与白名单</h2>
        <p>市场目前为邀请制：只有白名单里的伙伴能上架，且只能上架授权类目。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="onTab(tab)">刷新</ElButton>
      </div>
    </div>

    <div class="pp-card">
      <ElTabs v-model="tab" @tab-change="onTab">
        <ElTabPane label="自助申请" name="apps">
          <SellerFeatureOff v-if="appsOff.off" :feature="appsOff.feature ? featureName(appsOff.feature) : '自助申请上架'" :not-ready="appsOff.notReady" @retry="loadApps" />
          <template v-else>
            <div class="ms-toolbar">
              <ElSelect v-model="appStatus" placeholder="全部状态" clearable @change="loadApps">
                <ElOption v-for="o in optionsOf(APPLICATION_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
              </ElSelect>
            </div>
            <ElTable v-loading="appsLoading" :data="apps" size="small" @row-click="openApp">
              <ElTableColumn label="伙伴" min-width="160">
                <template #default="{ row }">{{ row.partner_name || `#${row.partner_id ?? '—'}` }}</template>
              </ElTableColumn>
              <ElTableColumn label="申请类目" min-width="180">
                <template #default="{ row }">{{ (row.category_ids ?? []).map(catName).join('、') || '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="商品类型" min-width="160">
                <template #default="{ row }">{{ (row.product_types ?? []).map((t: string) => labelOf(PRODUCT_TYPES, t)).join('、') || '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="100">
                <template #default="{ row }">
                  <SellerStatusTag :map="APPLICATION_STATUS" :value="row.status" />
                </template>
              </ElTableColumn>
              <ElTableColumn label="提交时间" width="150">
                <template #default="{ row }">{{ formatDateTime(row.submitted_at) }}</template>
              </ElTableColumn>
            </ElTable>
          </template>
        </ElTabPane>

        <ElTabPane label="白名单" name="whitelist">
          <SellerFeatureOff v-if="wlOff.off" :feature="wlOff.feature ? featureName(wlOff.feature) : '上架白名单'" :not-ready="wlOff.notReady" @retry="loadWhitelist" />
          <template v-else>
            <div class="ms-toolbar">
              <span class="ms-toolbar__grow" />
              <ElButton :icon="Plus" type="primary" size="small" @click="addVisible = true">加入白名单</ElButton>
            </div>
            <ElTable v-loading="wlLoading" :data="whitelist" size="small">
              <ElTableColumn label="伙伴" min-width="160">
                <template #default="{ row }">{{ row.partner_name || `#${row.partner_id}` }}</template>
              </ElTableColumn>
              <ElTableColumn label="授权类目" min-width="200">
                <template #default="{ row }">{{ (row.category_ids ?? []).map(catName).join('、') || '全部' }}</template>
              </ElTableColumn>
              <ElTableColumn label="商品类型" min-width="160">
                <template #default="{ row }">
                  <ElTag v-for="t in row.product_types ?? []" :key="t" size="small" effect="plain" class="mapp-tag">{{ labelOf(PRODUCT_TYPES, t) }}</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn prop="note" label="备注" min-width="140" />
              <ElTableColumn label="加入时间" width="150">
                <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="" width="80">
                <template #default="{ row }">
                  <ElButton link type="danger" @click="remove(row)">移出</ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
          </template>
        </ElTabPane>
      </ElTabs>
    </div>

    <ElDrawer :model-value="!!detail" size="560px" title="上架申请" @close="detail = null">
      <template v-if="detail">
        <dl class="pp-kv">
          <div>
            <dt>伙伴</dt>
            <dd>{{ detail.partner_name || `#${detail.partner_id ?? '—'}` }}</dd>
          </div>
          <div>
            <dt>状态</dt>
            <dd><SellerStatusTag :map="APPLICATION_STATUS" :value="detail.status" /></dd>
          </div>
          <div>
            <dt>商品类型</dt>
            <dd>{{ (detail.product_types ?? []).map((t) => labelOf(PRODUCT_TYPES, t)).join('、') || '—' }}</dd>
          </div>
        </dl>
        <div class="ms-section-title">介绍</div>
        <p class="mapp-text">{{ detail.intro || '—' }}</p>
        <div class="ms-section-title">案例</div>
        <ul v-if="detail.cases?.length" class="mapp-cases">
          <li v-for="(c, i) in detail.cases" :key="i">{{ c.title ?? c.name ?? JSON.stringify(c) }}</li>
        </ul>
        <p v-else class="ms-sub">未提供</p>
        <template v-if="detail.gates?.length">
          <div class="ms-section-title">闸门自检</div>
          <div v-for="g in detail.gates" :key="g.key" class="mapp-gate">
            <ElTag size="small" :type="g.passed ? 'success' : 'danger'">{{ g.passed ? '满足' : '不满足' }}</ElTag>
            {{ g.label || g.key }} <span class="ms-sub">{{ g.detail }}</span>
          </div>
        </template>
        <template v-if="detail.status === 'SUBMITTED'">
          <div class="ms-section-title">授权类目（通过时写入主营类目白名单）</div>
          <ElSelect v-model="approveCats" multiple filterable placeholder="选择后台类目" style="width: 100%">
            <ElOption v-for="c in cats" :key="c.id" :value="c.id" :label="c.name" />
          </ElSelect>
          <div class="pp-actions">
            <ElButton type="primary" @click="approve">通过并加入白名单</ElButton>
            <ElButton type="danger" plain @click="reject">驳回</ElButton>
          </div>
        </template>
        <p v-if="detail.reject_reason" class="ms-sub">驳回原因：{{ detail.reject_reason }}</p>
      </template>
    </ElDrawer>

    <ElDialog v-model="addVisible" title="加入上架白名单" width="520px">
      <ElForm label-width="96px">
        <ElFormItem label="伙伴 ID" required>
          <ElInputNumber v-model="addForm.partner_id" :min="1" :controls="false" />
        </ElFormItem>
        <ElFormItem label="授权类目">
          <ElSelect v-model="addForm.category_ids" multiple filterable placeholder="不选 = 全部类目" style="width: 100%">
            <ElOption v-for="c in cats" :key="c.id" :value="c.id" :label="c.name" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="商品类型">
          <ElSelect v-model="addForm.product_types" multiple style="width: 100%">
            <ElOption v-for="t in SOFT_TYPES" :key="t" :value="t" :label="labelOf(PRODUCT_TYPES, t)" />
          </ElSelect>
          <div class="ms-sub">一期只开软件类（系统、模板、AI 小工具、同伙伴组合）；服务受「服务商品」开关控制。</div>
        </ElFormItem>
        <ElFormItem label="备注">
          <ElInput v-model="addForm.note" maxlength="255" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="addVisible = false">取消</ElButton>
        <ElButton type="primary" @click="submitAdd">加入</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.mapp-tag {
  margin-right: 4px;
}

.mapp-text {
  margin: 0;
  white-space: pre-wrap;
  line-height: 1.6;
}

.mapp-cases {
  margin: 0;
  padding-left: 18px;
}

.mapp-gate {
  margin-bottom: 4px;
}

:deep(.el-table__row) {
  cursor: pointer;
}
</style>
