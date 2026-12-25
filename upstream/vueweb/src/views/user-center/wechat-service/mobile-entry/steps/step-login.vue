<script setup lang="ts">
import { computed, onActivated, onBeforeUnmount, onDeactivated, onMounted, ref } from 'vue';
import { CircleCheckFilled } from '@element-plus/icons-vue';
import { renderQr } from '@/components/mobile-entry/h5-entry';
import {
  BindProblem,
  type WeixinBindDto,
  createBindTicket,
  fetchBindTicket,
  fetchWeixinBind,
  toBindProblem,
} from '@/service/api/weixin-bind';
import { useBindAction } from '../bind-flow';
import ProblemBox from '../problem-box.vue';
import StepFrame from '../step-frame.vue';

defineOptions({ name: 'BindStepLogin' });

const props = defineProps<{ bind: WeixinBindDto; refresh: () => Promise<void> }>();
const emit = defineEmits<{
  update: [WeixinBindDto];
  next: [];
  back: [];
  goto: [2 | 3];
  exit: [];
}>();

/** blocked：第 3 步跳过了，微信不让测 */
type Phase = 'blocked' | 'loading' | 'waiting' | 'scanned' | 'success' | 'failed' | 'expired' | 'error';

const POLL_MS = 2000;
const STUCK_MS = 12_000;

const phase = ref<Phase>(props.bind.steps.domain ? 'loading' : 'blocked');
const qr = ref('');
/** 连续几次没问到结果才提示，偶尔一次断网不打扰 */
const offline = ref(false);
const failure = ref<BindProblem | null>(null);
const { busy, problem, run } = useBindAction(props.refresh);

let ticket = '';
let deadline = 0;
let timer = 0;
let misses = 0;
let scannedAt = 0;
/** 扫到以后半天没结果：多半是手机上直接显示了微信的报错，我们收不到 */
const stuck = ref(false);
let alive = true;
/** 换了新二维码以后，旧二维码晚到的结果不算数 */
let round = 0;

const needNew = computed(() => ['failed', 'expired', 'error'].includes(phase.value));
const shownProblem = computed(() => failure.value ?? problem.value);
/** 这个错误该回哪一步改 */
const fixStep = computed<2 | 3 | 0>(() => {
  const code = shownProblem.value?.code ?? '';
  if (/^APPID|^APPSECRET|^CREDENTIALS/.test(code)) return 2;
  return /^DOMAIN|^STEP_REQUIRED/.test(code) ? 3 : 0;
});
const statusText = computed(() => {
  if (phase.value === 'scanned') return '已经扫到了，正在核对，请看手机…';
  if (phase.value === 'success') return '成功了，正在打开自动登录…';
  if (phase.value === 'loading') return '正在准备二维码…';
  return '等您扫码，扫完这里会自动变化';
});

function stop() {
  window.clearTimeout(timer);
  timer = 0;
}

function schedule() {
  stop();
  if (alive) timer = window.setTimeout(poll, POLL_MS);
}

async function finish() {
  phase.value = 'success';
  const ok = await run(async () => {
    const dto = await fetchWeixinBind();
    if (!dto.steps.login) {
      throw new BindProblem({
        message: '手机上成功了，但结果没有存下来',
        action: '不用改任何东西，换一张二维码再扫一次就行。',
      });
    }
    emit('update', dto);
  });
  if (ok) emit('next');
  else phase.value = 'error';
}

async function poll() {
  const current = round;
  try {
    const result = await fetchBindTicket(ticket);
    if (!alive || current !== round) return;
    misses = 0;
    offline.value = false;
    if (result.status === 'success') {
      await finish();
      return;
    }
    if (result.status === 'expired') {
      phase.value = 'expired';
      return;
    }
    if (result.status === 'failed') {
      failure.value = new BindProblem({
        message: result.message || '这次没有成功',
        action: result.action || '请检查第 3 步的“网页授权域名”有没有在微信里点“保存”。',
        code: result.code || (result.message ? '' : 'DOMAIN_NOT_SET'),
      });
      phase.value = 'failed';
      return;
    }
    if (result.status === 'scanned') {
      if (phase.value !== 'scanned') scannedAt = Date.now();
      phase.value = 'scanned';
      stuck.value = Date.now() - scannedAt > STUCK_MS;
    } else phase.value = 'waiting';
  } catch (error) {
    if (!alive || current !== round) return;
    const found = toBindProblem(error);
    // 二维码记录已经不在了，等于过期
    if (found.status === 404 || found.status === 410) {
      phase.value = 'expired';
      return;
    }
    if (found.status === 401 || found.status === 403) {
      failure.value = found;
      phase.value = 'error';
      return;
    }
    misses += 1;
    offline.value = misses >= 3;
  }
  // 先问过结果再判过期：手机可能正好在最后一秒成功
  if (Date.now() > deadline) phase.value = 'expired';
  else schedule();
}

async function start() {
  if (busy.value) return;
  stop();
  round += 1;
  misses = 0;
  offline.value = false;
  stuck.value = false;
  failure.value = null;
  phase.value = 'loading';
  qr.value = '';
  const ok = await run(async () => {
    const data = await createBindTicket();
    qr.value = await renderQr(data.url);
    ticket = data.ticket;
    deadline = Date.now() + (Number(data.expires_in) || 600) * 1000;
  });
  if (!alive) return;
  phase.value = ok ? 'waiting' : 'error';
  if (ok) schedule();
}

onMounted(() => {
  if (phase.value !== 'blocked') start();
});
// 切到别的页签时不用一直问；切回来接着问
onDeactivated(() => {
  alive = false;
  stop();
});
onActivated(() => {
  if (alive) return;
  alive = true;
  if (phase.value === 'waiting' || phase.value === 'scanned') schedule();
  else if (phase.value === 'loading') start();
});
onBeforeUnmount(() => {
  alive = false;
  stop();
});
</script>

<template>
  <StepFrame
    v-if="phase === 'blocked'"
    title="自动登录这次先不开"
    lead="第 3 步跳过了，微信不允许自动登录。别的都不受影响。"
  >
    <div class="wxb-note" data-test="scan-blocked">
      <p>员工现在就能从公众号菜单进来，用手机号和密码登录。</p>
      <p>以后公众号换成已认证的服务号，再回来做第 3 步就行。</p>
    </div>
    <template #footer>
      <ElButton type="primary" size="large" data-test="primary" @click="emit('exit')">
        好的，先用到这里
      </ElButton>
      <ElButton size="large" text @click="emit('goto', 3)">现在去做第 3 步</ElButton>
    </template>
  </StepFrame>

  <StepFrame
    v-else
    title="用微信扫一扫，看看通不通"
    lead="用您自己的微信扫右边的二维码。手机显示“成功”后，这里会自动变成“已完成”。"
  >
    <ol class="wxb-todo">
      <li><p>拿出手机打开微信，点右上角的“+”，选“扫一扫”。</p></li>
      <li><p>扫右边的二维码，等手机上出现“成功”。</p></li>
      <li><p>回来看电脑，不用点任何按钮。</p></li>
    </ol>
    <p v-if="!needNew" class="wxb-live" :class="`is-${phase}`" role="status" data-test="scan-status">
      <i></i>
      {{ statusText }}
    </p>
    <p v-if="offline && !needNew" class="wxb-todo__error">网络不太稳定，正在自动重试，不用刷新。</p>
    <div v-if="phase === 'expired'" class="wxb-note wxb-note--warn" data-test="scan-expired">
      <p>
        二维码过期了（一张只能用 10 分钟）。点「换一张二维码」再扫一次，前面的步骤不用重做。
      </p>
    </div>
    <ProblemBox v-else-if="needNew && shownProblem" :problem="shownProblem" retry="换一张二维码" />
    <div v-if="stuck && phase === 'scanned'" class="wxb-note wxb-note--warn" data-test="scan-stuck">
      <p>
        如果手机上显示“redirect_uri 参数错误”，多半是第 3 步的“网页授权域名”没有保存成功，或者填错了。
      </p>
      <ElButton @click="emit('goto', 3)">回到第 3 步检查</ElButton>
    </div>
    <div v-if="needNew && fixStep" class="wxb-inline-actions">
      <ElButton data-test="goto-fix" @click="emit('goto', fixStep)">
        回到第 {{ fixStep }} 步检查
      </ElButton>
    </div>
    <p v-if="bind.account_kind !== 'service'" class="wxb-todo__hint">
      如果一直不成功，多半是公众号类型不支持。不影响使用，员工照样能从菜单进来，只是要自己登录。
    </p>
    <template #side>
      <div class="wxb-scan" :class="{ 'is-stale': needNew }">
        <img v-if="qr" :src="qr" alt="测试二维码" data-test="scan-qr" />
        <div v-if="phase === 'scanned' || phase === 'success'" class="wxb-scan__mask">
          <ElIcon><CircleCheckFilled /></ElIcon>
          {{ phase === 'success' ? '成功' : '已扫码' }}
        </div>
        <div v-else-if="needNew" class="wxb-scan__mask">
          {{ phase === 'expired' ? '已过期' : '这张不能用了' }}
        </div>
        <div v-else-if="!qr" class="wxb-scan__mask">正在生成…</div>
      </div>
    </template>
    <template #footer>
      <ElButton
        v-if="needNew"
        type="primary"
        size="large"
        :loading="busy"
        data-test="primary"
        @click="start"
      >
        换一张二维码
      </ElButton>
      <ElButton size="large" text @click="emit('back')">上一步</ElButton>
      <ElButton size="large" text @click="emit('exit')">先不试，以后再说</ElButton>
    </template>
  </StepFrame>
</template>
