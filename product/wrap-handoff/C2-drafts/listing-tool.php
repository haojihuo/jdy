<?php

/**
 * 首批自营商品：补介绍与建议价 / 一键上架（草稿，2026-12-16 写成时开发服务器登不上，**没有运行过，连语法检查都没做**；先在隔离环境跑通再用）。
 *
 *   php listing-tool.php --market=<market-service 目录>                                    只看现状，不写库（默认）
 *   php listing-tool.php --market=… --fill [--only=编码,…] [--operator=N --apply]           把 listing.json 的介绍、建议价写进草稿
 *   php listing-tool.php --market=… --publish --prices=prices.json [--operator=N --apply]   上架；prices.json = {"编码": 用户确认的价格(分)}
 *
 * 不带 --apply 一律只打印计划。只走 Listings 的 update / saveSku / publish，不直接改状态，也不做审核：
 *   - fill 只动 DRAFT，且价格还是种子原价时才改价（平台改过的不覆盖）；listing.json 里建议价为空的不改价。
 *   - publish 只收已通过审核（APPROVED）的商品；系统商品还要有已签名的当前版本，审核人和提交人必须是两个真实的人；
 *     库里价格要和用户确认的价格一分不差。没写进 prices.json 的商品一律不上架。
 */
$o = getopt('', ['market:', 'only:', 'prices:', 'operator:', 'fill', 'publish', 'apply']);
$root = rtrim((string) ($o['market'] ?? ''), '/');
$apply = isset($o['apply']);
$operator = (int) ($o['operator'] ?? 0);
if (! is_file($root.'/artisan') || (isset($o['fill']) && isset($o['publish'])) || ($apply && $operator <= 0)) {
    fwrite(STDERR, "参数不对：要有 --market；--fill 和 --publish 只能选一个；--apply 要带真实操作人 --operator\n");
    exit(2);
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Modules\Listing\Services\Listings;
use App\Modules\Seed\Services\FirstBatch;
use Illuminate\Support\Facades\DB;

$list = json_decode((string) file_get_contents(__DIR__.'/listing.json'), true, 32, JSON_THROW_ON_ERROR);
$only = array_filter(explode(',', (string) ($o['only'] ?? '')));
$prices = [];
if (isset($o['publish'])) {
    $prices = json_decode((string) @file_get_contents((string) ($o['prices'] ?? '')), true);
    if (! is_array($prices) || $prices === []) {
        fwrite(STDERR, "--publish 要带 --prices=<用户确认过的价格 JSON>\n");
        exit(2);
    }
}
$seller = ['subject_id' => 0, 'company_id' => FirstBatch::platformCompanyId(), 'platform' => true, 'membership_id' => null, 'categories_allowed' => [], 'name' => '平台官方'];
$svc = $app->make(Listings::class);
$failed = 0;

/** 介绍用纯文字：买家详情页目前会把 HTML 标签原样显示出来（E07 P2-3） */
$describe = static function (array $it): string {
    $i = $it['includes'];
    $s = $it['subtitle']."\n\n适合谁：".$it['audience'];
    $s .= empty($it['notice']) ? '' : "\n".$it['notice'];
    foreach (['forms' => '表单', 'approval_forms' => '审批单', 'dashboards' => '看板', 'prints' => '打印模板'] as $k => $n) {
        $s .= empty($i[$k]) ? '' : "\n".$n.'：'.implode('、', $i[$k]);
    }

    return $s.(empty($i['roles']) ? '' : "\n装好后先把这些角色换成自己的同事：".implode('、', $i['roles']))."\n所需套餐：".$it['required_plan'];
};

foreach ($list as $it) {   // listing.json 按编号排，组合在两个子商品之后
    $code = $it['code'];
    if ($only !== [] && ! in_array($code, $only, true)) {
        continue;
    }
    $p = DB::table('mkt_products')->where('code', $code)->where('owner_partner_id', 0)->first();
    $skus = $p ? DB::table('mkt_skus')->where('product_id', $p->id)->whereNull('private_company_id')->get() : collect();
    if ($p === null || $skus->count() !== 1) {
        echo "$code  跳过：商品不存在或规格不止一个，请人工看\n";
        $failed++;

        continue;
    }
    $sku = $skus->first();
    $cents = (int) $sku->list_price_cents;
    try {
        if (isset($o['fill'])) {
            if ($p->status !== 'DRAFT') {
                echo "$code  跳过：状态是 {$p->status}\n";

                continue;
            }
            $new = $it['suggested_price_cents'];
            $change = $new !== null && $cents === (int) $it['current_price_cents'] && $new !== $cents;
            echo "$code  写介绍".($change ? "，价格 $cents → $new 分" : "，价格不动（$cents 分）").($apply ? '' : '（计划）')."\n";
            if ($apply) {
                DB::transaction(static function () use ($svc, $p, $sku, $it, $describe, $change, $new, $seller, $operator): void {
                    $svc->update((int) $p->id, ['subtitle' => $it['subtitle'], 'description' => $describe($it)], $seller);
                    if ($change) {
                        $svc->saveSku((int) $p->id, ['list_price_cents' => $new], $seller, $operator, (int) $sku->id);
                    }
                });
            }

            continue;
        }
        $why = [];
        if ($p->status !== 'APPROVED') {
            $why[] = '状态是 '.$p->status.'，要先通过审核';
        }
        $v = $p->current_version_id ? DB::table('mkt_product_versions')->where('id', $p->current_version_id)->first() : null;
        if ($p->product_type !== 'BUNDLE' && ($v === null || $v->review_status !== 'RELEASED')) {
            $why[] = '没有已发布的安装包';
        }
        $r = DB::table('mkl_reviews')->where('product_id', $p->id)->when($v, static fn ($q) => $q->where('version_id', $v->id))->orderByDesc('id')->first();
        if ($r === null || (int) $r->reviewer_id <= 0 || (int) $r->submitted_by <= 0 || (int) $r->reviewer_id === (int) $r->submitted_by) {
            $why[] = '没有两个真实的人分别提交和审核';
        }
        if (count((array) json_decode((string) ($p->media ?? ''), true)) < 3) {
            $why[] = '截图不足 3 张';
        }
        if (isset($o['publish'])) {
            if (! array_key_exists($code, $prices)) {
                echo "$code  不上架：用户没有确认价格\n";

                continue;
            }
            if ($prices[$code] !== $cents) {
                $why[] = "库里价格 $cents 分和确认的价格不一致";
            }
            if ($p->product_type === 'BUNDLE') {
                foreach ($it['includes']['children'] as $c) {
                    if (DB::table('mkt_products')->where('code', $c)->value('status') !== 'ON_SALE') {
                        $why[] = "子商品 $c 还没上架";
                    }
                }
            }
        }
        echo "$code  {$p->status}  $cents 分  ".($why === [] ? '可以上架' : '还不能上架：'.implode('；', $why))."\n";
        if (isset($o['publish']) && $why !== []) {
            $failed++;
        } elseif (isset($o['publish']) && $apply) {
            $svc->publish((int) $p->id, [], $seller, $operator);
            echo "$code  已上架\n";
        }
    } catch (Throwable $e) {
        $failed++;
        echo "$code  失败：".$e->getMessage()."\n";
    }
}
exit($failed > 0 ? 1 : 0);
