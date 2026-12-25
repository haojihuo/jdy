<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElAlert, ElButton, ElIcon, ElMessage, ElMessageBox, ElTag } from 'element-plus';
import { Loading } from '@element-plus/icons-vue';
import { type DomainList, type SiteDomain, checkDomain, domainErrorMessage, removeDomain, setPrimaryDomain } from '@/service/api/website-domain';
import DnsRecord from './dns-record.vue';
import StepBar from './step-bar.vue';
import { domainStatusMeta, errorAdvice, formatDay } from './domain-view';

/** 一个域名：四步进度 + 当前这一步要做什么 */
defineOptions({ name: 'SiteDomainCard' });

const props = defineProps<{ d: SiteDomain; many: boolean }>();
const emit = defineEmits<{ (e: 'changed', d: SiteDomain): void; (e: 'list', l: DomainList): void; (e: 'reload'): void }>();

const busy = ref('');
const meta = computed(() => domainStatusMeta(props.d.status));
const txt = computed(() => props.d.records.find((r) => r.type === 'TXT') || null);
const cname = computed(() => props.d.records.find((r) => r.type === 'CNAME') || null);
const waitingIcp = computed(() => props.d.status === 'verified' && props.d.icp_review === 'pending');
const icpRejected = computed(() => props.d.icp_review === 'rejected');
const dnsOf = computed(() => (props.d.step <= 2 ? txt.value : cname.value));
const showDnsOnError = computed(() => props.d.status === 'failed' && props.d.error?.action === 'fix_dns' && dnsOf.value);
const retryable = computed(() => props.d.status === 'failed' && props.d.error?.retryable && props.d.error.action !== 'fix_dns');

async function check(done = ''): Promise<void> {
  busy.value = 'check';
  try {
    const r = await checkDomain(props.d.id);
    emit('changed', r);
    if (done) ElMessage.success(done);
    else if (r.status !== props.d.status) ElMessage.success('查到了，进入下一步');
    else ElMessage.info('查过了，还没生效。刚加的解析一般要等几分钟，慢的要几个小时，这里会自动再查');
  } catch (e) {
    ElMessage.warning(domainErrorMessage(e));
  } finally {
    busy.value = '';
  }
}

async function primary(): Promise<void> {
  const ok = await ElMessageBox.confirm(`以后访客打开你其他已生效的域名，会自动跳到 ${props.d.display}。搜索引擎也会以它为准。确定吗？`, '设为主域名', { type: 'info', confirmButtonText: '设为主域名', cancelButtonText: '取消' }).catch(() => null);
  if (!ok) return;
  busy.value = 'primary';
  try {
    emit('list', await setPrimaryDomain(props.d.id));
    ElMessage.success('已设为主域名');
  } catch (e) {
    ElMessage.error(domainErrorMessage(e));
  } finally {
    busy.value = '';
  }
}

async function remove(): Promise<void> {
  const live = ['active', 'suspended'].includes(props.d.status) || Boolean(props.d.activated_at);
  const text = live
    ? `解绑后，访客马上打不开 ${props.d.display}，印在名片、二维码上的这个地址也会失效。官网还能用平台地址访问。想再用要从第 1 步重新来。确定解绑吗？`
    : `会放弃现在的进度，想再绑 ${props.d.display} 要从第 1 步重新来。确定吗？`;
  const ok = await ElMessageBox.confirm(text, live ? '解绑域名' : '不绑这个域名了', { type: 'warning', confirmButtonText: live ? '解绑' : '确定', cancelButtonText: '取消' }).catch(() => null);
  if (!ok) return;
  busy.value = 'remove';
  try {
    await removeDomain(props.d.id);
    ElMessage.success(live ? '已开始解绑' : '已取消');
    emit('reload');
  } catch (e) {
    ElMessage.error(domainErrorMessage(e));
  } finally {
    busy.value = '';
  }
}
</script>

<template>
  <section class="dc" :data-status="props.d.status">
    <header class="dc-head">
      <div class="dc-name">
        <b>{{ props.d.display }}</b>
        <ElTag size="small" :type="meta.type">{{ props.d.status_text || meta.text }}</ElTag>
        <ElTag v-if="props.d.is_primary && props.many" size="small" effect="plain">主域名</ElTag>
      </div>
      <div class="dc-act">
        <ElButton v-if="props.d.can_set_primary && !props.d.is_primary" size="small" :loading="busy === 'primary'" @click="primary">设为主域名</ElButton>
        <ElButton v-if="props.d.status !== 'removing'" size="small" text type="danger" :loading="busy === 'remove'" @click="remove">{{ props.d.activated_at ? '解绑' : '不绑了' }}</ElButton>
      </div>
    </header>

    <StepBar v-if="!['suspended', 'removing'].includes(props.d.status)" :step="props.d.step" :done="props.d.status === 'active'" :failed="props.d.status === 'failed'" />

    <div class="dc-body">
      <ElAlert v-if="props.d.dns_warning" type="error" :closable="false" show-icon class="mb-3" :title="`解析已经失效 ${props.d.dns_warning.days} 天，满 ${props.d.dns_warning.unbind_after_days} 天会自动解绑`" :description="`${props.d.dns_warning.message} 请检查下面两条解析是不是被删了或改了，改好后点「立即检测」。`" />

      <template v-if="props.d.status === 'suspended'">
        <ElAlert type="error" :closable="false" show-icon title="这个域名被停用了，访客打不开" :description="`${props.d.suspend_reason ? `原因：${props.d.suspend_reason}。` : props.d.error?.message ? `${props.d.error.message}。` : ''}想恢复请联系平台客服。官网用平台地址还能访问。`" />
      </template>

      <p v-else-if="props.d.status === 'removing'" class="dc-doing"><ElIcon class="is-loading"><Loading /></ElIcon>正在解绑，一般几分钟就好。解绑完会从这里消失。</p>

      <template v-else-if="props.d.status === 'failed'">
        <ElAlert type="error" :closable="false" show-icon :title="props.d.error?.message || '这一步没有成功'" :description="errorAdvice(props.d.error?.action || '', Boolean(props.d.error?.retryable))" class="mb-3" />
        <template v-if="showDnsOnError && dnsOf">
          <DnsRecord :record="dnsOf" />
          <ElButton type="primary" class="mt-3" :loading="busy === 'check'" @click="check()">改好了，立即检测</ElButton>
        </template>
        <ElButton v-else-if="retryable" type="primary" :loading="busy === 'check'" @click="check('已重新开始')">重试</ElButton>
      </template>

      <template v-else-if="props.d.status === 'pending_txt'">
        <h4>第 2 步 · 证明域名是你的</h4>
        <p class="dc-p">到你买域名的网站，给 <b>{{ props.d.records[0]?.zone || props.d.display }}</b> 加一条解析记录，内容照抄下面的：</p>
        <ElAlert v-if="props.d.old_site" type="warning" :closable="false" show-icon title="这个域名现在有别的用处，先看一下" :description="`${props.d.old_site.message}这一步只加验证记录，不影响它。`" class="mb-3" />
        <ElAlert v-if="props.d.apex_hint" type="warning" :closable="false" show-icon :title="props.d.apex_hint" class="mb-3" />
        <DnsRecord v-if="txt" :record="txt" />
        <div class="dc-foot">
          <ElButton type="primary" :loading="busy === 'check'" @click="check()">加好了，立即检测</ElButton>
          <span class="dc-tip">不点也行，系统会自动检查。<template v-if="props.d.expires_at">请在 {{ formatDay(props.d.expires_at) }} 前加好，过期会自动取消。</template></span>
        </div>
      </template>

      <template v-else-if="props.d.status === 'pending_cname'">
        <h4>第 3 步 · 把域名指到官网</h4>
        <p class="dc-p">再到同一个地方加一条解析记录。如果 <b>{{ cname?.host_record }}</b> 已经有别的 A 或 CNAME 记录，要先删掉旧的，不然加不上。</p>
        <ElAlert v-if="props.d.old_site" type="warning" :closable="false" show-icon title="改之前先确认：原来的网站会打不开" :description="props.d.old_site.message" class="mb-3" />
        <p v-else class="dc-warn">注意：这个域名现在如果在用别的网站，改完后那个网站就打不开了。</p>
        <ElAlert v-if="props.d.apex_hint" type="warning" :closable="false" show-icon :title="props.d.apex_hint" class="mb-3" />
        <DnsRecord v-if="cname" :record="cname" />
        <div class="dc-foot">
          <ElButton type="primary" :loading="busy === 'check'" @click="check()">加好了，立即检测</ElButton>
          <span class="dc-tip">第 2 步加的 TXT 记录请留着，不要删。</span>
        </div>
      </template>

      <template v-else-if="icpRejected">
        <ElAlert type="error" :closable="false" show-icon title="备案没有通过平台确认" :description="`${props.d.icp_review_note || '备案号和域名对不上'}。请核对备案号，点「不绑了」后重新添加；有疑问请联系平台客服。`" />
      </template>

      <template v-else-if="waitingIcp">
        <h4>域名已证明是你的，等平台确认备案</h4>
        <p class="dc-p">平台人员会查看你填的备案号 <b>{{ props.d.icp }}</b>，确认后自动进入下一步。你不用做什么，可以先关掉这个页面。</p>
      </template>

      <template v-else-if="props.d.status === 'verified' || props.d.status === 'cdn_creating'">
        <p class="dc-doing"><ElIcon class="is-loading"><Loading /></ElIcon>域名已证明是你的，正在开通，一般几分钟。好了会告诉你下一条要加的解析。</p>
      </template>

      <template v-else-if="props.d.status === 'cert_issuing'">
        <p class="dc-doing"><ElIcon class="is-loading"><Loading /></ElIcon>解析已经生效，正在申请安全证书（让网址显示小锁），一般几分钟，慢的要半小时。你不用做什么。</p>
      </template>

      <template v-else-if="props.d.status === 'active'">
        <p v-if="props.d.simulated" class="dc-p">流程走完了。现在是模拟，<b>{{ props.d.display }}</b> 不会真的能打开。</p>
        <p v-else class="dc-p">{{ props.d.dns_warning ? '解析改好以前可能打不开：' : '可以访问了：' }}<a :href="`https://${props.d.domain}/`" target="_blank" rel="noopener noreferrer">https://{{ props.d.display }}</a></p>
        <p class="dc-tip">
          证书{{ props.d.cert.expires_at ? ` ${formatDay(props.d.cert.expires_at).slice(0, 10)} 到期，会自动续` : '状态还没更新' }}。两条解析都要一直留着，删掉后域名会失效，连续 7 天会自动解绑。
        </p>
        <details class="dc-more" :open="Boolean(props.d.dns_warning)">
          <summary>查看两条解析记录</summary>
          <DnsRecord v-for="r in props.d.records" :key="r.type" :record="r" compact class="mb-3" />
        </details>
        <ElButton v-if="props.d.dns_warning" type="primary" :loading="busy === 'check'" @click="check()">改好了，立即检测</ElButton>
      </template>

      <ElAlert v-if="props.d.error && !['failed', 'suspended'].includes(props.d.status)" type="warning" :closable="false" show-icon class="mt-3" :title="props.d.error.message" :description="props.d.error.action === 'fix_dns' ? '解析加好后，系统会自动检查，也可以点「立即检测」。' : props.d.error.retryable ? '系统会自动再试，你不用做什么。' : errorAdvice(props.d.error.action, false)" />
    </div>
    <footer v-if="!['removing'].includes(props.d.status)" class="dc-tip dc-bottom">备案号 {{ props.d.icp || '没填' }}<template v-if="props.d.icp_review === 'approved'">（平台已确认）</template><template v-if="props.d.checked_at"> · 上次检查 {{ formatDay(props.d.checked_at) }}</template></footer>
  </section>
</template>

<style scoped lang="scss">
.dc {
  padding: 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}
.dc-head {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: flex-start;
  justify-content: space-between;
}
.dc-name {
  display: flex;
  flex: 1 1 240px;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  min-width: 0;
  b {
    font-size: 16px;
    word-break: break-all;
  }
  .el-tag {
    height: auto;
    min-height: 20px;
    white-space: normal;
  }
}
.dc-body {
  margin-top: 12px;
  h4 {
    margin-bottom: 6px;
    font-size: 15px;
    font-weight: 600;
  }
  a {
    color: var(--el-color-primary);
    word-break: break-all;
  }
}
.dc-p {
  margin-bottom: 10px;
  line-height: 1.8;
  word-break: break-word;
}
.dc-warn {
  margin-bottom: 10px;
  font-size: 13px;
  color: var(--el-color-warning-dark-2);
}
.dc-tip {
  font-size: 12px;
  line-height: 1.8;
  color: var(--el-text-color-secondary);
}
.dc-foot {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
  margin-top: 14px;
}
.dc-doing {
  display: flex;
  gap: 8px;
  align-items: baseline;
  line-height: 1.8;
}
.dc-more {
  margin: 10px 0;
  summary {
    margin-bottom: 8px;
    font-size: 13px;
    color: var(--el-color-primary);
    cursor: pointer;
  }
}
.dc-bottom {
  padding-top: 10px;
  margin-top: 14px;
  border-top: 1px solid var(--el-border-color-lighter);
}
</style>
