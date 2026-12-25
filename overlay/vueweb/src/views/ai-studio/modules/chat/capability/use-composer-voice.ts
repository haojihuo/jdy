import { onBeforeUnmount, ref } from 'vue';
import { ElMessage } from 'element-plus';
import {
  fetchSpeechStatus,
  forgetSpeechStatus,
  recognizeSpeech,
  resolveSpeechError,
} from '@/service/api/voice-input';
import { handleBillingError } from '@/components/billing/billing-guard';
import {
  VoiceRecorder,
  VoiceRecorderError,
  type VoiceRecorderFailure,
  claimMicrophone,
  voiceRecorderSupport,
} from '@/views/voice-input/runtime/recorder';
import { extName } from '@/utils/ext-name';

/** 输入框的语音输入：说一句转一句，接在光标处。录音、识别、计量都用表单语音输入那一套。 */

const MAX_SECONDS = 300;
const WHY: Record<VoiceRecorderFailure, string> = {
  insecure: '当前页面不是安全连接（HTTPS），浏览器不允许使用麦克风。',
  unsupported: '这个浏览器不支持录音，请换用新版的 Chrome、Edge 或 Safari。',
  denied: '没有麦克风权限。请点浏览器地址栏左侧的图标，允许本站使用麦克风后再试。',
  'no-device': '没有找到麦克风，请接好麦克风后再试。',
  busy: '麦克风打不开，可能正被别的程序占用。',
  unknown: '麦克风打不开，请稍后再试。',
};

export function useComposerVoice(write: (text: string) => void) {
  const state = ref<'idle' | 'starting' | 'listening' | 'finishing'>('idle');
  let rec: VoiceRecorder | null = null;
  let release: (() => void) | null = null;
  let timer: number | undefined;
  let chain: Promise<void> = Promise.resolve();
  let run = 0;

  function close(flush: boolean) {
    window.clearTimeout(timer);
    const r = rec;
    rec = null;
    release?.();
    release = null;
    r?.stop(flush);
  }

  function stop(message?: string) {
    if (state.value === 'idle' || state.value === 'finishing') return;
    const mine = run;
    close(true);
    state.value = 'finishing';
    void chain.finally(() => {
      if (mine === run) state.value = 'idle';
    });
    if (message) ElMessage.info(message);
  }

  function abort(message?: string) {
    run += 1;
    close(false);
    state.value = 'idle';
    if (message) ElMessage.warning(message);
  }

  async function recognize(audio: string, mine: number) {
    if (mine !== run) return;
    const key = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
    try {
      const r = await recognizeSpeech(audio, { field_label: 'AI 工作台输入框' }, key);
      if (r.billed) forgetSpeechStatus();
      if (mine === run && r.text.trim()) write(r.text.trim());
    } catch (error) {
      if (mine !== run) return;
      if (handleBillingError(error)) abort();
      else {
        const body = resolveSpeechError(error);
        if (body?.code !== 'SPEECH_BAD_AUDIO')
          abort(body?.message || '语音识别暂时不可用，请稍后再试。');
      }
    }
  }

  async function start() {
    if (state.value !== 'idle') return;
    const no = voiceRecorderSupport();
    if (no) {
      ElMessage.warning(WHY[no]);
      return;
    }
    run += 1;
    const mine = run;
    state.value = 'starting';
    try {
      const s = await fetchSpeechStatus();
      if (!s.configured || !s.consent_ok) {
        abort(
          s.configured
            ? `企业还没有授权使用语音识别，请管理员在「${extName.center} → 外部 AI 授权」里开启。`
            : '语音输入还没有开通，请联系管理员。',
        );
        return;
      }
    } catch (error) {
      if (handleBillingError(error)) {
        abort();
        return;
      }
      // 问不到不拦，以识别时的回答为准
    }
    if (mine !== run) return;
    release = claimMicrophone(() => stop());
    const r = new VoiceRecorder({
      onSegment: (seg) => {
        chain = chain.then(() => recognize(seg.audio, mine));
      },
      onIdle: () => stop('一直没有听到声音，语音输入已停止。'),
      onLost: () => stop('麦克风断开了，语音输入已停止。'),
    });
    rec = r;
    try {
      await r.start();
    } catch (error) {
      if (mine === run) abort(WHY[error instanceof VoiceRecorderError ? error.reason : 'unknown']);
      return;
    }
    if (rec !== r) return;
    state.value = 'listening';
    timer = window.setTimeout(() => stop('一次最长 5 分钟，已自动停止。'), MAX_SECONDS * 1000);
  }

  onBeforeUnmount(() => abort());
  return { state, start, stop };
}
