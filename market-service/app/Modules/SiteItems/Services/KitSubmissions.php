<?php

namespace App\Modules\SiteItems\Services;

use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\SellerContext;
use App\Modules\Listing\Services\Listings;
use App\Modules\Listing\Services\SellerGate;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * Q2 工作台提交上架（Q2-包格式 §7.3）：POST /api/v1/internal/market/site-items/submit。
 * 不信 Q2 的结论：按 kit_version_id 去 Q2 拉冻结的 zip（§7.2），sha 三方一致（请求 / 头 / 实际）才收，再走本地检查 + Q2 校验（SitePackages::upload）。
 *   1. 伙伴身份：company_id 的卖家上下文 subject_id 必须 = partner_id，user 在伙伴团队里有上架角色，SellerGate 放行；
 *   2. 商品：同伙伴、同 kind、同 manifest key 的官网素材商品已存在 → 新版本；否则新建 DRAFT 商品（标题 / 说明取 manifest，类目 back.site_item）；
 *   3. 版本：site_key = Q2 的 installed_key（校验属于该伙伴 / key），kit_version_id 记下供回写；
 *   4. 提审：资料齐（截图 3–10 张、规格、价格…）直接提审 → review_id；不齐 → status NEEDS_LISTING（伙伴中心补资料与价格后自己提审，审核结果照样回写 Q2）。
 * 幂等：同一 kit_version_id 再来 → 返回已有结果。
 */
final class KitSubmissions
{
    private const WRITE = ['owner', 'partner_admin', 'product_ops'];

    public function __construct(
        private readonly SellerContext $sellers,
        private readonly SellerGate $gate,
        private readonly Listings $listings,
        private readonly SitePackages $packages,
        private readonly KitClient $kit,
        private readonly Features $features,
    ) {}

    public function submit(array $b): array
    {
        $this->features->assert('site_items');
        $kitVid = (int) $b['kit_version_id'];
        $done = DB::table('mks_site_packages')->where('kit_version_id', $kitVid)->first();
        if ($done !== null) {
            return $this->result($done, false);
        }
        $pid = (int) $b['partner_id'];
        $s = $this->sellers->forCompany((int) $b['company_id'], (int) $b['user_id']);
        if ($s === null || (int) ($s['subject_id'] ?? 0) <= 0) {
            throw new MarketException('PARTNER_NOT_FOUND', '提交企业不是合作伙伴', 403);
        }
        if ((int) $s['subject_id'] !== $pid) {
            throw new MarketException('PARTNER_MISMATCH', 'partner_id 与提交企业的伙伴身份不一致', 403);
        }
        $roles = array_map('strtolower', (array) ($s['team_roles'] ?? []));
        if (! in_array('owner', $roles, true) && array_intersect(self::WRITE, $roles) === []) {
            throw MarketException::staffForbidden('伙伴团队角色不够（要 owner / partner_admin / product_ops）');
        }
        $kind = (string) $b['kind'];
        $subtype = $kind === 'theme' ? SiteTypes::THEME : SiteTypes::SECTION;
        if (SiteTypes::parseInstalledKey($kind, (string) $b['key'], $pid, (string) $b['installed_key']) === null) {
            throw MarketException::validation(['installed_key' => ['installed_key 与 partner_id / key 对不上']]);
        }

        $pkg = $this->kit->fetchPackage($kitVid);
        $want = strtolower((string) $b['sha256']);
        // FD7：Q2 给的是内容哈希（见 KitClient::contentHash）；也认 zip 字节哈希。请求里的、响应头的、实算的三者要对上
        $actual = array_values(array_filter([$pkg['content_sha256'] ?? '', $pkg['sha256']], fn ($v) => $v !== ''));
        $okWant = array_filter($actual, fn ($v) => hash_equals($v, $want)) !== [];
        $okHeader = $pkg['header_sha256'] === '' || array_filter($actual, fn ($v) => hash_equals($v, $pkg['header_sha256'])) !== [];
        if (! $okWant || ! $okHeader) {
            throw new MarketException('SITE_PACKAGE_MISMATCH', '从 Q2 拉到的包与提交的 sha256 不一致', 422, ['expected' => $want, 'actual' => $pkg['sha256']]);
        }

        $existing = DB::table('mks_site_packages')->where('owner_partner_id', $pid)->where('kind', $kind)->where('item_key', (string) $b['key'])->orderByDesc('id')->value('product_id');
        $created = false;
        if ($existing) {
            $p = $this->listings->owned((int) $existing, $s);
            $g = SellerGate::assert($this->gate->checkSeller($s, 'TEMPLATE', 'edit'));
        } else {
            $g = SellerGate::assert($this->gate->checkSeller($s, 'TEMPLATE', 'create'));
            $cat = (int) DB::table('mkt_categories')->where('code', SiteTypes::CAT_BACK_ITEM)->value('id');
            $name = mb_substr(trim(strip_tags((string) ($b['name'] ?? ''))), 0, 60) ?: (string) $b['key'];
            $desc = mb_substr(trim(strip_tags((string) ($b['description'] ?? ''))), 0, 500);
            $p = $this->listings->create(['product_type' => 'TEMPLATE', 'template_subtype' => $subtype, 'title' => $name, 'subtitle' => mb_substr($desc, 0, 60),
                'description' => '<p>'.e($desc !== '' ? $desc : $name).'</p>', 'back_category_id' => $cat ?: null], $s + ['membership_id' => $g['membership_id'] ?? null], (int) $b['user_id']);
            $created = true;
        }
        if ((string) $p['template_subtype'] !== $subtype) {
            throw MarketException::validation(['kind' => ['同 key 的商品类型是 '.$p['template_subtype']]]);
        }
        $seller = $s + ['membership_id' => $g['membership_id'] ?? null];
        $this->packages->upload($p, $seller, $pkg['bytes'], ['version' => (string) $b['version'], 'changelog' => $b['note'] ?? null], (int) $b['user_id'],
            ['kit_version_id' => $kitVid, 'installed_key' => (string) $b['installed_key']]);
        $row = DB::table('mks_site_packages')->where('kit_version_id', $kitVid)->first();
        $blocked = null;
        try {
            $this->listings->submit((int) $p['id'], ['version_id' => (int) $row->version_id], $seller, (int) $b['user_id']);
        } catch (MarketException $e) {
            $blocked = ['code' => $e->errorCode, 'message' => $e->getMessage(), 'data' => $e->data ?? null];
        }

        return $this->result($row, $created, $blocked);
    }

    private function result(object $row, bool $created, ?array $blocked = null): array
    {
        $review = DB::table('mkl_reviews')->where('version_id', $row->version_id)->orderByDesc('id')->first(['id', 'status']);
        $vs = (string) DB::table('mkt_product_versions')->where('id', $row->version_id)->value('review_status');

        return ['product_id' => (int) $row->product_id, 'product_code' => (string) DB::table('mkt_products')->where('id', $row->product_id)->value('code'),
            'version_id' => (int) $row->version_id, 'review_id' => $review ? (int) $review->id : null, 'installed_key' => $row->site_key, 'created' => $created,
            'status' => $review ? ($vs === 'REJECTED' ? 'REJECTED' : ($vs === 'RELEASED' ? 'RELEASED' : 'IN_REVIEW')) : 'NEEDS_LISTING', 'blocked' => $blocked];
    }
}
