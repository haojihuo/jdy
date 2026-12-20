<?php

namespace App\Domain\Attachments;

use Illuminate\Database\Eloquent\Model;

/**
 * studio 对话框上传的附件（表 ai_session_attachments，契约 17 · A5）。
 *
 * @property int $id
 * @property int $company_id
 * @property int $session_id
 * @property ?int $user_id
 * @property ?int $message_id 随哪条消息发出去的；null = 还没发送
 * @property string $kind
 * @property string $filename
 * @property string $ext
 * @property ?string $mime
 * @property int $size_bytes
 * @property ?string $sha256
 * @property string $storage_path
 * @property string $status
 * @property ?array $digest_json
 * @property ?string $extract_text
 * @property ?string $extractor
 * @property ?string $endpoint
 * @property ?string $model
 * @property ?string $error
 */
class AiSessionAttachment extends Model
{
    public const KIND_IMAGE = 'image';

    public const KIND_DOCUMENT = 'document';

    /** 用户粘贴的长文字（前端转成附件）。本地保存原文，不经外部文件接口 */
    public const KIND_PASTE = 'paste';

    /** 卡片用得到的列：不含 extract_text（正文可能有几万字，列消息时不该全捞出来） */
    public const CARD_COLUMNS = [
        'id', 'company_id', 'session_id', 'user_id', 'message_id', 'kind', 'filename', 'ext', 'size_bytes', 'status',
        'error', 'extractor', 'model', 'digest_json', 'created_at', 'updated_at',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    protected $table = 'ai_session_attachments';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'session_id' => 'integer',
        'user_id' => 'integer',
        'message_id' => 'integer',
        'size_bytes' => 'integer',
        'digest_json' => 'array',
    ];

    /** 还没有识别结果（成功或失败都算有结果） */
    public function isUnfinished(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_PROCESSING], true);
    }

    /** 给前端的卡片（不带正文和存储路径） */
    public function toCard(): array
    {
        $d = (array) ($this->digest_json ?? []);

        return [
            'id' => $this->id,
            'session_id' => $this->session_id,
            'message_id' => $this->message_id,
            'kind' => $this->kind,
            'filename' => $this->filename,
            'ext' => $this->ext,
            'size' => $this->size_bytes,
            'size_bytes' => $this->size_bytes,
            'status' => $this->status,
            'error' => $this->error,
            'extractor' => $this->extractor,
            'model' => $this->model,
            'digest' => $this->status === self::STATUS_DONE ? [
                'summary' => (string) ($d['summary'] ?? ''),
                'forms' => array_values((array) ($d['forms'] ?? [])),
                'tables' => array_values((array) ($d['tables'] ?? [])),
                'flows' => array_values((array) ($d['flows'] ?? [])),
                'pages' => array_values((array) ($d['pages'] ?? [])),
                // 粘贴的文字摘要里放的就是原文，卡片上不带（要看走 /attachments/{a}/text）
                'notes' => $this->kind === self::KIND_PASTE ? [] : array_values((array) ($d['notes'] ?? [])),
            ] : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ] + ($this->kind === self::KIND_PASTE ? ['chars' => (int) ($d['chars'] ?? 0)] : []);
    }
}
