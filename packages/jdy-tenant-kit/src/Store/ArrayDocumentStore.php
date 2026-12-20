<?php

namespace Jdy2\TenantKit\Store;

/** 内存实现：单测与「仿服务写口」的测试替身用 */
final class ArrayDocumentStore implements DocumentStore
{
    /** @var array<string, array<string, array<string, mixed>>> */
    public array $data = [];

    private int $seq = 0;

    public function findByIds(string $collection, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (isset($this->data[$collection][(string) $id])) {
                $out[(string) $id] = $this->data[$collection][(string) $id];
            }
        }

        return $out;
    }

    public function insertMany(string $collection, array $docs): void
    {
        foreach ($docs as $d) {
            $this->data[$collection][(string) $d['_id']] = $d;
        }
    }

    public function insertOne(string $collection, array $doc): string
    {
        $id = $doc['_id'] ?? sprintf('%024x', 0xA00000 + (++$this->seq) + random_int(0, 0xFFFF) * 0x1000000);
        $doc['_id'] = (string) $id;
        $this->data[$collection][(string) $id] = $doc;

        return (string) $id;
    }

    public function replaceOne(string $collection, string $id, array $doc): void
    {
        $doc['_id'] = $id;
        $this->data[$collection][$id] = $doc;
    }

    public function deleteByIds(string $collection, array $ids): void
    {
        foreach ($ids as $id) {
            unset($this->data[$collection][(string) $id]);
        }
    }
}
