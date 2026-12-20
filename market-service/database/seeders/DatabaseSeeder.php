<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** 契约 §4.1：顺序 Core → Catalog → Pricing → Listing → Discovery → Promo → Promotion → FirstBatch；类不存在就跳过（各包不改这里） */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['Core', 'Catalog', 'Pricing', 'Listing', 'Discovery', 'Promo', 'Promotion', 'FirstBatch'] as $m) {
            $class = 'Database\\Seeders\\'.$m.'Seeder';
            if (class_exists($class)) {
                $this->call($class);
            }
        }
    }
}
