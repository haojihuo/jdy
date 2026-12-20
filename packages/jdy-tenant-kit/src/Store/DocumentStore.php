<?php

namespace Jdy2\TenantKit\Store;

/**
 * 租户 Mongo 库的最小抽象（表单定义正文、打印模板正文）。
 * 文档的 _id 一律以 24 位十六进制字符串进出：克隆时原样保留 ObjectId，比对时也按字符串比。
 */
interface DocumentStore
{
    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>> _id => 文档（不含 _id 以外的类型转换）
     */
    public function findByIds(string $collection, array $ids): array;

    /** @param list<array<string, mixed>> $docs 每个都带 _id（十六进制串） */
    public function insertMany(string $collection, array $docs): void;

    /** @return string 新文档 _id */
    public function insertOne(string $collection, array $doc): string;

    public function replaceOne(string $collection, string $id, array $doc): void;

    public function deleteByIds(string $collection, array $ids): void;
}
