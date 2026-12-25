<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDatePicker,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElRadio,
  ElRadioGroup,
  ElResult,
  ElSelect,
  ElSkeleton,
  ElSwitch,
  ElTag,
} from 'element-plus';
import {
  type CdnSettings,
  type CdnSettingsPatch,
  type CdnTestResult,
  cdnErrorMessage,
  fetchCdnSettings,
  isCancelled,
  isCdnForbidden,
  retryOriginAuth,
  saveCdnSettings,
  testCdn,
} from '@/service/api/site-domain-admin';
import { toApiFailure } from '@/service/api/website-domain';
import PlatformZoneCard from './platform-zone-card.vue';
import { billingMethodText, formatTime, keyExpiry, maskHost, missingText } from './site-domain-view';

/**
 * 官网自有域名 D3：平台「CDN 与域名 → 接入配置」（契约 product/51 §3 平台端接口、§5；接口.md §2）。
 * 密钥只写：接口只告诉「已填写」和 ID 末 4 位；输入框保存成功后立刻清空，页面不缓存。
 * 每块单独保存，只提交这一块的字段，并带 revision（别人改过会 409，自动重读）。官网机地址保存后只显示打码的。
 */
defineOptions({ name: 'SiteDomainCdnSettings' });

const emit = defineEmits<{ (e: 'loaded', s: CdnSettings): void }>();

const loading = ref(true);
const error = ref('');
const forbidden = ref(false);
const s = ref<CdnSettings | null>(null);

const key = reactive({ id: '', secret: '', expires: '' });
const conn = reactive({ cluster_id: '', billing: '' });
const rule = reactive({
  site_mode: 'shared',
  origin_host: '',
  origin_port: 51101,
  origin_scheme: 'https',
  require_icp_review: true,
  limit_default: 1,
  limits: [] as { code: string; max: number }[],
  cc_enabled: true,
  waf_template_id: '',
  quota_gb: 100,
  cycle_start: '',
  le_email: '',
});
const saving = ref('');

const billingKey = (v: CdnSettings): string => (v.billing_source_id ? `${v.billing_method}|${v.billing_source_id}` : '');

function fillKey(v: CdnSettings): void {
  Object.assign(key, { id: '', secret: '', expires: v.credentials.expires_on || '' });
}
function fillConn(v: CdnSettings): void {
  Object.assign(conn, { cluster_id: v.cluster_id, billing: billingKey(v) });
}
function fillRule(v: CdnSettings): void {
  Object.assign(rule, {
    site_mode: v.site_mode,
    origin_host: '',
    origin_port: v.origin.port,
    origin_scheme: v.origin.scheme,
    require_icp_review: v.require_icp_review,
    limit_default: v.plan_limits.default,
    // PHP 的空对象可能是 []，Object.entries 两种都认
    limits: Object.entries(v.plan_limits.plans || {}).map(([code, max]) => ({ code, max: Number(max) })),
    cc_enabled: v.security.cc_enabled,
    waf_template_id: v.security.waf_template_id,
    quota_gb: v.traffic.quota_gb,
    cycle_start: v.traffic.cycle_start || '',
    le_email: v.le_email || '',
  });
}

/** 换上最新配置；only 给了就只重置那一块的输入，别的块里没保存的内容不丢 */
function apply(v: CdnSettings, only = ''): void {
  s.value = v;
  if (!only || only === 'key') fillKey(v);
  if (!only || only === 'conn') fillConn(v);
  if (!only || only === 'rule') fillRule(v);
  emit('loaded', v);
}

async function load(): Promise<void> {
  loading.value = true;
  error.value = '';
  forbidden.value = false;
  try {
    apply(await fetchCdnSettings());
  } catch (e) {
    forbidden.value = isCdnForbidden(e);
    error.value = cdnErrorMessage(e, '接入配置加载失败');
  } finally {
    loading.value = false;
  }
}

async function save(block: string, patch: CdnSettingsPatch, done = '已保存'): Promise<boolean> {
  if (!s.value) return false;
  saving.value = block;
  try {
    apply(await saveCdnSettings(s.value.revision, patch), block);
    ElMessage.success(done);
    return true;
  } catch (e) {
    if (isCancelled(e)) return false;
    if (toApiFailure(e).code === 'CDN_DRIVER_IN_USE') return await driverInUse(patch, e);
    ElMessage.error({ message: cdnErrorMessage(e, '没有保存成功'), duration: 6000 });
    if (toApiFailure(e).code === 'CDN_SETTINGS_CONFLICT') await load();
    return false;
  } finally {
    saving.value = '';
  }
}

/** 还有域名在用原来的驱动：模拟 → 真实可以确认后强切（模拟域名退回第 2 步），真实 → 模拟不允许 */
async function driverInUse(patch: CdnSettingsPatch, e: unknown): Promise<boolean> {
  const f = toApiFailure(e);
  const n = Number(f.data.count) || 0;
  if (f.data.can_force !== true) {
    await ElMessageBox.alert(`还有 ${n} 个域名在用真实 CDN，不能改成模拟。请先在「域名管理」里解绑它们。`, '现在不能改').catch(() => null);
    return false;
  }
  const ok = await ElMessageBox.confirm(`有 ${n} 个域名是在模拟状态下绑的。改成真实 CDN 后，它们都要退回「加验证记录」那一步重新走一遍。确定吗？`, '模拟域名要重来', {
    type: 'warning',
    confirmButtonText: '确定，重新走',
    cancelButtonText: '取消',
  }).catch(() => null);
  return ok ? save('driver', { ...patch, confirm_driver_switch: true }) : false;
}

const expiry = computed(() => keyExpiry(s.value?.credentials.expires_on, s.value?.credentials.days_left));
const keyReady = computed(() => Boolean(s.value?.credentials.filled && s.value.credentials.secret_filled));
const envKey = computed(() => Boolean(s.value?.credentials.env_override));
const ips = computed(() => s.value?.source_ip_hint.ips || []);

// ------------------------------------------------------------------ 第 2 步 密钥
const keyChanged = computed(() => Boolean(key.id.trim() || key.secret.trim() || (key.expires || '') !== (s.value?.credentials.expires_on || '')));
const keyProblem = computed(() => {
  const id = key.id.trim();
  const secret = key.secret.trim();
  if ((id && !secret) || (!id && secret)) return 'ID 和 Secret 是一对，要一起填';
  if (/\s/.test(id) || /\s/.test(secret)) return '密钥中间不能有空格，请重新复制';
  if (!id && !key.expires) return '请填到期日';
  return '';
});

async function saveKey(): Promise<void> {
  const patch: CdnSettingsPatch = {};
  // 换了新密钥却没改到期日：旧日期不能沿用，交给后端按 90 天算
  if (key.expires && !(key.id.trim() && key.expires === s.value?.credentials.expires_on)) patch.key_expires_on = key.expires;
  if (key.id.trim()) Object.assign(patch, { access_key_id: key.id.trim(), access_key_secret: key.secret.trim() });
  const replaced = Boolean(key.id.trim());
  if ((await save('key', patch, replaced ? '密钥已保存，点下面「测试连接」看看通不通' : '到期日已保存')) && replaced) test.value = null;
}

async function clearKey(): Promise<void> {
  const ok = await ElMessageBox.confirm('清空后不能再开通新域名、续证书或解绑域名，直到重新填写。已经生效的域名暂时不受影响，但证书到期后会打不开。确定清空吗？', '清空密钥', {
    type: 'warning',
    confirmButtonText: '清空',
    cancelButtonText: '取消',
  }).catch(() => null);
  if (ok && (await save('key', { clear_credentials: true }, '密钥已清空。记得到 CDN 后台把旧密钥也停用'))) test.value = null;
}

async function copyIps(): Promise<void> {
  try {
    await navigator.clipboard.writeText(ips.value.join('\n'));
    ElMessage.success('已复制，粘贴到 CDN 后台「允许调用的来源 IP」');
  } catch {
    ElMessage.info('没能自动复制，请手动选中复制');
  }
}

// ------------------------------------------------------------------ 第 3 步 测试连接、选套餐
const testing = ref(false);
const test = ref<CdnTestResult | null>(null);
const testError = ref('');
const STEP_NAMES: Record<string, string> = { account: '账号', clusters: '集群', packages: '已购套餐', traffic_packages: '已购流量包', pricing: '按量报价', waf_templates: '防火墙模板' };

async function runTest(): Promise<void> {
  testing.value = true;
  testError.value = '';
  try {
    test.value = await testCdn();
  } catch (e) {
    test.value = null;
    if (!isCancelled(e)) testError.value = cdnErrorMessage(e, '连接没有成功');
  } finally {
    testing.value = false;
  }
}

const cdnSteps = computed(() => (test.value?.steps || []).filter((c) => c.key !== 'origin'));

const clusterOptions = computed(() => {
  const list = (test.value?.clusters || []).map((c) => ({ value: c.id, label: c.name || c.id }));
  const cur = s.value?.cluster_id;
  if (cur && !list.some((c) => c.value === cur)) list.unshift({ value: cur, label: test.value?.ok ? `${cur}（现在用的，这次没查到）` : cur });
  return list;
});
const billingOptions = computed(() => {
  const fits = (ids: string[]): boolean => !ids.length || !conn.cluster_id || ids.includes(conn.cluster_id);
  const list = (test.value?.packages || []).map((b) => ({
    value: `${b.billing_method || b.kind}|${b.id}`,
    label: `${b.name || b.id}（${billingMethodText(b.billing_method || b.kind)}）`,
    note: [b.status !== 'active' ? '不可用' : '', b.expires_at ? `${formatTime(b.expires_at).slice(0, 10)} 到期` : '', fits(b.cluster_ids) ? '' : '不支持所选集群'].filter(Boolean).join('，'),
    disabled: b.status !== 'active' || !fits(b.cluster_ids),
  }));
  const cur = s.value ? billingKey(s.value) : '';
  if (cur && !list.some((b) => b.value === cur)) list.unshift({ value: cur, label: `${billingMethodText(s.value!.billing_method)} ${s.value!.billing_source_id}`, note: '', disabled: false });
  return list;
});
const wafOptions = computed(() => {
  const list = [{ id: '', name: '不指定（用 CDN 默认）' }, ...(test.value?.waf_templates || [])];
  if (rule.waf_template_id && !list.some((w) => w.id === rule.waf_template_id)) list.push({ id: rule.waf_template_id, name: rule.waf_template_id });
  return list;
});

async function saveConn(): Promise<void> {
  const [billing_method, ...rest] = conn.billing.split('|');
  await save('conn', { cluster_id: conn.cluster_id, billing_method, billing_source_id: rest.join('|') });
}

// ------------------------------------------------------------------ 第 4 步 规则
function addLimit(): void {
  rule.limits.push({ code: '', max: 1 });
}

async function saveRule(): Promise<void> {
  if (!s.value) return;
  const plans: Record<string, number> = {};
  for (const l of rule.limits) {
    const code = l.code.trim();
    if (!code || plans[code] !== undefined) {
      ElMessage.warning(code ? `套餐 ${code} 写了两遍` : '套餐代号不能空着，不要的行请删掉');
      return;
    }
    plans[code] = l.max;
  }
  if (s.value.site_mode !== rule.site_mode) {
    const ok = await ElMessageBox.confirm('只影响以后新绑的域名，已经绑好的不会搬家。确定改吗？', '修改网站分配方式', { type: 'warning', confirmButtonText: '确定修改', cancelButtonText: '取消' }).catch(() => null);
    if (!ok) return;
  }
  await save('rule', {
    site_mode: rule.site_mode,
    origin: { scheme: rule.origin_scheme, host: rule.origin_host.trim() || s.value.origin.host, port: rule.origin_port },
    require_icp_review: rule.require_icp_review,
    plan_limits: { default: rule.limit_default, plans },
    security: { cc_enabled: rule.cc_enabled, waf_template_id: rule.waf_template_id },
    traffic: { quota_gb: rule.quota_gb, cycle_start: rule.cycle_start || null },
    le_email: rule.le_email.trim(),
  });
}

// ------------------------------------------------------------------ 驱动、总开关、回源校验
async function changeDriver(v: string | number | boolean | undefined): Promise<void> {
  const driver = String(v);
  if (!s.value || driver === s.value.driver) return;
  const fake = driver === 'fake';
  const text = fake
    ? '改成模拟后，操作不会真的发给 CDN，只用来演示和测试。确定吗？'
    : '改成真实 CDN 后，客户绑域名会真的在你的 CDN 账号里建网站、加域名、申请证书，并消耗套餐流量。确定吗？';
  const ok = await ElMessageBox.confirm(text, fake ? '改成模拟' : '改成真实 CDN', { type: 'warning', confirmButtonText: '确定', cancelButtonText: '取消' }).catch(() => null);
  if (ok) await save('driver', { driver });
}

async function changeEnabled(v: string | number | boolean): Promise<void> {
  const on = Boolean(v);
  const text = on ? '打开后，套餐允许的企业就能自己绑域名。确定打开吗？' : '关闭后，企业不能再绑新域名。已经生效的域名照常能访问。确定关闭吗？';
  const ok = await ElMessageBox.confirm(text, on ? '打开自有域名' : '关闭自有域名', { type: 'warning', confirmButtonText: on ? '打开' : '关闭', cancelButtonText: '取消' }).catch(() => null);
  if (ok) await save('enabled', { enabled: on });
}

async function retryAuth(): Promise<void> {
  saving.value = 'auth';
  try {
    apply(await retryOriginAuth(), 'auth');
    ElMessage.success(s.value?.origin_auth.mode === 'header_ip' ? '已重新启用密钥请求头' : '试过了，现在的套餐还是不支持');
  } catch (e) {
    if (!isCancelled(e)) ElMessage.error(cdnErrorMessage(e));
  } finally {
    saving.value = '';
  }
}

onMounted(load);
</script>

<template>
  <ElSkeleton v-if="loading && !s" :rows="8" animated />
  <ElResult v-else-if="forbidden" icon="warning" title="没有权限" sub-title="只有平台超级管理员能看和改 CDN 接入配置。" />
  <div v-else-if="!s">
    <ElAlert type="error" :title="error" :closable="false" show-icon />
    <ElButton class="mt-3" @click="load">重试</ElButton>
  </div>
  <div v-else class="cs">
    <ElAlert v-if="!s.switch" type="warning" :closable="false" show-icon title="服务器上的总开关没开" description="下面可以先配置好，但企业还不能绑域名。需要技术人员在服务器上打开 SITE_CUSTOM_DOMAIN_ENABLED。" />
    <ElAlert v-if="s.missing.length" type="info" :closable="false" show-icon :title="`还差：${s.missing.map(missingText).join('、')}。配齐后客户才能绑域名。`" />
    <ElAlert v-if="expiry.level === 'expired' && keyReady" type="error" :closable="false" show-icon :title="expiry.text" />
    <ElAlert v-else-if="expiry.level === 'soon' && keyReady" type="warning" :closable="false" show-icon :title="expiry.text" />

    <ElCard shadow="never">
      <div class="cs-status">
        <div>
          <div class="cs-k">自有域名功能</div>
          <ElSwitch :model-value="s.enabled" :loading="saving === 'enabled'" active-text="已打开" inactive-text="已关闭" inline-prompt @change="changeEnabled" />
        </div>
        <div>
          <div class="cs-k">运行方式</div>
          <ElRadioGroup :model-value="s.driver" :disabled="saving === 'driver'" @change="changeDriver">
            <ElRadio v-for="d in s.driver_options" :key="d.value" :value="d.value">{{ d.label }}</ElRadio>
          </ElRadioGroup>
        </div>
        <div>
          <div class="cs-k">密钥</div>
          <ElTag v-if="keyReady" type="success" size="small">已填写，ID 末 4 位 {{ s.credentials.access_key_id_tail || '—' }}</ElTag>
          <ElTag v-else type="info" size="small">还没填</ElTag>
        </div>
        <div>
          <div class="cs-k">回源校验</div>
          <ElTag :type="s.origin_auth.mode !== 'header_ip' ? 'warning' : s.origin_auth.header_supported ? 'success' : 'info'" size="small">{{ s.origin_auth.text }}</ElTag>
          <div v-if="s.origin_auth.mode === 'header_ip' && s.origin_auth.header_supported === null" class="cs-tip">套餐支不支持请求头，要等开通第一个域名时才知道。</div>
          <div v-if="s.origin_auth.warning" class="cs-tip cs-warn">{{ s.origin_auth.warning }}</div>
          <ElButton v-if="s.origin_auth.mode === 'ip_only'" link type="primary" size="small" :loading="saving === 'auth'" @click="retryAuth">套餐升级了，再试一次</ElButton>
        </div>
      </div>
    </ElCard>

    <ElCard shadow="never">
      <template #header><b>第 1 步 · 到 CDN 后台建一个密钥</b></template>
      <ol class="cs-ol">
        <li>登录 007CDN 用户中心，打开「API 对接 → 访问密钥管理」，新建一个密钥。</li>
        <li>
          权限只勾两个：<ElTag size="small">read</ElTag> <ElTag size="small">resources:write</ElTag>。
          <b class="cs-danger">不要勾 orders:write（下单）和 payments:write（支付）</b>，本系统用不到，万一泄露也花不了你的钱。
        </li>
        <li>
          「允许调用的来源 IP」填下面的地址，别人拿到密钥也用不了：
          <div v-if="ips.length" class="cs-ips">
            <code v-for="ip in ips" :key="ip">{{ ip }}</code>
            <ElButton size="small" @click="copyIps">复制</ElButton>
          </div>
          <div v-if="s.source_ip_hint.private" class="cs-tip cs-warn">查到的是内网地址，CDN 看到的不是它。请向技术人员要真实的公网出口 IP。</div>
          <div v-if="!ips.length" class="cs-tip">
            还没查到我们服务器的出口 IP，请问技术人员要。
            <ElButton link type="primary" size="small" @click="load">重新查</ElButton>
          </div>
        </li>
        <li>新密钥默认 90 天过期。记下到期日，下一步要填，到期前会在这里提醒你。</li>
        <li>Secret 只在新建时显示一次，建好马上复制到下一步。</li>
      </ol>
    </ElCard>

    <ElCard shadow="never">
      <template #header><b>第 2 步 · 填密钥</b></template>
      <ElAlert v-if="envKey" class="mb-3" type="info" :closable="false" show-icon title="现在用的是服务器环境变量里的密钥，在这里填的不会生效。要换请找技术人员。" />
      <form class="cs-form" autocomplete="off" @submit.prevent>
        <label class="cs-field">
          <span>AccessKey ID</span>
          <ElInput v-model="key.id" name="cdn-ak" autocomplete="off" :placeholder="s.credentials.filled ? `已填写（末 4 位 ${s.credentials.access_key_id_tail || '—'}），不改就留空` : '从 CDN 后台复制'" />
        </label>
        <label class="cs-field">
          <span>AccessKey Secret</span>
          <ElInput v-model="key.secret" name="cdn-sk" type="password" autocomplete="new-password" :placeholder="s.credentials.secret_filled ? '已填写，不会再显示；不改就留空' : '从 CDN 后台复制'" />
        </label>
        <label class="cs-field">
          <span>密钥到期日</span>
          <ElDatePicker v-model="key.expires" type="date" value-format="YYYY-MM-DD" placeholder="照 CDN 后台显示的填" class="cs-date" />
        </label>
      </form>
      <p v-if="keyReady" class="cs-tip">{{ expiry.text }}</p>
      <p v-if="key.id.trim()" class="cs-tip">到期日请改成新密钥的；不改就按 90 天算。</p>
      <p class="cs-tip">密钥加密保存，保存后谁都看不到原文，包括你自己。要换就直接填新的。</p>
      <p v-if="keyChanged && keyProblem" class="cs-err">{{ keyProblem }}</p>
      <ElButton type="primary" :loading="saving === 'key'" :disabled="envKey || !keyChanged || !!keyProblem" @click="saveKey">保存密钥</ElButton>
      <ElButton v-if="s.credentials.filled && !envKey" @click="clearKey">清空密钥</ElButton>
    </ElCard>

    <ElCard shadow="never">
      <template #header><b>第 3 步 · 测试连接，选集群和套餐</b></template>
      <p class="cs-tip mb-2">测试只读取账号信息，不会建网站，也不会扣钱。</p>
      <ElButton :loading="testing" @click="runTest">{{ test ? '重新测试' : '测试连接' }}</ElButton>
      <ElAlert v-if="testError" class="mt-3" type="error" :title="testError" :closable="false" show-icon />
      <div v-if="test" class="mt-3">
        <ElAlert v-if="test.simulated" type="warning" :closable="false" show-icon title="这是模拟的结果，没有真的连 CDN" />
        <ElAlert v-else-if="test.ok" type="success" :closable="false" show-icon title="连接成功" />
        <ElAlert v-else type="error" :closable="false" show-icon :title="test.error?.message || '连接没有成功'" />
        <ul v-if="cdnSteps.length" class="cs-checks">
          <li v-for="c in cdnSteps" :key="c.key"><ElTag size="small" :type="c.ok ? 'success' : 'danger'">{{ c.ok ? '正常' : '不行' }}</ElTag> {{ c.label || STEP_NAMES[c.key] || c.key }}<span v-if="c.message" class="cs-tip">{{ c.message }}</span></li>
        </ul>
        <div v-if="test.origin?.message" class="cs-origin">
          <b>官网机的端口（和密钥无关）</b>
          <ElAlert v-if="test.origin.ok === true" type="success" :closable="false" show-icon :title="test.origin.message" />
          <ElAlert v-else-if="test.origin.ok === false" type="warning" :closable="false" show-icon :title="test.origin.message" description="CDN 密钥不受影响。请把这句话发给管官网机的技术人员。" />
          <p v-else class="cs-tip">{{ test.origin.message }}</p>
        </div>
      </div>
      <div class="cs-form mt-3">
        <label class="cs-field">
          <span>用哪个集群</span>
          <ElSelect v-model="conn.cluster_id" :placeholder="clusterOptions.length ? '请选择' : '先测试连接'" :disabled="!clusterOptions.length" no-data-text="这个账号没有可用集群">
            <ElOption v-for="c in clusterOptions" :key="c.value" :value="c.value" :label="c.label" />
          </ElSelect>
        </label>
        <label class="cs-field">
          <span>用哪个已购套餐</span>
          <ElSelect v-model="conn.billing" :placeholder="billingOptions.length ? '请选择' : '先测试连接'" :disabled="!billingOptions.length" no-data-text="这个账号还没买套餐">
            <ElOption v-for="b in billingOptions" :key="b.value" :value="b.value" :label="b.label" :disabled="b.disabled">
              <span>{{ b.label }}</span><span v-if="b.note" class="cs-opt">{{ b.note }}</span>
            </ElOption>
          </ElSelect>
        </label>
      </div>
      <p v-if="test && test.ok && !test.packages.length" class="cs-tip">没查到已购套餐。请先在 CDN 后台自己购买，本系统不会替你下单。</p>
      <ElButton type="primary" :loading="saving === 'conn'" :disabled="!conn.cluster_id || !conn.billing" @click="saveConn">保存选择</ElButton>
    </ElCard>

    <ElCard shadow="never">
      <template #header><b>第 4 步 · 开通规则</b></template>
      <div class="cs-form">
        <div class="cs-field cs-field--wide">
          <span>网站分配方式</span>
          <ElRadioGroup v-model="rule.site_mode">
            <ElRadio value="shared">多个域名共用一个 CDN 网站（推荐，省套餐名额）</ElRadio>
            <ElRadio value="per_company">每个企业单独一个 CDN 网站</ElRadio>
          </ElRadioGroup>
        </div>
        <label class="cs-field">
          <span>官网机地址</span>
          <ElInput v-model="rule.origin_host" :placeholder="s.origin.host ? `已填写（${maskHost(s.origin.host)}），不改就留空` : '官网机的公网 IP，例如 203.0.113.10，不要填主站的'" />
        </label>
        <label class="cs-field">
          <span>回源协议和端口</span>
          <div class="flex gap-2">
            <ElSelect v-model="rule.origin_scheme" class="cs-scheme"><ElOption value="https" label="https" /><ElOption value="http" label="http" /></ElSelect>
            <ElInputNumber v-model="rule.origin_port" :min="1" :max="65535" :controls="false" class="cs-port" />
          </div>
          <em class="cs-tip">一般用 https、51101，和机房放行的端口一致就行。改了以后，已经绑好的域名约 1 分钟内跟着换。</em>
        </label>
        <label class="cs-field">
          <span>网站防火墙（WAF）模板</span>
          <ElSelect v-model="rule.waf_template_id" placeholder="不指定（用 CDN 默认）"><ElOption v-for="w in wafOptions" :key="w.id" :value="w.id" :label="w.name" /></ElSelect>
        </label>
        <div class="cs-field">
          <span>防攻击（CC）</span>
          <ElSwitch v-model="rule.cc_enabled" active-text="默认打开" />
        </div>
        <label class="cs-field">
          <span>套餐流量（GB，所有域名共用）</span>
          <ElInputNumber v-model="rule.quota_gb" :min="1" :max="1000000" :controls="false" class="cs-full" />
        </label>
        <label class="cs-field">
          <span>套餐从哪天开始算</span>
          <ElDatePicker v-model="rule.cycle_start" type="date" value-format="YYYY-MM-DD" placeholder="看 CDN 后台的购买日期" class="cs-date" />
        </label>
        <label class="cs-field">
          <span>证书通知邮箱（选填）</span>
          <ElInput v-model="rule.le_email" placeholder="申请免费证书时登记的邮箱" />
        </label>
        <div class="cs-field cs-field--wide">
          <span>备案人工确认</span>
          <div>
            <ElSwitch v-model="rule.require_icp_review" :disabled="s.icp_review_locked" active-text="平台人员确认备案后才开通" />
            <p class="cs-tip">系统没法自动查备案真假。建议打开，由你们对照工信部备案网站确认。<template v-if="s.icp_review_locked">大陆集群必须确认，不能关。</template></p>
          </div>
        </div>
        <div class="cs-field cs-field--wide">
          <span>每个企业能绑几个域名</span>
          <div class="cs-quotas">
            <label>没单独写的套餐<ElInputNumber v-model="rule.limit_default" :min="0" :max="999" size="small" /></label>
            <div v-for="(l, i) in rule.limits" :key="i" class="cs-quota">
              套餐<ElInput v-model="l.code" size="small" placeholder="代号" class="cs-code" /><ElInputNumber v-model="l.max" :min="0" :max="999" size="small" />
              <ElButton link type="danger" size="small" @click="rule.limits.splice(i, 1)">删除</ElButton>
            </div>
            <ElButton size="small" @click="addLimit">给某个套餐单独设</ElButton>
          </div>
          <p class="cs-tip">填 0 就是这个套餐不能绑。</p>
        </div>
      </div>
      <ElButton type="primary" :loading="saving === 'rule'" @click="saveRule">保存规则</ElButton>
      <span v-if="s.updated_at" class="cs-tip ml-3">上次修改 {{ formatTime(s.updated_at) }}</span>
    </ElCard>

    <PlatformZoneCard v-if="s.platform_zone" :s="s" @saved="(v: CdnSettings) => apply(v, 'zone')" @conflict="load" />
  </div>
</template>

<style scoped lang="scss">
.cs {
  display: flex;
  flex-direction: column;
  gap: 12px;
  max-width: 980px;
}
.cs-status {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 16px;
}
.cs-k {
  margin-bottom: 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.cs-origin {
  display: grid;
  gap: 6px;
  margin-top: 12px;
}

.cs-tip {
  font-size: 12px;
  line-height: 1.7;
  color: var(--el-text-color-secondary);
}
.cs-err {
  margin: 4px 0;
  font-size: 12px;
  color: var(--el-color-danger);
}
.cs-danger {
  color: var(--el-color-danger);
}
.cs-ol {
  padding-left: 20px;
  list-style: decimal;
  line-height: 2.1;
}
.cs-ips {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  code {
    padding: 0 8px;
    word-break: break-all;
    background: var(--el-fill-color);
    border-radius: 4px;
  }
}
.cs-form {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 14px 20px;
  margin-bottom: 12px;
}
.cs-field {
  display: flex;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
  font-size: 13px;
  :deep(.el-radio) {
    height: auto;
    min-height: 30px;
    white-space: normal;
  }
}
.cs-field--wide {
  grid-column: 1 / -1;
}
.cs-field :deep(.cs-date) {
  width: 100%;
}
.cs-warn {
  color: var(--el-color-warning-dark-2);
}
.cs-code {
  width: 90px;
}
.cs-full {
  width: 100%;
}
.cs-scheme {
  width: 110px;
}
.cs-port {
  flex: 1;
}
.cs-checks {
  margin-top: 8px;
  line-height: 2.1;
  .cs-tip {
    margin-left: 8px;
  }
}
.cs-opt {
  margin-left: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.cs-quotas {
  display: flex;
  flex-wrap: wrap;
  gap: 10px 20px;
  align-items: center;
  label,
  .cs-quota {
    display: flex;
    align-items: center;
    gap: 8px;
  }
}
</style>
