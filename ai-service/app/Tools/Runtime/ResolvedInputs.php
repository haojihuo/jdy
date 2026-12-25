<?php

namespace App\Tools\Runtime;

/**
 * 入参解析结果：文本部分（已展平成人读得懂的「名称：值」）与图片部分（已取成 base64）分开，
 * 便于组多模态消息，也便于算摘要（inputs_digest）。
 */
final class ResolvedInputs
{
    /**
     * @param  array<string, mixed>  $values  key → 规整后的值（表、记录等保留结构）
     * @param  array<string, string>  $texts  key → 展平后的文字（给模型 / 模板替换）
     * @param  list<array{key: string, label: string, mime: string, base64: string, bytes: int, source: string}>  $images
     * @param  list<string>  $warnings
     */
    public function __construct(
        public readonly array $values,
        public readonly array $texts,
        public readonly array $images,
        public readonly array $warnings = [],
    ) {}

    public function hasImages(): bool
    {
        return $this->images !== [];
    }

    public function text(string $key): string
    {
        return $this->texts[$key] ?? '';
    }

    /** 用于运行记录的输入摘要（不存原图 / 原文，只存可比对的指纹） */
    public function digest(): string
    {
        $parts = [];
        foreach ($this->texts as $k => $t) {
            // 扩展中心开着：像密钥的不进运行记录
            $parts[] = $k.'='.mb_substr(\App\Extensions\ExtName::enabled() ? \App\Extensions\SecretScanner::mask($t) : $t, 0, 120);
        }
        foreach ($this->images as $img) {
            $parts[] = $img['key'].'=image:'.$img['bytes'].'B:'.substr(sha1($img['base64']), 0, 12);
        }

        return mb_substr(implode(' | ', $parts), 0, 1000);
    }
}
