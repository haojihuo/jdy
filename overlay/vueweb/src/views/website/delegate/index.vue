<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElDrawer,
  ElEmpty,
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
  ElTable,
  ElTableColumn,
  ElTabPane,
  ElTabs,
  ElTag
} from 'element-plus';
import {
  type AccessLog,
  type Candidate,
  type DelegateGrant,
  type GrantList,
  type PublishRequest,
  STATUS_TEXT,
  approvePublish,
  createGrant,
  createPlatformGrant,
  delegateErrorText,
  fetchCandidates,
  fetchGrantLogs,
  fetchGrants,
  fetchPublishRequests,
  rejectPublish,
  renewGrant,
  revokeGrant,
  toDelegateError,
  updateGrant
} from '@/service/api/site-delegate';

/**
 * Q3 企业端「官网 → 代建授权」（routeKey website_delegate；契约 product/29 J5）。
 * 把官网编辑权限授给买过「官网建设」服务的服务商：只管官网（website:*），最长 30 天，随时撤销立即失效；
 * 服务商点发布 → 这里「确认发布」；每一次代建请求都留访问记录。授权 / 续期 / 改设置只有企业超管能做，撤销管理员都能做。
 */
defineOptions({ name: 'WebsiteDelegate' });

/** 应用市场「官网建设」前台类目（Q1 种子 front.website.build） */
const MARKET_LINK = '/app-market/search?cat=front.website.build';

const router = useRouter();

function goMarket(): void {
  createOpen.value = false;
  router.push(MARKET_LINK).catch(() => undefined);
}

const tab = ref<'grants' | 'requests'>('grants');
const loading = ref(false);
const disabled = ref(false);
const list = ref<GrantList | null>(null);
const requests = ref<PublishRequest[]>([]);
const reqStatus = ref<'pending' | 'all'>('pending');

const pendingCount = computed(() => (list.value?.items || []).reduce((n, g) => n + (g.pending_publish || 0), 0));

async function load(): Promise<void> {
  loading.value = true;
  try {
    list.value = await fetchGrants();
    disabled.value = !list.value.enabled;
    await loadRequests();
  } catch (e) {
    const err = toDelegateError(e);
    if (err.code === 'SITE_DELEGATE_DISABLED' || err.status === 404) disabled.value = true;
    else ElMessage.error(delegateErrorText(err));
  } finally {
    loading.value = false;
  }
}

async function loadRequests(): Promise<void> {
  requests.value = (await fetchPublishRequests(reqStatus.value)).items;
}

// ------------------------------------------------------------------ 新建授权
const createOpen = ref(false);
const candidates = ref<Candidate[]>([]);
const form = reactive({ work_order_no: '', days: 14, allow_direct_publish: false, note: '' });
const saving = ref(false);

async function openCreate(): Promise<void> {
  try {
    candidates.value = (await fetchCandidates()).items;
  } catch (e) {
    ElMessage.error(delegateErrorText(e));
    return;
  }
  const free = candidates.value.find((c) => !c.active_grant_no);
  Object.assign(form, { work_order_no: free?.wo_no || '', days: list.value?.default_days || 14, allow_direct_publish: false, note: '' });
  createOpen.value = true;
}

async function submitCreate(): Promise<void> {
  if (!form.work_order_no) {
    ElMessage.warning('请选择服务单');
    return;
  }
  saving.value = true;
  try {
    await createGrant({ ...form });
    ElMessage.success('已授权，服务商可以在伙伴中心「官网代建」里开始编辑');
    createOpen.value = false;
    await load();
  } catch (e) {
    ElMessage.error(delegateErrorText(e));
  } finally {
    saving.value = false;
  }
}

// ------------------------------------------------------------------ 授权平台协助（FD7，Q3.md §5.3：S5 代客调整走这里）
const isPlatform = (g: DelegateGrant): boolean => g.grantee_type === 'platform_staff';
const platformActive = computed(() => (list.value?.items || []).some((g) => isPlatform(g) && g.effective_status === 'active'));

async function grantPlatform(): Promise<void> {
  const max = list.value?.max_days || 30;
  try {
    const { value } = await ElMessageBox.prompt(
      `授权平台客服协助调整官网草稿（不会直接发布，不能新接表单数据来源；每次查看 / 修改都留访问记录，随时可撤销）。授权多少天（1–${max}）？`,
      '授权平台协助',
      { inputValue: '3', inputPattern: /^\d{1,2}$/, confirmButtonText: '授权' }
    );
    const days = Number(value);
    if (days < 1 || days > max) {
      ElMessage.warning(`天数 1–${max}`);
      return;
    }
    await createPlatformGrant({ days });
    ElMessage.success('已授权平台协助');
    await load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') ElMessage.error(delegateErrorText(e));
  }
}

// ------------------------------------------------------------------ 续期 / 设置 / 撤销
async function renew(g: DelegateGrant): Promise<void> {
  const max = list.value?.max_days || 30;
  try {
    const { value } = await ElMessageBox.prompt(`从现在起再授权多少天（1–${max}）？`, '续期', { inputValue: String(Math.min(14, max)), inputPattern: /^\d{1,2}$/ });
    const days = Number(value);
    if (days < 1 || days > max) {
      ElMessage.warning(`天数 1–${max}`);
      return;
    }
    await renewGrant(g.grant_no, days);
    ElMessage.success('已续期');
    await load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') ElMessage.error(delegateErrorText(e));
  }
}

async function toggleDirect(g: DelegateGrant, v: boolean): Promise<void> {
  try {
    await updateGrant(g.grant_no, { allow_direct_publish: v });
    g.allow_direct_publish = v;
    ElMessage.success(v ? '服务商可以直接发布上线' : '服务商发布需要你确认');
  } catch (e) {
    ElMessage.error(delegateErrorText(e));
  }
}

async function revoke(g: DelegateGrant): Promise<void> {
  try {
    const who = isPlatform(g) ? '平台客服' : g.partner_name || '服务商';
    const { value } = await ElMessageBox.prompt(`撤销后「${who}」立即不能再编辑官网，没处理的发布申请作废。可填原因（选填）：`, '撤销代建授权', {
      confirmButtonText: '撤销',
      confirmButtonClass: 'el-button--danger',
      inputValue: ''
    });
    await revokeGrant(g.grant_no, value || '');
    ElMessage.success('已撤销');
    await load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') ElMessage.error(delegateErrorText(e));
  }
}

// ------------------------------------------------------------------ 访问记录
const logOpen = ref(false);
const logGrant = ref<DelegateGrant | null>(null);
const logs = ref<AccessLog[]>([]);
const logTotal = ref(0);
const logPage = ref(1);

async function openLogs(g: DelegateGrant, page = 1): Promise<void> {
  logGrant.value = g;
  logPage.value = page;
  logOpen.value = true;
  try {
    const r = await fetchGrantLogs(g.grant_no, page, 20);
    logs.value = r.items;
    logTotal.value = r.total;
  } catch (e) {
    ElMessage.error(delegateErrorText(e));
  }
}

// ------------------------------------------------------------------ 确认发布
async function approve(r: PublishRequest): Promise<void> {
  try {
    await ElMessageBox.confirm(
      r.changed_since_request ? '服务商提交申请之后又改过草稿，发布的是「当前草稿」。确定发布上线？' : '确定把当前草稿发布上线？发布后可在「发布与版本」里回滚。',
      '确认发布',
      { type: r.changed_since_request ? 'warning' : 'info', confirmButtonText: '发布上线' }
    );
    await approvePublish(r.request_no, Boolean(r.changed_since_request));
    ElMessage.success('已发布上线');
    await load();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    const err = toDelegateError(e);
    if (err.code === 'SITE_DELEGATE_DRAFT_CHANGED') {
      r.changed_since_request = true;
      await approve(r);
      return;
    }
    ElMessage.error(delegateErrorText(err));
  }
}

async function reject(r: PublishRequest): Promise<void> {
  try {
    const { value } = await ElMessageBox.prompt('驳回原因（服务商能看到）：', '驳回发布申请', { inputPattern: /\S/, inputErrorMessage: '请填写原因' });
    await rejectPublish(r.request_no, value);
    ElMessage.success('已驳回');
    await load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') ElMessage.error(delegateErrorText(e));
  }
}

function statusType(s: string): 'success' | 'info' | 'warning' | 'danger' {
  if (s === 'active' || s === 'approved') return 'success';
  if (s === 'pending') return 'warning';
  if (s === 'revoked' || s === 'rejected' || s === 'failed') return 'danger';
  return 'info';
}

function fmt(t: string | null | undefined): string {
  return t ? t.replace('T', ' ').slice(0, 16) : '—';
}

onMounted(load);
</script>

<template>
  <div class="site-delegate p-16px">
    <ElCard shadow="never">
      <template #header>
        <div class="flex items-center gap-12px">
          <b>代建授权</b>
          <span class="text-12px text-gray-500">把官网交给服务商代建：只能改官网，不能看表单数据；随时撤销立即失效</span>
          <span class="flex-1" />
          <ElButton @click="load">刷新</ElButton>
          <ElButton v-if="!disabled" :disabled="!list?.can_grant || platformActive" @click="grantPlatform">授权平台协助</ElButton>
          <ElButton v-if="!disabled" type="primary" :disabled="!list?.can_grant" @click="openCreate">授权服务商</ElButton>
        </div>
      </template>

      <ElAlert v-if="disabled" type="info" :closable="false" title="官网代建暂未开放" />
      <template v-else>
        <ElAlert
          v-if="list && !list.can_grant"
          class="mb-12px"
          type="info"
          :closable="false"
          title="只有企业超级管理员能新建、续期授权和修改设置；管理员可以撤销授权、确认发布。"
        />
        <ElTabs v-model="tab">
          <ElTabPane label="授权" name="grants">
            <ElTable v-loading="loading" :data="list?.items || []" border>
              <ElTableColumn label="服务商" min-width="160">
                <template #default="{ row }">
                  <template v-if="isPlatform(row)">
                    <div>平台客服 <ElTag size="small" type="warning" effect="plain">平台协助</ElTag></div>
                    <div class="text-12px text-gray-500">只改草稿、不发布；需平台员工二次验证</div>
                  </template>
                  <template v-else>
                    <div>{{ row.partner_name || `服务商 #${row.partner_subject_id}` }}</div>
                    <div class="text-12px text-gray-500">服务单 {{ row.work_order_no }} {{ row.work_order_title || '' }}</div>
                  </template>
                </template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="100">
                <template #default="{ row }">
                  <ElTag :type="statusType(row.effective_status)">{{ STATUS_TEXT[row.effective_status] || row.effective_status }}</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="有效期至" width="150">
                <template #default="{ row }">{{ fmt(row.expires_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="直接发布" width="100">
                <template #default="{ row }">
                  <ElSwitch
                    :model-value="row.allow_direct_publish"
                    v-if="!isPlatform(row)"
                    :disabled="!list?.can_grant || row.effective_status !== 'active'"
                    @change="(v: string | number | boolean) => toggleDirect(row, Boolean(v))"
                  />
                </template>
              </ElTableColumn>
              <ElTableColumn label="最近使用" width="150">
                <template #default="{ row }">{{ fmt(row.last_used_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="备注" min-width="120" prop="note" show-overflow-tooltip />
              <ElTableColumn label="操作" width="230" fixed="right">
                <template #default="{ row }">
                  <ElButton link type="primary" @click="openLogs(row)">访问记录</ElButton>
                  <template v-if="row.effective_status === 'active'">
                    <ElButton link type="primary" :disabled="!list?.can_grant" @click="renew(row)">续期</ElButton>
                    <ElButton link type="danger" @click="revoke(row)">撤销</ElButton>
                  </template>
                </template>
              </ElTableColumn>
              <template #empty>
                <ElEmpty description="还没有授权过服务商">
                  <ElButton link type="primary" @click="goMarket">去应用市场找官网建设服务商</ElButton>
                </ElEmpty>
              </template>
            </ElTable>
          </ElTabPane>

          <ElTabPane :label="pendingCount ? `确认发布（${pendingCount}）` : '确认发布'" name="requests">
            <div class="mb-12px flex items-center gap-8px">
              <ElSelect v-model="reqStatus" style="width: 140px" @change="loadRequests">
                <ElOption label="待确认" value="pending" />
                <ElOption label="全部" value="all" />
              </ElSelect>
            </div>
            <ElTable :data="requests" border>
              <ElTableColumn label="服务商" min-width="140">
                <template #default="{ row }">{{ row.partner_name || '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="说明" min-width="160" prop="note" show-overflow-tooltip />
              <ElTableColumn label="提交时间" width="150">
                <template #default="{ row }">{{ fmt(row.created_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="150">
                <template #default="{ row }">
                  <ElTag :type="statusType(row.status)">{{ STATUS_TEXT[row.status] || row.status }}</ElTag>
                  <ElTag v-if="row.status === 'pending' && row.changed_since_request" class="ml-4px" type="warning" effect="plain">之后改过</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="操作" width="170" fixed="right">
                <template #default="{ row }">
                  <template v-if="row.status === 'pending'">
                    <ElButton link type="primary" :disabled="row.grant_effective === false" @click="approve(row)">发布上线</ElButton>
                    <ElButton link type="danger" @click="reject(row)">驳回</ElButton>
                  </template>
                  <span v-else class="text-12px text-gray-500">{{ row.reason || '' }}</span>
                </template>
              </ElTableColumn>
            </ElTable>
            <p class="mt-8px text-12px text-gray-500">发布前可以先在「页面编辑」里预览当前草稿。</p>
          </ElTabPane>
        </ElTabs>
      </template>
    </ElCard>

    <ElDialog v-model="createOpen" title="授权服务商代建官网" width="520px">
      <ElAlert
        class="mb-12px"
        type="info"
        :closable="false"
        title="服务商只能编辑官网（页面、区块、风格、图片），不能看表单数据、不能改官网访问地址、不能撤回官网；数据来源只能用你在「内容」里选好的。"
      />
      <ElForm label-width="96px">
        <ElFormItem label="服务单">
          <ElSelect v-model="form.work_order_no" placeholder="选择本企业买过的官网建设服务" style="width: 100%">
            <ElOption
              v-for="c in candidates"
              :key="c.wo_no"
              :value="c.wo_no"
              :disabled="Boolean(c.active_grant_no)"
              :label="`${c.title}（${c.wo_no}）${c.active_grant_no ? ' · 已授权' : ''}`"
            />
          </ElSelect>
          <div v-if="!candidates.length" class="text-12px text-gray-500">
            没有可授权的服务单，
            <ElButton link type="primary" @click="goMarket">去应用市场购买官网建设服务</ElButton>
          </div>
        </ElFormItem>
        <ElFormItem label="授权天数">
          <ElInputNumber v-model="form.days" :min="1" :max="list?.max_days || 30" />
          <span class="ml-8px text-12px text-gray-500">最长 {{ list?.max_days || 30 }} 天，可续期</span>
        </ElFormItem>
        <ElFormItem label="直接发布">
          <ElSwitch v-model="form.allow_direct_publish" />
          <span class="ml-8px text-12px text-gray-500">关闭时服务商点发布需要你确认（推荐）</span>
        </ElFormItem>
        <ElFormItem label="备注">
          <ElInput v-model="form.note" maxlength="200" show-word-limit placeholder="例如：首页改版、新增案例栏目" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="createOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submitCreate">授权</ElButton>
      </template>
    </ElDialog>

    <ElDrawer v-model="logOpen" :title="`访问记录 · ${logGrant?.partner_name || ''}`" size="640px">
      <ElTable :data="logs" border size="small">
        <ElTableColumn label="时间" width="150">
          <template #default="{ row }">{{ fmt(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="员工" width="80" prop="user_id" />
        <ElTableColumn label="操作" min-width="200">
          <template #default="{ row }">{{ row.method }} {{ row.path }}</template>
        </ElTableColumn>
        <ElTableColumn label="结果" width="110">
          <template #default="{ row }">
            <ElTag :type="row.status < 400 ? 'success' : 'danger'" size="small">{{ row.status }}</ElTag>
          </template>
        </ElTableColumn>
      </ElTable>
      <ElPagination
        class="mt-12px"
        layout="prev, pager, next, total"
        :total="logTotal"
        :page-size="20"
        :current-page="logPage"
        @current-change="(p: number) => logGrant && openLogs(logGrant, p)"
      />
    </ElDrawer>
  </div>
</template>
