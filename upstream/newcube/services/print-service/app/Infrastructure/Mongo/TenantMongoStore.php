<?php

namespace App\Infrastructure\Mongo;

/**
 * 租户打印模板 Mongo 存储契约。
 *
 * 生产环境由 TenantMongoWriter 实现；单元测试可使用内存 Fake，避免连接真实 MongoDB。
 */
interface TenantMongoStore
{
    /**
     * @param  array<string, mixed>  $document
     */
    public function insertDocument(string $databaseName, string $collection, array $document): string;

    public function deleteById(string $databaseName, string $objectIdHex, string $collection): void;

    /**
     * @param  array<string, mixed>  $setFields
     */
    public function updateById(string $databaseName, string $collection, string $objectIdHex, array $setFields): void;

    /**
     * @param  array<string, mixed>  $document
     */
    public function replaceById(string $databaseName, string $collection, string $objectIdHex, array $document): void;

    /**
     * @return array<string, mixed>|null
     */
    public function findOneById(string $databaseName, string $collection, string $objectIdHex): ?array;

    /**
     * @return array<string, mixed>|null
     */
    public function findOneRawById(string $databaseName, string $collection, string $objectIdHex): ?array;
}
