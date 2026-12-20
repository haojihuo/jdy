<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElMessage, ElMessageBox, ElOption, ElProgress, ElSelect, ElSkeleton, ElTag } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import {
  type LaunchItem,
  type LaunchItemCode,
  type LaunchOverview,
  changeLaunchReviewer,
  disableLaunchItem,
  fetchLaunch,
  launchErrorInfo,
  testLaunchItem,
} from '@/service/api/launch';
import BankConfirm from './components/bank-confirm.vue';
import LaunchForm from './components/launch-form.vue';
import { CARD_META, customerText, hostsText, stateLabel } from './components/launch-cards';

/**
 * 平台管理 → 系统设置 → 上线准备（product/32 C1）。
 * 一张清单列出开业前要填的资料：填写 → 测试 → 通过后立即对所有服务器生效；没通过时客户看到的不变。
 * 平台管理员都能看，只有超级管理员能改，改动要本人二次验证。
 */
defineOptions({ name: 'PlatformSysLaunch' });

const router = useRouter();
const data = ref<LaunchOverview | null>(null);
const loading = ref(false);
const error = ref('');
const busy = reactive<Partial<Record<LaunchItemCode, string>>>({});
const editing = ref<LaunchItem | null>(null);
const confirming = ref<LaunchItem | null>(null);
const newReviewer = ref<number | null>(null);

/** 后台比页面新时可能多出不认识的项，跳过，别让整页打不开 */
const items = computed(() => (data.value?.items ?? []).filter((i) => CARD_META[i.item]));
const canEdit = computed(() => data.value?.can_edit === true);
const percent = computed(() => (data.value ? Math.round((data.value.done / data.value.total) * 100) : 0));
const problems = computed(() => items.value.filter((i) => i.state === 'PROBLEM').length);

async function load() {
  loading.value = true;
  try {
    data.value = await fetchLaunch();
    error.value = '';
  } catch (e) {
    error.value = launchErrorInfo(e).message;
  } finally {
    loading.value = false;
  }
}

function report(e: unknown) {
  const info = launchErrorInfo(e);
  if (info.cancelled) return;
  ElMessage.error({ message: info.message, duration: 6000, showClose: true });
  if (info.code === 'LAUNCH_CONFLICT' || info.code.startsWith('UPSTREAM')) load();
}

async function run(code: LaunchItemCode, what: string, fn: () => Promise<unknown>) {
  if (busy[code]) return;
  busy[code] = what;
  try {
    await fn();
  } catch (e) {
    report(e);
  } finally {
    busy[code] = undefined;
  }
}

function showResult(r: LaunchItem) {
  const title = CARD_META[r.item].title;
  if (r.passed) ElMessage.success(`${title}：通过，已经生效`);
  else ElMessage.error({ message: `${title}：没有通过。${r.message ?? ''}`, duration: 8000, showClose: true });
}

const test = (it: LaunchItem) =>
  it.item === 'BANK_TRANSFER'
    ? (confirming.value = it)
    : run(it.item, 'test', async () => {
        const r = await testLaunchItem(it.item, it.version);
        showResult(r);
        await load();
      });

async function onSaved(next: LaunchItem) {
  editing.value = null;
  await load();
  test(next);
}

/** 别人刚改过：取最新版本号，表单里已经输入的保留 */
async function onStale() {
  await load();
  if (editing.value) editing.value = items.value.find((i) => i.item === editing.value?.item) ?? null;
}

async function onBankDone(r: LaunchItem) {
  confirming.value = null;
  showResult(r);
  await load();
}

async function disable(it: LaunchItem) {
  const pay = it.customer_visible !== undefined;
  const ok = await ElMessageBox.confirm(
    pay ? '停用后客户马上看不到这种付款方式。已经付出去的钱仍会正常入账、退款。要恢复时再测试一次就行。' : '停用后马上不再使用。要恢复时再测试一次就行。',
    `停用${CARD_META[it.item].title}？`,
    { type: 'warning', confirmButtonText: '停用', cancelButtonText: '不停用' },
  ).catch(() => null);
  if (!ok) return;
  await run(it.item, 'disable', async () => {
    await disableLaunchItem(it.item, it.version);
    ElMessage.success('已停用');
    await load();
  });
}

function candidates(it: LaunchItem) {
  const has = new Set((it.members ?? []).map((m) => m.user_id));
  return (data.value?.admins ?? []).filter((a) => !has.has(a.user_id));
}

const addReviewer = () =>
  run('REVIEWER', 'add', async () => {
    if (!newReviewer.value) return;
    await changeLaunchReviewer('add', newReviewer.value);
    newReviewer.value = null;
    ElMessage.success('已加入审核岗');
    await load();
  });

async function removeReviewer(m: { user_id: number; name: string }) {
  const ok = await ElMessageBox.confirm(`移出后，${m.name} 不能再复核退款、保证金这类操作。`, `把 ${m.name} 移出审核岗？`, { type: 'warning', confirmButtonText: '移出', cancelButtonText: '取消' }).catch(() => null);
  if (!ok) return;
  await run('REVIEWER', 'remove', async () => {
    await changeLaunchReviewer('remove', m.user_id);
    ElMessage.success('已移出');
    await load();
  });
}

async function copy(text: string) {
  try {
    await navigator.clipboard.writeText(text);
    ElMessage.success('已复制');
  } catch {
    ElMessage.warning('浏览器不允许复制，请手动选中');
  }
}

const day = (t?: string | null) => (t ? new Date(t).toLocaleString('zh-CN', { hour12: false }) : '');
/** 已经填过的内容：只列后端给的掩码 */
const shown = (it: LaunchItem) => {
  const rows = (CARD_META[it.item].fields ?? []).filter((f) => it.fields[f.key]?.filled).map((f) => ({ label: f.label, text: it.fields[f.key].text }));
  // 只看编号分不清是哪家，把名称也带上
  if (it.item === 'TEST_COMPANY' && it.fields.company_name?.filled) rows.push({ label: '企业名称', text: it.fields.company_name.text });
  return rows;
};

onMounted(load);
</script>

<template>
  <div class="lp">
    <header class="lp-head">
      <div>
        <h1>上线准备</h1>
        <p>开业前要填的资料都在这里，按重要程度从上往下排。没填的功能，客户那边不会出现。</p>
      </div>
      <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
    </header>

    <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="mb-12px" />
    <ElSkeleton v-if="!data && loading" :rows="8" animated />

    <template v-if="data">
      <section class="lp-progress" data-test="launch-progress">
        <strong>已完成 {{ data.done }} / {{ data.total }}</strong>
        <ElProgress :percentage="percent" :stroke-width="10" :show-text="false" :status="percent === 100 ? 'success' : undefined" />
        <span v-if="problems" class="lp-bad">有 {{ problems }} 项出了问题，请先处理</span>
      </section>
      <ElAlert v-if="!canEdit" title="你可以查看进度。填写和测试只有平台的超级管理员能做。" type="info" show-icon :closable="false" class="mb-12px" />

      <article v-for="(it, i) in items" :key="it.item" class="lp-card" :class="`is-${it.state.toLowerCase()}`" :data-test="`launch-card-${it.item}`">
        <div class="lp-card__head">
          <h2>{{ i + 1 }}. {{ CARD_META[it.item].title }}</h2>
          <ElTag :type="stateLabel(it).type" effect="light">{{ stateLabel(it).label }}</ElTag>
          <span v-if="customerText(it)" class="lp-muted">{{ customerText(it) }}</span>
          <div class="lp-card__actions">
            <template v-if="canEdit && CARD_META[it.item].fields && it.state !== 'UNKNOWN'">
              <ElButton :type="it.state === 'EMPTY' ? 'primary' : 'default'" :disabled="Boolean(busy[it.item])" @click="editing = it">{{ it.version > 0 && it.state !== 'EMPTY' ? '修改' : '填写' }}</ElButton>
              <ElButton
                :type="it.state === 'UNTESTED' || it.state === 'PROBLEM' ? 'primary' : 'default'"
                :loading="busy[it.item] === 'test'"
                :disabled="it.version === 0 || Boolean(busy[it.item])"
                @click="test(it)"
              >
                {{ CARD_META[it.item].testText }}
              </ElButton>
              <ElButton v-if="it.version > 0 && !it.disabled && it.state !== 'EMPTY'" link type="danger" :loading="busy[it.item] === 'disable'" @click="disable(it)">停用</ElButton>
            </template>
          </div>
        </div>

        <p v-if="it.message" class="lp-msg" :class="{ 'is-bad': it.state === 'PROBLEM' }">{{ it.message }}</p>

        <dl class="lp-info">
          <div><dt>是什么</dt><dd>{{ CARD_META[it.item].what }}</dd></div>
          <div><dt>不填会怎样</dt><dd>{{ CARD_META[it.item].without }}</dd></div>
          <div><dt>去哪里拿</dt><dd>{{ CARD_META[it.item].where }}</dd></div>
          <div v-if="CARD_META[it.item].notes"><dt>填之前先看</dt><dd><p v-for="n in CARD_META[it.item].notes" :key="n">{{ n }}</p></dd></div>
          <div v-if="CARD_META[it.item].testHint"><dt>测试会做什么</dt><dd>{{ CARD_META[it.item].testHint }}</dd></div>
          <div v-if="it.notify_url"><dt>付款通知网址</dt><dd>{{ it.notify_url }} <ElButton link type="primary" @click="copy(it.notify_url)">复制</ElButton></dd></div>
          <div v-if="shown(it).length"><dt>已填内容</dt><dd class="lp-filled"><span v-for="f in shown(it)" :key="f.label">{{ f.label }}：<b>{{ f.text }}</b></span></dd></div>
        </dl>

        <div v-if="it.item === 'REVIEWER'" class="lp-reviewer">
          <ElTag v-for="m in it.members ?? []" :key="m.user_id" :closable="canEdit" size="large" effect="plain" @close="removeReviewer(m)">
            {{ m.name }}{{ m.user_id === it.system_operator_id ? '（系统操作账号，不能复核）' : '' }}
          </ElTag>
          <template v-if="canEdit && it.state !== 'UNKNOWN'">
            <ElSelect v-model="newReviewer" filterable clearable placeholder="选一位平台管理员" class="w-220px" :no-data-text="data.admins === null ? '现在读不到管理员名单' : '没有可加的人，请先添加平台管理员'">
              <ElOption v-for="a in candidates(it)" :key="a.user_id" :label="`${a.name}${a.super ? '（超级管理员）' : ''}`" :value="a.user_id" />
            </ElSelect>
            <ElButton type="primary" :disabled="!newReviewer" :loading="busy.REVIEWER === 'add'" @click="addReviewer">加入审核岗</ElButton>
          </template>
        </div>

        <div v-if="it.item === 'AGREEMENT' && it.state !== 'UNKNOWN'" class="lp-reviewer">
          <ElButton :type="it.state === 'OK' ? 'default' : 'primary'" @click="router.push('/platform-manage/partner-flows')">{{ it.state === 'OK' ? '查看流程' : '去填写' }}</ElButton>
        </div>

        <div v-if="it.item === 'EGRESS_IP' && it.ips?.length" class="lp-ips">
          <code v-for="ip in it.ips" :key="ip">{{ ip }}</code>
          <ElButton link type="primary" @click="copy(it.ips.join('\n'))">复制</ElButton>
        </div>

        <footer v-if="it.updated_at || it.tested_at || hostsText(it)" class="lp-muted">
          <span v-if="it.updated_at">{{ it.updated_by_name ? `${it.updated_by_name} ` : '' }}更新于 {{ day(it.updated_at) }}</span>
          <span v-if="it.tested_at">上次测试 {{ day(it.tested_at) }}</span>
          <span v-if="hostsText(it)">{{ hostsText(it) }}</span>
        </footer>
      </article>
    </template>

    <LaunchForm :item="editing" @close="editing = null" @saved="onSaved" @stale="onStale" />
    <BankConfirm :item="confirming" @close="confirming = null" @done="onBankDone" @stale="load" />
  </div>
</template>

<style scoped lang="scss">
.lp {
  height: 100%;
  padding: 20px;
  overflow: auto;
}

.lp-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 16px;

  h1 {
    margin: 0 0 4px;
    font-size: 20px;
  }

  p {
    margin: 0;
    color: var(--el-text-color-secondary);
  }
}

.lp-progress {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 14px;
  margin-bottom: 14px;

  :deep(.el-progress) {
    flex: 1 1 200px;
    max-width: 420px;
  }
}

.lp-bad,
.lp-msg.is-bad {
  color: var(--el-color-danger);
}

.lp-card {
  margin-bottom: 14px;
  padding: 18px 20px;
  border: 1px solid var(--el-border-color-light);
  border-radius: 10px;
  background: var(--el-bg-color);

  &.is-problem {
    border-color: var(--el-color-danger-light-5);
  }

  footer {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    margin-top: 12px;
  }
}

.lp-card__head {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;

  h2 {
    margin: 0;
    font-size: 16px;
  }
}

.lp-card__actions {
  margin-left: auto;
}

.lp-msg {
  margin: 10px 0 0;
  line-height: 1.6;
}

.lp-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.lp-info {
  margin: 12px 0 0;
  line-height: 1.7;

  > div {
    display: flex;
    gap: 12px;
    padding: 2px 0;
  }

  dt {
    flex: 0 0 88px;
    color: var(--el-text-color-secondary);
  }

  dd {
    flex: 1;
    min-width: 0;
    margin: 0;
    word-break: break-word;
  }

  p {
    margin: 0;
  }
}

.lp-filled {
  display: flex;
  flex-wrap: wrap;
  gap: 2px 18px;

  b {
    font-weight: 600;
  }
}

.lp-reviewer,
.lp-ips {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 12px;
}

.lp-ips code {
  padding: 4px 10px;
  border-radius: 6px;
  background: var(--el-fill-color-light);
}

@media (width <= 640px) {
  .lp {
    padding: 12px;
  }

  .lp-info > div {
    flex-direction: column;
    gap: 0;
  }

  .lp-card__actions {
    margin-left: 0;
  }
}
</style>
