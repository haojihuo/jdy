/**
 * 语音输入的「分句」：把麦克风来的连续声音切成一句一句，每句一个 WAV 发给服务端识别。
 *
 * 为什么在浏览器里切：服务端用的是一句话识别（一段最长 60 秒），用量按每段录音的时长记；
 * 停顿、没人说话的时间不录进去，就不计时。
 *
 * 这个文件不碰浏览器的接口（麦克风在 recorder.ts），纯计算，方便单独验证。
 */

/** 服务端只收 16 kHz、16 位、单声道 */
export const TARGET_RATE = 16000;

/** 一帧 20 毫秒 */
export const FRAME_SAMPLES = 320;
const FRAMES_PER_SECOND = TARGET_RATE / FRAME_SAMPLES;

export interface SegmenterOptions {
  /** 停顿多久算一句说完（秒） */
  pauseSeconds: number;
  /** 一句已经说了这么久以后，短一点的停顿也切（秒） */
  longSeconds: number;
  /** 上面那种情况下的停顿（秒） */
  longPauseSeconds: number;
  /** 一句最长多少秒，到了不管停没停都切（服务端上限 60 秒，留余量） */
  maxSeconds: number;
  /** 有声的部分不到这么长的不要（咳嗽、敲键盘、关门） */
  minVoicedSeconds: number;
  /** 句子前面多带多少秒（开头的轻音别被切掉） */
  preRollSeconds: number;
  /** 句子后面留多少秒的静音 */
  tailSeconds: number;
  /** 连续这么久没人说话，告诉外面一声（秒） */
  idleSeconds: number;
}

export const DEFAULT_SEGMENTER_OPTIONS: SegmenterOptions = {
  pauseSeconds: 0.8,
  longSeconds: 20,
  longPauseSeconds: 0.3,
  maxSeconds: 45,
  minVoicedSeconds: 0.24,
  preRollSeconds: 0.3,
  tailSeconds: 0.2,
  idleSeconds: 25,
};

export interface SegmenterHooks {
  /** 切出一句（16 kHz 的采样，-1～1） */
  onSegment: (pcm: Float32Array) => void;
  /** 0～1 的音量，每帧一次 */
  onLevel?: (level: number) => void;
  onSpeaking?: (speaking: boolean) => void;
  /** 很久没人说话（只报一次，再有人说话后重新计） */
  onIdle?: () => void;
}

/** 有声的最低门槛（约 -38 dBFS）；环境越吵门槛越高，但不超过正常说话的音量 */
const MIN_THRESHOLD = 0.012;
const MAX_THRESHOLD = 0.08;

export class SpeechSegmenter {
  private readonly opts: SegmenterOptions;
  private readonly hooks: SegmenterHooks;

  /** 不满一帧的零头 */
  private rest = new Float32Array(FRAME_SAMPLES);
  private restLen = 0;

  private preRoll: Float32Array[] = [];
  private frames: Float32Array[] = [];
  private speaking = false;
  /** 开始说话前连续有声的帧数（两帧才算，防单帧的噪声） */
  private onset = 0;
  private voiced = 0;
  private silent = 0;
  private idle = 0;
  /** 对环境噪声的估计 */
  private noise = 0.004;
  private level = 0;

  constructor(hooks: SegmenterHooks, opts: Partial<SegmenterOptions> = {}) {
    this.hooks = hooks;
    this.opts = { ...DEFAULT_SEGMENTER_OPTIONS, ...opts };
  }

  /** 喂 16 kHz 的采样，长度随意 */
  push(samples: Float32Array): void {
    let offset = 0;
    while (offset < samples.length) {
      const take = Math.min(FRAME_SAMPLES - this.restLen, samples.length - offset);
      this.rest.set(samples.subarray(offset, offset + take), this.restLen);
      this.restLen += take;
      offset += take;
      if (this.restLen === FRAME_SAMPLES) {
        this.frame(this.rest);
        this.rest = new Float32Array(FRAME_SAMPLES);
        this.restLen = 0;
      }
    }
  }

  /** 不录了：正在说的这一句收尾送出去 */
  flush(): void {
    if (this.speaking) this.cut(false);
  }

  private frame(f: Float32Array): void {
    let sum = 0;
    for (let i = 0; i < f.length; i += 1) sum += f[i] * f[i];
    const rms = Math.sqrt(sum / f.length);

    const threshold = Math.min(MAX_THRESHOLD, Math.max(MIN_THRESHOLD, this.noise * 3.5));
    const loud = rms > threshold;
    // 只拿没人说话的帧估计环境噪声
    if (!loud) this.noise = Math.min(0.05, this.noise * 0.95 + rms * 0.05);

    this.level = Math.max(Math.min(1, rms * 6), this.level * 0.8);
    this.hooks.onLevel?.(this.level);

    if (!this.speaking) {
      this.preRoll.push(f);
      const keep = Math.round(this.opts.preRollSeconds * FRAMES_PER_SECOND);
      if (this.preRoll.length > keep) this.preRoll.shift();
      this.onset = loud ? this.onset + 1 : 0;
      if (this.onset >= 2) {
        this.speaking = true;
        this.frames = this.preRoll;
        this.preRoll = [];
        this.voiced = this.onset;
        this.silent = 0;
        this.idle = 0;
        this.hooks.onSpeaking?.(true);
        return;
      }
      this.idle += 1;
      if (this.idle === Math.round(this.opts.idleSeconds * FRAMES_PER_SECOND)) this.hooks.onIdle?.();
      return;
    }

    this.frames.push(f);
    if (loud) {
      this.voiced += 1;
      this.silent = 0;
    } else {
      this.silent += 1;
    }

    const seconds = this.frames.length / FRAMES_PER_SECOND;
    const pause = seconds >= this.opts.longSeconds ? this.opts.longPauseSeconds : this.opts.pauseSeconds;
    if (this.silent >= Math.round(pause * FRAMES_PER_SECOND)) this.cut(false);
    else if (seconds >= this.opts.maxSeconds) this.cut(true);
  }

  /**
   * 切出一句。
   * @param midSpeech 说到一半被长度上限切开：接着算在说话，下一句从这里直接续上，不丢音
   */
  private cut(midSpeech: boolean): void {
    const tail = Math.round(this.opts.tailSeconds * FRAMES_PER_SECOND);
    const drop = Math.max(0, this.silent - tail);
    const frames = drop > 0 ? this.frames.slice(0, this.frames.length - drop) : this.frames;
    const voiced = this.voiced;

    this.frames = [];
    this.voiced = 0;
    this.silent = 0;
    this.onset = 0;
    if (!midSpeech) {
      this.speaking = false;
      this.idle = 0;
      this.preRoll = [];
      this.hooks.onSpeaking?.(false);
    }

    if (voiced < Math.round(this.opts.minVoicedSeconds * FRAMES_PER_SECOND)) return;

    const pcm = new Float32Array(frames.length * FRAME_SAMPLES);
    frames.forEach((f, i) => pcm.set(f, i * FRAME_SAMPLES));
    this.hooks.onSegment(pcm);
  }
}

/**
 * 把麦克风的采样率（一般 44.1 / 48 kHz）降到 16 kHz。
 * 每个输出采样取它盖住的那几个输入采样的平均值（顺带滤掉高频，够语音识别用）；一块一块喂，零头留到下一块。
 */
export class Downsampler {
  private readonly ratio: number;
  private pos = 0;
  private acc = 0;
  private count = 0;
  private last = 0;

  constructor(inputRate: number, outputRate: number = TARGET_RATE) {
    this.ratio = inputRate > 0 ? inputRate / outputRate : 1;
  }

  push(input: Float32Array): Float32Array {
    const out = new Float32Array(Math.ceil(input.length / this.ratio) + 2);
    let n = 0;
    for (let i = 0; i < input.length; i += 1) {
      this.acc += input[i];
      this.count += 1;
      this.pos += 1;
      // 输入采样率比 16 kHz 还低时（个别蓝牙耳机 8 kHz），一个输入采样要出不止一个输出
      while (this.pos >= this.ratio) {
        if (this.count > 0) this.last = this.acc / this.count;
        out[n] = this.last;
        n += 1;
        this.acc = 0;
        this.count = 0;
        this.pos -= this.ratio;
      }
    }
    return out.subarray(0, n);
  }
}

/** -1～1 的采样 → 16 kHz、16 位、单声道的 WAV 文件 */
export function encodeWav(pcm: Float32Array): Uint8Array {
  const dataBytes = pcm.length * 2;
  const bytes = new Uint8Array(44 + dataBytes);
  const view = new DataView(bytes.buffer);
  const ascii = (offset: number, text: string) => {
    for (let i = 0; i < text.length; i += 1) view.setUint8(offset + i, text.charCodeAt(i));
  };
  ascii(0, 'RIFF');
  view.setUint32(4, 36 + dataBytes, true);
  ascii(8, 'WAVE');
  ascii(12, 'fmt ');
  view.setUint32(16, 16, true);
  view.setUint16(20, 1, true); // PCM
  view.setUint16(22, 1, true); // 单声道
  view.setUint32(24, TARGET_RATE, true);
  view.setUint32(28, TARGET_RATE * 2, true); // 每秒字节数
  view.setUint16(32, 2, true); // 每个采样的字节数
  view.setUint16(34, 16, true);
  ascii(36, 'data');
  view.setUint32(40, dataBytes, true);
  for (let i = 0; i < pcm.length; i += 1) {
    const s = Math.max(-1, Math.min(1, pcm[i]));
    view.setInt16(44 + i * 2, Math.round(s < 0 ? s * 0x8000 : s * 0x7fff), true);
  }
  return bytes;
}

export function toBase64(bytes: Uint8Array): string {
  let binary = '';
  const step = 0x8000;
  for (let i = 0; i < bytes.length; i += step) {
    binary += String.fromCharCode(...bytes.subarray(i, i + step));
  }
  return btoa(binary);
}
