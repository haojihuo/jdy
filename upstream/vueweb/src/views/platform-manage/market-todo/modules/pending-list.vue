<script setup lang="ts">
import { computed, onActivated, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElEmpty, ElMessage, ElMessageBox, ElSkeleton } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { resolveSellerError } from '@/components/market-seller';
import { countText, decisionToast, governError, leftText, permText, refreshTodoSummary, requestActionName } from '@/components/market-govern';
import { grantedMenuKeys } from '@/components/market-govern/market-nav-state';
import { DUAL_ACTION_NAMES, fetchDualReviews } from '@/service/api/market-admin';
import { REFUND_SWITCH_NAMES } from '@/service/api/market-refund';
import { executeProductDelete, fetchProductRequests, withdrawProductRequest } from '@/service/api/market-govern';
import type { ProductRequest } from '@/service/api/market-govern';
import { fetchAdminReviewQueue } from '@/service/api/partner-core';
import { useAuthStore } from '@/store/modules/auth';
import DecideDialog from './decide-dialog.vue';
import type { DecideTarget } from './decide-dialog.vue';
import RequestBody from './request-body.vue';
import TodoCard from './todo-card.vue';
import { dualFilter, partnerActionName, settle } from './todo-sources';

/**
 * 待审批：四个来源合在一页，各读各的，一处读不到不影响别处。
 *   商品处理单（能批的 + 我发起还没批的）、到期待删除、其他市场审批、冻结 / 停用伙伴
 * 没有权限（403）或后端还没有的那一栏直接不显示。
 */
defineOptions({ name: 'MarketTodoPending' });

const authStore = useAuthStore();
const me = computed(() => Number(authStore.userInfo.userId || 0));

const loading = ref(false);
const loaded = ref(false);
const failed = ref<string[]>([]);
const allDenied = ref(false);
/** 商品处理单没权限看：写清缺哪个，别让人以为没有单 */
const noPerm = ref('');
const requests = ref<ProductRequest[]>([]);
const more = ref(0);
const dues = ref<ProductRequest[]>([]);
const duals = ref<Record<string, any>[]>([]);
const partners = ref<Record<string, any>[]>([]);

const mine = (r: Record<string, any>) => (typeof r.mine === 'boolean' ? r.mine : Boolean(me.value) && Number(r.requested_by ?? r.initiator_id) === me.value);

let seq = 0;
async function load() {
  const n = ++seq;
  loading.value = true;
  const has = (k: string) => grantedMenuKeys.value.has(k);
  const goods = has('platform-manage_market-products');
  const filter = dualFilter(grantedMenuKeys.value);
  const r = await settle({
    todo: goods ? () => fetchProductRequests('todo', 1, 50) : null,
    mine: goods ? () => fetchProductRequests('mine', 1, 50) : null,
    due: goods ? () => fetchProductRequests('due_delete', 1, 50) : null,
    dual: filter ? () => fetchDualReviews({ status: 'PENDING', per_page: 100, ...filter }) : null,
    partner: has('platform-manage_partner-list') ? () => fetchAdminReviewQueue() : null,
  });
  if (n !== seq) return; // 又刷新了一次，旧结果不要
  const own = (r.ok.mine?.items ?? []).filter((x: ProductRequest) => x.status === 'PENDING');
  const todo: ProductRequest[] = r.ok.todo?.items ?? [];
  requests.value = [...todo, ...own.filter((x: ProductRequest) => !todo.some((t) => t.id === x.id)).map((x: ProductRequest) => ({ ...x, mine: true }))];
  more.value = Math.max(0, Number(r.ok.todo?.total ?? 0) - todo.length);
  dues.value = r.ok.due?.items ?? [];
  duals.value = (r.ok.dual?.items ?? []).filter((x: any) => !/^(PRODUCT_|JOINT_)/.test(String(x.kind ?? x.action)));
  partners.value = (r.ok.partner?.items ?? []).filter((x: any) => partnerActionName(x));
  const names: Record<string, string> = { todo: '商品处理单', mine: '我发起的单', due: '到期待删除', dual: '其他审批', partner: '伙伴冻结停用' };
  failed.value = r.failed.map((k) => names[k]);
  allDenied.value = r.denied.length > 0 && !Object.keys(r.ok).length && !r.failed.length;
  noPerm.value = 'todo' in r.perms ? permText(r.perms.todo) : '';
  loading.value = false;
  loaded.value = true;
}
onMounted(load);
onActivated(() => {
  if (loaded.value) load();
});

const empty = computed(() => !requests.value.length && !dues.value.length && !duals.value.length && !partners.value.length);

// ---------------- 批准 / 驳回 ----------------
const target = ref<DecideTarget | null>(null);
const kind = ref<'approve' | 'reject'>('approve');
function decide(k: 'approve' | 'reject', t: DecideTarget) {
  kind.value = k;
  target.value = t;
}
const requestTitle = (r: ProductRequest) => `申请${requestActionName(r.action)}：${r.title || `商品 ${r.product_id ?? ''}`}`;
const requestTarget = (r: ProductRequest): DecideTarget => ({ source: 'request', id: r.id, title: requestTitle(r), name: r.title ?? '', diff: r.diff, notified: true });
const who = (r: Record<string, any>) => (mine(r) ? '您' : String(r.requested_by_name ?? r.initiator_name ?? (r.requested_by || r.initiator_id ? `编号 ${r.requested_by ?? r.initiator_id}` : '系统')));

function requestSub(r: ProductRequest) {
  return [r.owner_name, r.installs === null || r.installs === undefined ? '' : `${countText(r.installs, '家')}企业在用`, `发起人：${who(r)}`, formatDateTime(r.created_at)].filter(Boolean).join('，');
}

function afterDecide() {
  target.value = null;
  load();
}

const busy = ref(0);
async function withdraw(r: ProductRequest) {
  try {
    await ElMessageBox.confirm(`撤回后不再执行，需要的话可以重新发起。${r.urgent ? '紧急暂停也会一起解除。' : ''}`, `撤回「${requestTitle(r)}」`, { type: 'warning', confirmButtonText: '撤回', cancelButtonText: '取消' });
  } catch {
    return;
  }
  if (busy.value) return;
  busy.value = r.id;
  try {
    await withdrawProductRequest(r.id);
    ElMessage.success(decisionToast('withdraw', r.title ?? '', false));
    refreshTodoSummary();
  } catch (e) {
    governError(e, '撤回失败');
  } finally {
    busy.value = 0;
    load();
  }
}

async function executeDelete(r: ProductRequest) {
  try {
    await ElMessageBox.confirm('申诉时间已过，伙伴没有申诉或申诉不成立。删除后市场里不再出现，订单和授权记录保留，移除后还可以找回。', `删除「${r.title}」`, {
      type: 'warning',
      confirmButtonText: '执行删除',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  if (busy.value) return;
  busy.value = r.id;
  try {
    await executeProductDelete(r.id);
    ElMessage.success(`已删除：${r.title}。需要的话可以在「商品管理」里找回`);
    refreshTodoSummary();
  } catch (e) {
    if (resolveSellerError(e)?.code === 'DUAL_REVIEW_REQUIRED') ElMessage.error('这张单是你发起的，请另一位平台人员来执行');
    else governError(e, '删除失败');
  } finally {
    busy.value = 0;
    load();
  }
}

function dualSub(r: Record<string, any>) {
  const p = (r.payload ?? {}) as Record<string, any>;
  const parts = [
    p.company_id && `企业 ${p.company_id}`,
    (p.product_title ?? r.product_title) || (p.product_id && `商品 ${p.product_id}`),
    p.order_no && `订单 ${p.order_no}`,
    p.version_id && `版本 ${p.version_id}`,
    r.kind === 'REFUND_SPECIAL' && `退 ${formatCents(p.amount_cents)}，${p.mode === 'MONEY_ONLY' ? '只退钱，应用留给客户' : '退钱并收回应用'}`,
    r.kind === 'REFUND_SWITCH' && `${p.to ? '打开' : '关闭'}「${REFUND_SWITCH_NAMES[String(p.category)] ?? p.category}」`,
  ].filter(Boolean);
  return [...(parts.length ? parts : [`编号 ${r.target_id ?? r.id}`]), `发起人：${who(r)}`, formatDateTime(r.created_at)].filter(Boolean).join('，');
}
</script>

<template>
  <div class="tdp">
    <div class="tdp__bar">
      <ElButton :icon="Refresh" size="small" :loading="loading && loaded" @click="load">刷新</ElButton>
    </div>
    <ElAlert v-if="failed.length" type="error" :closable="false" show-icon :title="`${failed.join('、')}没读到，可能有漏掉的`">
      <ElButton size="small" :loading="loading" @click="load">再读一次</ElButton>
    </ElAlert>

    <ElSkeleton v-if="!loaded" :rows="5" animated />
    <ElEmpty v-else-if="allDenied" :description="noPerm || '你没有审批权限，请平台超级管理员在『员工与角色』里加上'" />
    <ElAlert v-else-if="noPerm" type="info" :closable="false" show-icon :title="noPerm" />
    <ElEmpty v-else-if="empty && !failed.length" description="待审批的都处理完了" />

    <section v-if="requests.length" aria-label="商品处理单">
      <TodoCard
        v-for="r in requests"
        :key="r.id"
        :title="requestTitle(r)"
        :sub="requestSub(r)"
        :tags="r.urgent ? [{ label: '紧急', type: 'danger' }] : []"
      >
        <RequestBody :row="r" show-left />
        <template #actions>
          <template v-if="mine(r)">
            <span class="tdp__wait">等待另一位平台人员审批</span>
            <ElButton size="small" :loading="busy === r.id" @click="withdraw(r)">撤回</ElButton>
          </template>
          <span v-else-if="r.can_approve === false" class="tdp__wait">{{ r.why_not || '你不能批这张单，请换一位同事' }}</span>
          <template v-else>
            <ElButton size="small" type="primary" @click="decide('approve', requestTarget(r))">批准</ElButton>
            <ElButton size="small" @click="decide('reject', requestTarget(r))">驳回</ElButton>
          </template>
        </template>
      </TodoCard>
      <p v-if="more" class="tdp__more">还有 {{ more }} 张，处理完上面的再刷新就会显示。</p>
    </section>

    <section v-if="dues.length">
      <h4 class="tdp__h">到期待删除</h4>
      <TodoCard v-for="r in dues" :key="r.id" :title="`到期待删除：${r.title}`" :sub="requestSub(r)" :tags="[{ label: '移除后可以找回' }]">
        <RequestBody :row="r" />
        <template #actions>
          <span v-if="mine(r) || r.due_delete?.can_execute === false" class="tdp__wait">{{ r.due_delete?.why_not || '这张单是您发起的，等另一位平台人员来执行' }}</span>
          <ElButton v-else size="small" type="danger" plain :loading="busy === r.id" @click="executeDelete(r)">执行删除</ElButton>
        </template>
      </TodoCard>
    </section>

    <section v-if="duals.length">
      <h4 class="tdp__h">其他审批</h4>
      <TodoCard v-for="r in duals" :key="r.id" :title="DUAL_ACTION_NAMES[String(r.kind)] ?? String(r.kind)" :sub="dualSub(r)">
        <p>原因：{{ r.reason || '没有写' }}</p>
        <template #actions>
          <span v-if="mine(r)" class="tdp__wait">等待另一位平台人员审批</span>
          <template v-else>
            <ElButton size="small" type="primary" @click="decide('approve', { source: 'dual', id: r.id, title: DUAL_ACTION_NAMES[String(r.kind)] ?? r.kind, name: DUAL_ACTION_NAMES[String(r.kind)] ?? r.kind })">批准</ElButton>
            <ElButton size="small" @click="decide('reject', { source: 'dual', id: r.id, title: DUAL_ACTION_NAMES[String(r.kind)] ?? r.kind, name: DUAL_ACTION_NAMES[String(r.kind)] ?? r.kind })">驳回</ElButton>
          </template>
        </template>
      </TodoCard>
    </section>

    <section v-if="partners.length">
      <h4 class="tdp__h">冻结、停用伙伴</h4>
      <TodoCard
        v-for="r in partners"
        :key="r.id"
        :title="`${partnerActionName(r)}：${r.subject_name ?? r.company_name ?? `伙伴身份 ${r.membership_id ?? r.target_id ?? ''}`}`"
        :sub="`发起人：${who(r)}，${formatDateTime(r.created_at)}${leftText(r.expires_at) ? `，${leftText(r.expires_at)}` : ''}`"
      >
        <p>原因：{{ r.reason || '没有写' }}</p>
        <p>批准后，这个伙伴的商品全部停止销售；已经买了的企业不受影响。</p>
        <template #actions>
          <span v-if="mine(r)" class="tdp__wait">等待另一位平台人员审批</span>
          <template v-else>
            <ElButton size="small" type="primary" @click="decide('approve', { source: 'partner', id: r.id, title: partnerActionName(r), name: partnerActionName(r) })">批准</ElButton>
            <ElButton size="small" @click="decide('reject', { source: 'partner', id: r.id, title: partnerActionName(r), name: partnerActionName(r) })">驳回</ElButton>
          </template>
        </template>
      </TodoCard>
    </section>

    <DecideDialog :target="target" :kind="kind" @close="target = null" @done="afterDecide" />
  </div>
</template>

<style scoped lang="scss">
.tdp {
  display: flex;
  flex-direction: column;
  gap: 12px;

  section {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  &__bar {
    display: flex;
    justify-content: flex-end;
  }

  &__h {
    margin: 8px 0 0;
    font-size: 14px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  &__wait {
    color: var(--el-color-warning-dark-2);
  }

  &__more {
    margin: 0;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }
}
</style>
