<?php

/*
 * 语音转文字（表单输入框的「语音输入」）。
 *
 * 浏览器把一小段一小段的录音（16 kHz、16 位、单声道的 WAV，一段最长 60 秒）发过来，这里交给腾讯云「一句话识别」
 * （asr.tencentcloudapi.com / SentenceRecognition），识别出的文字回给浏览器，时长按「分钟」记进 billing 的计量项 asr_minutes。
 *
 * 密钥只放 .env（TENCENT_ASR_SECRET_ID / TENCENT_ASR_SECRET_KEY），不进任何接口的回包、不进日志；
 * 没单独配时用证照识别的那一对（TENCENT_OCR_*，同一个腾讯云账号开通了语音识别就能用）。两边都没配 = 功能没开通。
 */
return [
    'asr' => [
        'secret_id' => trim((string) (env('TENCENT_ASR_SECRET_ID') ?: env('TENCENT_OCR_SECRET_ID', ''))),
        'secret_key' => trim((string) (env('TENCENT_ASR_SECRET_KEY') ?: env('TENCENT_OCR_SECRET_KEY', ''))),
        // 一句话识别不要求地域；填了才带 X-TC-Region
        'region' => trim((string) env('TENCENT_ASR_REGION', '')),
        // 引擎：16k_zh 普通话、16k_zh-PY 中英粤、16k_en 英语、16k_yue 粤语……（腾讯云文档 EngSerViceType）
        'engine' => trim((string) env('TENCENT_ASR_ENGINE', '16k_zh')) ?: '16k_zh',
        'timeout' => (int) env('TENCENT_ASR_TIMEOUT', 20),
        // 数字转写：0 中文数字，1 按场景转成阿拉伯数字
        'convert_num' => (int) env('TENCENT_ASR_CONVERT_NUM', 1),
        // 语气词（嗯、啊）：0 不过滤，1 过滤一部分，2 都过滤
        'filter_modal' => (int) env('TENCENT_ASR_FILTER_MODAL', 1),
    ],

    // billing 的计量项（FLOW，单位分钟）
    'meter' => 'asr_minutes',

    // 一段录音的时长范围（秒）。上限 60 是腾讯云一句话识别的硬限制，不能调大
    'min_seconds' => (float) env('SPEECH_MIN_SECONDS', 0.3),
    'max_seconds' => min(60.0, (float) env('SPEECH_MAX_SECONDS', 60)),

    // 频率上限（每分钟的段数）：正常说话一分钟也就十来段
    'rate' => [
        'per_user_per_minute' => (int) env('SPEECH_RATE_PER_USER', 40),
        'per_company_per_minute' => (int) env('SPEECH_RATE_PER_COMPANY', 600),
    ],

    /*
     * 录音要发到腾讯云，属于「数据外发」：默认和 AI 小工具一样，要企业超级管理员在「AI 小工具 → 外部 AI 授权」里
     * 打开「使用外部 AI 服务」才能用（限定了服务商名单的还要勾上腾讯云语音识别）。设成 false 则不看授权。
     */
    'require_consent' => filter_var(env('SPEECH_REQUIRE_CONSENT', true), FILTER_VALIDATE_BOOL),
    'consent_provider' => 'tencent-asr',

    // 同一段录音重发（网络抖动时浏览器会带着同一个 Idempotency-Key 再发一次）：这么久以内直接回上次的结果，不重复识别、不重复计时
    'replay_seconds' => (int) env('SPEECH_REPLAY_SECONDS', 600),
];
