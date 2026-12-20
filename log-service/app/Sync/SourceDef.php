<?php

namespace App\Sync;

/**
 * 一张具体的源表（静态来源一张；按租户发现的来源每个租户表一张）。见 ops/sync-sources.json。
 *
 * @phpstan-type Spec array<string, mixed>
 */
final class SourceDef
{
    /**
     * @param  list<string>  $columns  要读的列（已和源表实际有的列取交集）
     * @param  array<string, mixed>  $spec  JSON 里这一条的原样配置（mapper 的附加参数从这里取）
     * @param  array<string, string>  $ctx  租户来源的上下文：company_id（库名里取）、system_id（表名里取）
     */
    public function __construct(
        public readonly string $cursorKey,
        public readonly string $source,
        public readonly string $kind,
        public readonly string $db,
        public readonly string $table,
        public readonly string $idCol,
        public readonly ?string $timeCol,
        public readonly string $tz,
        public readonly string $settle,
        public readonly string $mapper,
        public readonly array $columns,
        public readonly array $spec,
        public readonly array $ctx = [],
    ) {
    }

    public function qualified(): string
    {
        return $this->db.'.'.$this->table;
    }

    /** source_id 前缀：静态来源用表名；租户来源带上库名（不同租户同名表的自增号会撞） */
    public function refPrefix(): string
    {
        return $this->ctx === [] ? $this->table : $this->db.'.'.$this->table;
    }
}
