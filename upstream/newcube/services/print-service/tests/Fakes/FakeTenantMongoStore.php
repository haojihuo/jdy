<?php

namespace Tests\Fakes;

use App\Infrastructure\Mongo\TenantMongoStore;

/**
 * 测试专用的内存 Mongo 存储，不建立真实 MongoDB 连接。
 */
class FakeTenantMongoStore implements TenantMongoStore
{
    /** @var array<string, array<string, mixed>> */
    private array $documents = [];

    private int $sequence = 0;

    /**
     * @param  array<string, mixed>  $document
     */
    public function insertDocument(string $databaseName, string $collection, array $document): string
    {
        $id = 'fake-'.(++$this->sequence);
        $this->documents[$this->key($databaseName, $collection, $id)] = $document;

        return $id;
    }

    public function deleteById(string $databaseName, string $objectIdHex, string $collection): void
    {
        unset($this->documents[$this->key($databaseName, $collection, $objectIdHex)]);
    }

    /**
     * @param  array<string, mixed>  $setFields
     */
    public function updateById(string $databaseName, string $collection, string $objectIdHex, array $setFields): void
    {
        $key = $this->key($databaseName, $collection, $objectIdHex);
        if (! isset($this->documents[$key])) {
            throw new \RuntimeException('document not found');
        }

        $this->documents[$key] = array_merge($this->documents[$key], $setFields);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public function replaceById(string $databaseName, string $collection, string $objectIdHex, array $document): void
    {
        $key = $this->key($databaseName, $collection, $objectIdHex);
        if (! isset($this->documents[$key])) {
            throw new \RuntimeException('document not found');
        }

        $this->documents[$key] = $document;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOneById(string $databaseName, string $collection, string $objectIdHex): ?array
    {
        return $this->documents[$this->key($databaseName, $collection, $objectIdHex)] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOneRawById(string $databaseName, string $collection, string $objectIdHex): ?array
    {
        return $this->findOneById($databaseName, $collection, $objectIdHex);
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public function seed(string $databaseName, string $collection, string $id, array $document): void
    {
        $this->documents[$this->key($databaseName, $collection, $id)] = $document;
    }

    private function key(string $databaseName, string $collection, string $id): string
    {
        return $databaseName.'|'.$collection.'|'.$id;
    }
}
