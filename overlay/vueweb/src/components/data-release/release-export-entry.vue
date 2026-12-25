<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDrawer, ElInput, ElMessage, ElMessageBox, ElProgress, ElTag } from 'element-plus';
import { isDelegateMode } from '@/components/delegation/delegate-session';
import { isSupportMode } from '@/components/support-view/support-session';
import { cancelExport, errorInfo, fetchExports, sendExportCode, startExport } from '@/service/api/release-export';
import { useReleaseStore } from '@/store/modules/data-release';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { type ExportItem, type ExportList, type ExportPart, countsText, isLive, progressText, reasonText, sizeText, statusText, timeText } from './release-export-model';
import ReleaseExportExcludes from './release-export-excludes.vue';
import { MEMORY_MAX, canSaveToDisk, dropDownload, isBusy, pauseDownload, resumeDownload, startDownload, task } from './release-download-task';

/** 导出全部数据：按钮和窗口。要不要出现由 release/me 的 export 字段定，这里不猜 */
defineOptions({ name: 'ReleaseExportEntry' });
defineProps<{ size?: 'small' | 'default' | 'large' }>();

const store = useReleaseStore();
const guest = isDelegateMode() || isSupportMode();
const open = ref(false);
const list = ref<ExportList | null>(null);
const loading = ref(false);
const loadError = ref('');
const label = computed(() => (store.exp?.can ? '导出全部数据' : '查看数据导出'));
const saveToDisk = canSaveToDisk();

let seq = 0;
async function load(quiet = false) {
  const mine = ++seq;
  if (!quiet) loading.value = true;
  try {
    const l = await fetchExports();
    if (mine !== seq) return;
    list.value = l;
    loadError.value = '';
  } catch (e) {
    if (mine !== seq) return;
    loadError.value = quiet && list.value ? '最新进度没查到，过一会儿会再查。' : jdy2ErrorMessage(e, '没有查到，请稍后再试');
  } finally {
    if (mine === seq) loading.value = false;
  }
}
const timer = setInterval(() => {
  if (open.value && !loading.value && document.visibilityState === 'visible' && list.value?.items.some(isLive)) void load(true);
}, 10_000);

// ---- 发起：先收验证码，再确认
const asking = ref(false);
const code = ref('');
const mobile = ref('');
const wait = ref(0);
const sending = ref(false);
const starting = ref(false);
const formError = ref('');
let key = '';
const tick = setInterval(() => {
  if (wait.value > 0) wait.value -= 1;
}, 1000);
onBeforeUnmount(() => {
  clearInterval(timer);
  clearInterval(tick);
});

const newKey = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
function failText(e: unknown, fallback: string): string {
  const { status, code: c, reason, retryAfter } = errorInfo(e);
  if (c === 'EXPORT_VERIFY_UNAVAILABLE') return reason === 'NO_MOBILE' ? '您的账号没有绑定手机号，先在个人中心绑定后再来。' : '短信暂时发不出去，请稍后再试，或联系平台。';
  if (retryAfter > 0) wait.value = Math.max(wait.value, Math.ceil(retryAfter));
  if (status === 0 || status >= 500) return fallback;
  return jdy2ErrorMessage(e, fallback);
}
async function send() {
  if (sending.value || wait.value > 0 || !list.value?.excludes) return;
  sending.value = true;
  formError.value = '';
  try {
    const r = await sendExportCode();
    mobile.value = r.mobile;
    wait.value = r.resend;
    code.value = '';
    key = newKey();
    asking.value = true;
  } catch (e) {
    formError.value = failText(e, '验证码没有发出去，请稍后再试');
    if (['EXPORT_RUNNING', 'EXPORT_LIMIT', 'EXPORT_NOT_NEEDED', 'COMPANY_RELEASED'].includes(errorInfo(e).code)) void load(true);
  } finally {
    sending.value = false;
  }
}
const codeOk = computed(() => /^\d{4,8}$/.test(code.value.trim()));
async function start() {
  if (starting.value || !codeOk.value || !list.value?.excludes) return;
  starting.value = true;
  formError.value = '';
  try {
    await startExport(code.value.trim(), key);
    asking.value = false;
    ElMessage.success('已开始，做好后会发站内信');
    await Promise.all([load(true), store.refresh()]);
  } catch (e) {
    // 同一个键：再点一次后端认得是同一次，不会重复发起
    formError.value = failText(e, '没有收到结果，请再点一次「确认导出」，不会重复发起');
    if (errorInfo(e).code === 'EXPORT_RUNNING') void load(true);
  } finally {
    starting.value = false;
  }
}

const cancelling = ref(0);
async function cancel(i: ExportItem) {
  if (cancelling.value) return;
  try {
    await ElMessageBox.confirm('取消后，已经整理的内容马上删除，这次也算用掉一次。', '取消这次导出？', { confirmButtonText: '取消导出', cancelButtonText: '继续做', type: 'warning' });
  } catch {
    return;
  }
  cancelling.value = i.id;
  try {
    await cancelExport(i.id);
    ElMessage.success('已取消');
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '没有取消成功，请刷新后再看'));
  } finally {
    cancelling.value = 0;
    void load(true);
    void store.refresh();
  }
}

const mine = (i: ExportItem, p: ExportPart) => task.view?.exportId === i.id && task.view.no === p.no;
const percent = computed(() => (task.view ? Math.floor((task.view.done / task.view.total) * 100) : 0));
async function download(i: ExportItem, p: ExportPart) {
  try {
    await startDownload(i, p);
    if (task.view?.state === 'done') void load(true);
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '没有开始下载，请稍后再试'));
  }
}

watch(open, (v) => {
  if (!v) return;
  asking.value = false;
  formError.value = '';
  void load();
});
</script>

<template>
  <span v-if="store.exp && !guest" class="release-export">
    <ElButton :size="size" @click="open = true">{{ label }}</ElButton>
    <ElDrawer v-model="open" title="导出全部数据" size="min(560px, 100vw)" append-to-body class="release-export__drawer">
      <p class="release-export__p">把本企业的表单数据、流程记录、问卷、页面、文档、附件和人员名单打成压缩包，不收费。</p>
      <ElAlert v-if="loadError" :type="list ? 'warning' : 'error'" :closable="false" :title="loadError">
        <ElButton v-if="!list" size="small" @click="load()">重新查</ElButton>
      </ElAlert>
      <p v-if="loading && !list" class="release-export__p">正在查……</p>
      <template v-if="list">
        <section class="release-export__box">
          <template v-if="list.can && !list.excludes">
            <ReleaseExportExcludes :list="null" missing="没有查到这次导出不包含哪些内容，暂时不能发起，请稍后再试。" />
            <ElButton :loading="loading" @click="load()">重新查</ElButton>
          </template>
          <template v-else-if="list.can">
            <ReleaseExportExcludes :list="list.excludes" missing="" />
            <p class="release-export__p">
              包里是整家企业的数据，请妥善保管。发起前要用短信确认是您本人。
              <template v-if="list.limit">{{ list.limit.window_days }} 天内最多 {{ list.limit.max }} 次，已用 {{ list.limit.used }} 次。</template>
            </p>
            <div v-if="asking" class="release-export__form">
              <span>验证码已发到 {{ mobile || '您绑定的手机' }}</span>
              <div class="release-export__row">
                <ElInput v-model="code" maxlength="8" inputmode="numeric" autocomplete="one-time-code" placeholder="短信验证码" aria-label="短信验证码" @keyup.enter="start" />
                <ElButton :disabled="wait > 0" :loading="sending" @click="send">{{ wait > 0 ? `${wait} 秒后重发` : '重新发送' }}</ElButton>
              </div>
              <div class="release-export__row">
                <ElButton type="primary" :disabled="!codeOk" :loading="starting" @click="start">确认导出</ElButton>
                <ElButton :disabled="starting" @click="asking = false">先不导出</ElButton>
              </div>
            </div>
            <ElButton v-else type="primary" :loading="sending" :disabled="wait > 0" @click="send">{{ wait > 0 ? `${wait} 秒后可再发` : '发送验证码' }}</ElButton>
          </template>
          <p v-else class="release-export__p">{{ reasonText(list) }}</p>
          <div v-if="formError" class="release-export__error" role="alert">{{ formError }}</div>
        </section>

        <p v-if="!list.items.length" class="release-export__p">还没有导出过。</p>
        <section v-for="i in list.items" :key="i.id" class="release-export__item">
          <div class="release-export__head">
            <strong>{{ timeText(i.created_at) }} 发起</strong>
            <ElTag size="small" :type="i.status === 'READY' ? 'success' : i.status === 'FAILED' ? 'danger' : isLive(i) ? 'primary' : 'info'">{{ statusText(i) }}</ElTag>
          </div>
          <template v-if="isLive(i)">
            <ElProgress v-if="i.status === 'RUNNING'" :percentage="i.done" />
            <p class="release-export__p">{{ progressText(i) }}</p>
            <ElButton size="small" :loading="cancelling === i.id" @click="cancel(i)">取消这次导出</ElButton>
          </template>
          <p v-else-if="i.status === 'FAILED'" class="release-export__p">{{ i.error ?? '这次没有做成，不算次数，可以重新发起。' }}</p>
          <template v-else-if="i.status === 'READY'">
            <ReleaseExportExcludes :list="i.excludes" missing="没有查到这一份不包含哪些，下载后请先看包里的「先看这里.txt」。" />
            <p class="release-export__p">{{ timeText(i.cutoff_at) }} 之前的数据。{{ countsText(i) }}，共 {{ sizeText(i.total_bytes) }}。</p>
            <p v-if="i.counts.missing" class="release-export__p">有 {{ i.counts.missing }} 个文件没导出来，名单在包里的「没有导出的.csv」。</p>
            <p class="release-export__p release-export__warn">{{ timeText(i.expires_at) }} 之后自动删除，请尽快下载。{{ i.parts.length > 1 ? `一共 ${i.parts.length} 卷，都要下载，每一卷单独解压。` : '' }}</p>
            <p v-if="!i.parts.length" class="release-export__error">下载信息不完整，请稍后重新打开再看。</p>
            <div v-for="p in i.parts" :key="p.no" class="release-export__part">
              <div class="release-export__row">
                <span class="release-export__name">第 {{ p.no }} 卷（{{ sizeText(p.bytes) }}）</span>
                <template v-if="mine(i, p) && task.view">
                  <ElButton v-if="task.view.state === 'preparing'" size="small" loading>准备中</ElButton>
                  <template v-else-if="task.view.state !== 'done'">
                    <ElButton v-if="task.view.state === 'running'" size="small" @click="pauseDownload">暂停</ElButton>
                    <ElButton v-else-if="task.view.resumable" size="small" type="primary" @click="resumeDownload">接着下</ElButton>
                    <ElButton size="small" @click="dropDownload">不下了</ElButton>
                  </template>
                  <template v-else>
                    <span class="release-export__ok">已下载，核对无误</span>
                    <ElButton size="small" @click="download(i, p)">再下一次</ElButton>
                  </template>
                </template>
                <ElButton v-else size="small" type="primary" :disabled="isBusy()" @click="download(i, p)">下载</ElButton>
              </div>
              <ElProgress v-if="mine(i, p) && task.view && ['running', 'paused'].includes(task.view.state)" :percentage="percent" />
              <p v-if="mine(i, p) && task.view?.error" class="release-export__error" role="alert">{{ task.view.error }}</p>
              <p v-if="!saveToDisk && p.bytes > MEMORY_MAX" class="release-export__p">这一卷太大，请在电脑上用 Chrome 或 Edge 下载。</p>
              <details class="release-export__sha">
                <summary>核对用的校验值（SHA-256）</summary>
                <code>{{ p.sha256 }}</code>
              </details>
            </div>
            <p v-if="isBusy()" class="release-export__p">下载时请不要关掉或刷新这个网页；这个小窗口可以关。</p>
          </template>
        </section>
      </template>
    </ElDrawer>
  </span>
</template>

<style scoped>
.release-export {
  display: inline-flex;
}

.release-export__p {
  margin: 0 0 8px;
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 1.7;
  text-align: left;
}

.release-export__warn {
  color: var(--el-color-warning-dark-2);
}

.release-export__ok {
  color: var(--el-color-success);
  font-size: 13px;
}

.release-export__error {
  margin: 8px 0;
  color: var(--el-color-danger);
  font-size: 13px;
  line-height: 1.6;
}

.release-export__box,
.release-export__item {
  margin-top: 12px;
  padding: 12px 14px;
  border: 1px solid var(--el-border-color-light);
  border-radius: 8px;
}

.release-export__head,
.release-export__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.release-export__head {
  justify-content: space-between;
  margin-bottom: 8px;
}

.release-export__form {
  display: grid;
  gap: 10px;
  font-size: 13px;
}

.release-export__row :deep(.el-input) {
  flex: 1;
  min-width: 140px;
}

.release-export__row :deep(.el-button + .el-button) {
  margin-left: 0;
}

.release-export__name {
  flex: 1;
  font-size: 14px;
}

.release-export__part {
  padding: 10px 0;
  border-top: 1px solid var(--el-border-color-lighter);
}

.release-export__sha {
  margin-top: 6px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.release-export__sha code {
  word-break: break-all;
}
</style>
