<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * 契约 §4：按 Core → Eligibility → Flow → Coop → Score → Delegation → Sandbox 顺序调各包的种子；
 * 某个包还没交付（类不存在）就跳过。各包只写自己的 <Module>Seeder，不改这里。
 */
class DatabaseSeeder extends Seeder
{
    public const ORDER = ['Core', 'Eligibility', 'Flow', 'Coop', 'Score', 'Delegation', 'Sandbox', 'MarketListing', 'MarketFulfil'];

    public function run(): void
    {
        foreach (self::ORDER as $m) {
            $class = __NAMESPACE__.'\\'.$m.'Seeder';
            if (class_exists($class)) {
                $this->call($class);
            }
        }
    }
}
