import { Downsampler, SpeechSegmenter, TARGET_RATE, encodeWav, toBase64 } from './segmenter';

/**
 * 语音输入的录音：开麦克风 → 降到 16 kHz → 交给 SpeechSegmenter 切句 → 每句一个 WAV（base64）回调出去。
 *
 * 用 ScriptProcessorNode 取采样：它在所有浏览器里都有，不用额外加载脚本文件（AudioWorklet 要单独的模块文件）。
 * 录音只在内存里过一遍，切出来的句子交给调用方，这里不留。
 */

export type VoiceRecorderFailure =
  /** 页面不是 HTTPS（或浏览器太老），浏览器不给录音 */
  | 'insecure'
  | 'unsupported'
  /** 用户或系统没给麦克风权限 */
  | 'denied'
  | 'no-device'
  /** 麦克风被别的程序占着 / 打不开 */
  | 'busy'
  | 'unknown';

export class VoiceRecorderError extends Error {
  readonly reason: VoiceRecorderFailure;

  constructor(reason: VoiceRecorderFailure) {
    super(`voice recorder: ${reason}`);
    this.name = 'VoiceRecorderError';
    this.reason = reason;
  }
}

export interface VoiceSegment {
  /** 16 kHz、16 位、单声道 WAV 的 base64 */
  audio: string;
  seconds: number;
}

export interface VoiceRecorderHandlers {
  onSegment: (segment: VoiceSegment) => void;
  onLevel?: (level: number) => void;
  onSpeaking?: (speaking: boolean) => void;
  /** 很久没人说话 */
  onIdle?: () => void;
  /** 麦克风中途断了（拔了耳机、系统收回了权限） */
  onLost?: () => void;
}

function failureOf(error: unknown): VoiceRecorderFailure {
  const name = error instanceof Error ? error.name : '';
  if (name === 'NotAllowedError' || name === 'SecurityError' || name === 'PermissionDeniedError') return 'denied';
  if (name === 'NotFoundError' || name === 'DevicesNotFoundError' || name === 'OverconstrainedError') return 'no-device';
  if (name === 'NotReadableError' || name === 'TrackStartError' || name === 'AbortError') return 'busy';
  return 'unknown';
}

type AudioContextCtor = typeof AudioContext;

function audioContextCtor(): AudioContextCtor | null {
  const w = window as unknown as { AudioContext?: AudioContextCtor; webkitAudioContext?: AudioContextCtor };
  return w.AudioContext ?? w.webkitAudioContext ?? null;
}

/** 这个浏览器、这个页面能不能录音（不弹权限框） */
export function voiceRecorderSupport(): VoiceRecorderFailure | null {
  if (typeof window === 'undefined') return 'unsupported';
  if (!navigator.mediaDevices?.getUserMedia) return window.isSecureContext === false ? 'insecure' : 'unsupported';
  if (!audioContextCtor()) return 'unsupported';
  return null;
}

let activeStop: (() => void) | null = null;

/**
 * 同一时间只让一个输入框在听：登记自己的「停」，正在听的那个先被停掉。
 * @returns 「我不听了」——只在登记的还是自己时才清掉
 */
export function claimMicrophone(stop: () => void): () => void {
  const previous = activeStop;
  activeStop = stop;
  previous?.();
  return () => {
    if (activeStop === stop) activeStop = null;
  };
}

export class VoiceRecorder {
  private readonly handlers: VoiceRecorderHandlers;
  private stream: MediaStream | null = null;
  private context: AudioContext | null = null;
  private source: MediaStreamAudioSourceNode | null = null;
  private processor: ScriptProcessorNode | null = null;
  private sink: GainNode | null = null;
  private segmenter: SpeechSegmenter | null = null;
  private stopped = false;

  constructor(handlers: VoiceRecorderHandlers) {
    this.handlers = handlers;
  }

  /** 开始录。失败抛 VoiceRecorderError；权限框还开着时被 stop() 了就悄悄结束。 */
  async start(): Promise<void> {
    const unsupported = voiceRecorderSupport();
    if (unsupported) throw new VoiceRecorderError(unsupported);

    let stream: MediaStream;
    try {
      stream = await navigator.mediaDevices.getUserMedia({
        audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true },
        video: false,
      });
    } catch (error) {
      throw new VoiceRecorderError(failureOf(error));
    }
    if (this.stopped) {
      stream.getTracks().forEach((t) => t.stop());
      return;
    }
    this.stream = stream;

    try {
      const Ctor = audioContextCtor() as AudioContextCtor;
      const context = new Ctor();
      this.context = context;
      if (context.state === 'suspended') await context.resume().catch(() => undefined);

      const down = new Downsampler(context.sampleRate, TARGET_RATE);
      const segmenter = new SpeechSegmenter({
        onSegment: (pcm) => this.handlers.onSegment({ audio: toBase64(encodeWav(pcm)), seconds: pcm.length / TARGET_RATE }),
        onLevel: (level) => this.handlers.onLevel?.(level),
        onSpeaking: (speaking) => this.handlers.onSpeaking?.(speaking),
        onIdle: () => this.handlers.onIdle?.(),
      });
      this.segmenter = segmenter;

      const source = context.createMediaStreamSource(stream);
      const processor = context.createScriptProcessor(4096, 1, 1);
      // 处理节点要接到输出上才会被驱动；中间垫一个音量为 0 的节点，免得把麦克风的声音放出来
      const sink = context.createGain();
      sink.gain.value = 0;
      processor.onaudioprocess = (event) => {
        if (this.stopped) return;
        segmenter.push(down.push(event.inputBuffer.getChannelData(0)));
      };
      source.connect(processor);
      processor.connect(sink);
      sink.connect(context.destination);
      this.source = source;
      this.processor = processor;
      this.sink = sink;

      stream.getAudioTracks().forEach((track) => {
        track.addEventListener('ended', () => {
          if (!this.stopped) this.handlers.onLost?.();
        });
      });
    } catch (error) {
      this.release();
      throw error instanceof VoiceRecorderError ? error : new VoiceRecorderError('unknown');
    }
    if (this.stopped) this.release();
  }

  /**
   * 停止录音并放开麦克风。
   * @param flush 正在说的这一句要不要收尾送出去（用户点「完成」时要；出错中止时不要）
   */
  stop(flush = true): void {
    if (this.stopped) return;
    if (flush) this.segmenter?.flush();
    this.stopped = true;
    this.release();
  }

  private release(): void {
    if (this.processor) this.processor.onaudioprocess = null;
    [this.source, this.processor, this.sink].forEach((node) => {
      try {
        node?.disconnect();
      } catch {
        // 已经断开
      }
    });
    this.stream?.getTracks().forEach((t) => t.stop());
    const context = this.context;
    if (context && context.state !== 'closed') context.close().catch(() => undefined);
    this.source = null;
    this.processor = null;
    this.sink = null;
    this.stream = null;
    this.context = null;
    this.segmenter = null;
  }
}
