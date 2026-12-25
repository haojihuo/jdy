<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElDropdown, ElDropdownItem, ElDropdownMenu, ElEmpty, ElInput, ElMessage, ElMessageBox, ElOption, ElPagination, ElSelect, ElTag } from 'element-plus';
import {
  type AdminDomain,
  type AdminDomainPage,
  cdnErrorMessage,
  fetchAdminDomains,
  isCancelled,
  recheckDomain,
  resumeDomain,
  reviewDomain,
  submitWhitelist,
  suspendDomain,
  unbindDomain,
} from '@/service/api/site-domain-admin';
import { DOMAIN_STATUS_OPTIONS, formatBytes, formatTime, icpReviewMeta, statusMeta } from './site-domain-view';

/** 平台「CDN 与域名 → 域名管理」：确认备案、停用 / 恢复、重查、代为解绑。会影响客户的操作都要确认并说清后果 */
defineOptions({ name: 'SiteDomainTable' });

const emit = defineEmits<{ (e: 'events', d: AdminDomain): void }>();

const loading = ref(false);
const error = ref('');
const data = ref<AdminDomainPage | null>(null);
const query = reactive({ page: 1, per_page: 20, q: '', status: '', icp_review: '', company: '' });
const busy = ref(0);

async function load(page = query.page): Promise<void> {
  query.page = page;
  loading.value = true;
  error.value = '';
  try {
    data.value = await fetchAdminDomains({ page, per_page: query.per_page, q: query.q.trim(), status: query.status, icp_review: query.icp_review, company_id: Number(query.company) || undefined });
  } catch (e) {
    error.value = cdnErrorMessage(e, '域名列表加载失败');
  } finally {
    loading.value = false;
  }
}

function quick(status: string, icp = ''): void {
  query.status = status;
  query.icp_review = icp;
  load(1);
}

async function run(d: AdminDomain, fn: () => Promise<unknown>, done: string): Promise<void> {
  busy.value = d.id;
  try {
    await fn();
    ElMessage.success(done);
    await load();
  } catch (e) {
    if (!isCancelled(e)) ElMessage.error(cdnErrorMessage(e));
  } finally {
    busy.value = 0;
  }
}

async function ask(title: string, text: string, label: string, required: string): Promise<string | null> {
  const r = await ElMessageBox.prompt(text, title, {
    inputType: 'textarea',
    confirmButtonText: label,
    cancelButtonText: '取消',
    inputValidator: (v: string) => (required && !(v && v.trim().length >= 2) ? required : (v || '').length > 200 ? '最多 200 字' : true),
  }).catch(() => null);
  return r ? (r.value || '').trim() : null;
}
const sure = (title: string, text: string, label: string) => ElMessageBox.confirm(text, title, { type: 'warning', confirmButtonText: label, cancelButtonText: '取消' }).then(() => true).catch(() => false);

async function approve(d: AdminDomain): Promise<void> {
  const note = await ask('确认备案', `请先到工信部备案网站（beian.miit.gov.cn）查 ${d.display}，看备案号是不是 ${d.icp}，主体是不是这家企业。确认后系统会接着开通。可以写备注：`, '我查过了，确认', '');
  if (note !== null) await run(d, () => reviewDomain(d.id, true, note), '已确认，系统接着开通');
}
async function reject(d: AdminDomain): Promise<void> {
  const note = await ask('备案不通过', `${d.display} 不会开通。请写原因，客户能看到：`, '不通过', '请写原因，至少 2 个字');
  if (note !== null) await run(d, () => reviewDomain(d.id, false, note), '已标为不通过');
}
async function suspend(d: AdminDomain): Promise<void> {
  const reason = await ask('停用域名', `停用后，访客马上打不开 ${d.display}，直到你恢复它。请写原因，客户能看到：`, '停用', '请写原因，至少 2 个字');
  if (reason !== null) await run(d, () => suspendDomain(d.id, reason), '已停用');
}

async function more(cmd: string, d: AdminDomain): Promise<void> {
  if (cmd === 'events') emit('events', d);
  if (cmd === 'suspend') await suspend(d);
  if (cmd === 'unbind' && (await sure('解绑域名', `会从 CDN 上删掉 ${d.display}，访客马上打不开它。客户想再用要从头重新绑。确定解绑吗？`, '解绑'))) await run(d, () => unbindDomain(d.id), '已开始解绑');
  if (cmd === 'whitelist' && (await sure('提交域名过白', `同一个机房，同一个域名只能提交一次，提交后不能重来。请先确认 ${d.display} 没写错、备案没问题。确定提交吗？`, '提交'))) await run(d, () => submitWhitelist(d.id), '已提交过白');
}

const canSuspend = (d: AdminDomain): boolean => !['suspended', 'removing', 'removed'].includes(d.status);

defineExpose({ load });
onMounted(() => load());
</script>

<template>
  <div v-loading="loading" class="dt">
    <div v-if="data" class="dt-quick">
      <ElButton size="small" :type="query.icp_review === 'pending' ? 'primary' : ''" @click="quick('', 'pending')">等确认备案 {{ data.counts.pending_review }}</ElButton>
      <ElButton size="small" :type="query.status === 'failed' ? 'primary' : ''" @click="quick('failed')">没成功 {{ data.counts.failed }}</ElButton>
      <ElButton size="small" :type="query.status === 'suspended' ? 'primary' : ''" @click="quick('suspended')">已停用 {{ data.counts.suspended }}</ElButton>
      <ElButton size="small" :type="query.status === 'active' ? 'primary' : ''" @click="quick('active')">已生效 {{ data.counts.active }}</ElButton>
      <ElButton size="small" :type="!query.status && !query.icp_review ? 'primary' : ''" @click="quick('')">全部</ElButton>
    </div>
    <div class="dt-filter">
      <ElInput v-model="query.q" placeholder="搜域名" clearable @keyup.enter="load(1)" @clear="load(1)" />
      <ElInput v-model="query.company" placeholder="企业编号" clearable @keyup.enter="load(1)" @clear="load(1)" />
      <ElSelect v-model="query.status" placeholder="全部状态" clearable @change="load(1)"><ElOption v-for="o in DOMAIN_STATUS_OPTIONS" :key="o.value" :value="o.value" :label="o.label" /></ElSelect>
      <ElButton @click="load(1)">查询</ElButton>
    </div>
    <template v-if="error">
      <ElAlert type="error" :title="error" :closable="false" show-icon />
      <ElButton class="mt-3" @click="load()">重试</ElButton>
    </template>
    <ElEmpty v-else-if="data && !data.items.length" :description="query.q || query.status || query.icp_review || query.company ? '没有符合条件的域名' : '还没有企业绑域名'" />
    <div v-for="d in error ? [] : data?.items || []" :key="d.id" class="dt-item">
      <div class="dt-main">
        <div class="dt-name">{{ d.display }}</div>
        <div class="dt-tags">
          <ElTag size="small" :type="statusMeta(d.status).type">{{ d.status_text || statusMeta(d.status).text }}</ElTag>
          <ElTag v-if="d.is_primary" size="small" effect="plain">主域名</ElTag>
          <ElTag v-if="d.dns_warning" size="small" type="danger">失效 {{ d.dns_warning.days }} 天，满 {{ d.dns_warning.unbind_after_days }} 天自动解绑</ElTag>
        </div>
        <div class="dt-sub">{{ d.site_name || d.site_slug || '官网' }} · 企业 #{{ d.company_id }} · {{ formatTime(d.created_at) }} 添加</div>
        <div class="dt-sub">备案号 {{ d.icp || '没填' }} <ElTag size="small" effect="plain" :type="icpReviewMeta(d.icp_review).type">{{ icpReviewMeta(d.icp_review).text }}</ElTag><span v-if="d.icp_review_note">：{{ d.icp_review_note }}</span></div>
        <div class="dt-sub">
          证书 {{ d.cert.expires_at ? `${formatTime(d.cert.expires_at).slice(0, 10)} 到期` : '还没有' }} · 近 30 天流量 {{ formatBytes(d.traffic_30d_bytes) }}
          <template v-if="d.whitelist?.submitted_at"> · {{ formatTime(d.whitelist.submitted_at) }} 提交过白</template>
        </div>
        <div v-if="d.suspend_reason" class="dt-err">停用原因：{{ d.suspend_reason }}</div>
        <div v-if="d.error" class="dt-err">{{ d.error.message }}<template v-if="d.error.detail">；{{ d.error.detail }}</template>（{{ d.error.code }}{{ d.attempts ? `，试了 ${d.attempts} 次` : '' }}）<template v-if="d.next_run_at">，{{ formatTime(d.next_run_at) }} 再试</template></div>
      </div>
      <div class="dt-act">
        <template v-if="d.icp_review === 'pending' && d.status !== 'removing'">
          <ElButton size="small" type="primary" :loading="busy === d.id" @click="approve(d)">确认备案</ElButton>
          <ElButton size="small" :disabled="busy === d.id" @click="reject(d)">不通过</ElButton>
        </template>
        <ElButton v-if="d.status === 'suspended'" size="small" type="primary" :loading="busy === d.id" @click="run(d, () => resumeDomain(d.id), '已恢复')">恢复</ElButton>
        <ElButton v-else-if="d.status !== 'removing'" size="small" :loading="busy === d.id" @click="run(d, () => recheckDomain(d.id), '已重新检查')">重查</ElButton>
        <ElDropdown trigger="click" @command="(c: string) => more(c, d)">
          <ElButton size="small">更多</ElButton>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem command="events">看操作记录</ElDropdownItem>
              <ElDropdownItem v-if="canSuspend(d)" command="suspend">停用</ElDropdownItem>
              <ElDropdownItem v-if="!d.whitelist?.submitted_at && d.icp_review === 'approved'" command="whitelist">提交域名过白</ElDropdownItem>
              <ElDropdownItem v-if="d.status !== 'removing'" command="unbind" divided>解绑</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
      </div>
    </div>
    <ElPagination v-if="data && data.total > query.per_page" class="mt-3" small layout="total, prev, pager, next" :pager-count="5" :total="data.total" :page-size="query.per_page" :current-page="query.page" @current-change="load" />
  </div>
</template>

<style scoped lang="scss">
.dt {
  min-height: 200px;
}
.dt-quick,
.dt-filter {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
  .el-button + .el-button {
    margin-left: 0;
  }
}
.dt-filter {
  .el-input,
  .el-select {
    flex: 1 1 130px;
    max-width: 240px;
  }
}
.dt-item {
  display: flex;
  gap: 16px;
  padding: 14px 0;
  border-top: 1px solid var(--el-border-color-lighter);
}
.dt-main {
  flex: 1;
  min-width: 0;
}
.dt-name {
  font-size: 15px;
  font-weight: 600;
  word-break: break-all;
}
.dt-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin: 6px 0;
}
.dt-tags .el-tag {
  height: auto;
  min-height: 20px;
  white-space: normal;
}
.dt-sub,
.dt-err {
  font-size: 12px;
  line-height: 1.9;
  color: var(--el-text-color-secondary);
  word-break: break-word;
}
.dt-err {
  color: var(--el-color-danger);
}
.dt-act {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-content: flex-start;
  justify-content: flex-end;
  .el-button + .el-button {
    margin-left: 0;
  }
}
@media (max-width: 767px) {
  .dt-item {
    flex-direction: column;
    gap: 10px;
  }
  .dt-act {
    justify-content: flex-start;
  }
}
</style>
