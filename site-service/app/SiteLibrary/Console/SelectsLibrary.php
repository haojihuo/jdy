<?php

namespace App\SiteLibrary\Console;

use App\SiteLibrary\Models\LibraryItem;
use App\SiteLibrary\Models\LibrarySet;
use Illuminate\Database\Eloquent\Builder;

/** 命令共用的 --style / --id / --set 选择；一个都没写 → null（不许不带条件地操作整库） */
trait SelectsLibrary
{
    /** @return array{0: Builder, 1: Builder}|null */
    private function selection(): ?array
    {
        $styles = array_filter((array) $this->option('style'));
        $ids = array_filter((array) $this->option('id'));
        $sets = array_filter((array) $this->option('set'));
        if ($styles === [] && $ids === [] && $sets === []) {
            $this->error('要写 --style、--id 或 --set');

            return null;
        }

        return [
            LibraryItem::query()->where(fn ($q) => $q->whereIn('style', $styles)->orWhereIn('id', $ids)),
            LibrarySet::query()->where(fn ($q) => $q->whereIn('style', $styles)->orWhereIn('id', $sets)),
        ];
    }
}
