<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * MB · Listing 种子：白名单由平台在后台邀请（K1），不预置任何伙伴；审核原因码写在代码里（ReviewPipeline::REASON_CODES）。
 * 留空类是为了 DatabaseSeeder 的顺序表里有对应项、以后加预置数据时不用改别的文件。
 */
class ListingSeeder extends Seeder
{
    public function run(): void
    {
    }
}
