<?php

namespace App\Speech;

/**
 * 浏览器送来的一段录音：只收 16 kHz、16 位、单声道、不压缩的 WAV（前端录音器固定产出这一种）。
 *
 * 时长是这里按音频数据的字节数算出来的（每秒 32000 字节），不信浏览器报的数 —— 计费用的就是这个时长。
 * 发给识别服务的是按同一段数据重新拼的标准 WAV（44 字节文件头 + 数据），和计时用的是同一份，
 * 文件里多带的块、文件头里写错的长度都不会让「算的时长」和「识别的内容」对不上。
 */
final class WavAudio
{
    public const SAMPLE_RATE = 16000;

    private const BYTES_PER_SECOND = self::SAMPLE_RATE * 2;

    private function __construct(
        /** 标准 WAV（文件头 + 数据） */
        public readonly string $bytes,
        public readonly float $seconds,
    ) {}

    /** @throws SpeechException */
    public static function fromBase64(string $base64): self
    {
        $base64 = trim($base64);
        // 允许带 data:audio/wav;base64, 前缀
        if (str_starts_with($base64, 'data:') && ($comma = strpos($base64, ',')) !== false) {
            $base64 = substr($base64, $comma + 1);
        }
        $raw = base64_decode($base64, true);
        if ($raw === false || $raw === '') {
            throw SpeechException::badAudio('录音数据不完整，请再说一遍。');
        }

        return self::fromBytes($raw);
    }

    /** @throws SpeechException */
    public static function fromBytes(string $raw): self
    {
        $len = strlen($raw);
        if ($len < 44 || substr($raw, 0, 4) !== 'RIFF' || substr($raw, 8, 4) !== 'WAVE') {
            throw SpeechException::badAudio('录音格式不对（需要 WAV）。');
        }

        $fmt = null;
        $data = null;
        $pos = 12;
        while ($pos + 8 <= $len) {
            $id = substr($raw, $pos, 4);
            $size = unpack('V', substr($raw, $pos + 4, 4))[1];
            $body = $pos + 8;
            if ($id === 'fmt ') {
                if ($size < 16 || $body + 16 > $len) {
                    break;
                }
                $fmt = unpack('vformat/vchannels/Vrate/Vbyterate/valign/vbits', substr($raw, $body, 16));
            } elseif ($id === 'data') {
                // 边录边写的文件头里长度可能是 0 或 0xFFFFFFFF：以实际剩下的字节数为准
                $data = substr($raw, $body, min($size, $len - $body) ?: $len - $body);
                break;
            }
            $pos = $body + $size + ($size & 1);
        }

        if ($fmt === null || $data === null) {
            throw SpeechException::badAudio('录音格式不对（文件不完整）。');
        }
        if ((int) $fmt['format'] !== 1 || (int) $fmt['channels'] !== 1 || (int) $fmt['rate'] !== self::SAMPLE_RATE || (int) $fmt['bits'] !== 16) {
            throw SpeechException::badAudio('录音格式不对（需要 16 kHz、16 位、单声道）。');
        }
        if (strlen($data) % 2 === 1) {
            $data = substr($data, 0, -1);
        }
        if ($data === '') {
            throw SpeechException::badAudio('录音是空的，请再说一遍。');
        }

        return new self(self::wrap($data), strlen($data) / self::BYTES_PER_SECOND);
    }

    /** 给一段 PCM 数据拼上标准 WAV 文件头 */
    public static function wrap(string $pcm): string
    {
        $n = strlen($pcm);

        return 'RIFF'.pack('V', 36 + $n).'WAVE'
            .'fmt '.pack('VvvVVvv', 16, 1, 1, self::SAMPLE_RATE, self::BYTES_PER_SECOND, 2, 16)
            .'data'.pack('V', $n).$pcm;
    }
}
