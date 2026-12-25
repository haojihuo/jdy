<?php

namespace App\Modules\Listing\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductEditor;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Catalog\Support\Types;
use App\Modules\Core\Services\Features;
use App\Modules\Core\Services\InstallerClient;
use App\Modules\Core\Services\PartnerClient;
use App\Modules\Pricing\Services\PolicyResolver;
use App\Modules\Pricing\Services\PricingEngine;
use App\Modules\Govern\Services\GovernNotifier;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴（和平台自营）商品的上架操作（M2 §2）：建草稿、改资料 / 规格 / 组合、打包、提审、上架 / 下架 / 定时上下架。
 * 资料与 SKU 的落库复用 MA 的 ProductEditor；状态一律经 ProductStateMachine；价格经定价引擎校验后才落库。
 *
 * 所有入口都要先拿到「卖家」：$seller = {subject_id, company_id, membership_id?}（来自 MarketContext::requireSeller + SellerGate，
 * 平台自营 subject_id = 0）。商品主人对不上一律 404，不泄露别家商品的存在。
 */
final class Listings
{
    /** 没有安装包、只审资料与定价的类型 */
    public const PACKAGELESS = ['BUNDLE', 'SERVICE'];

    public const SOURCE_TYPES = ['own_system', 'sandbox_work', 'ai_generated', 'derived', 'platform'];

    public function __construct(
        private readonly Catalog $catalog,
        private readonly ProductEditor $editor,
        private readonly ProductStateMachine $sm,
        private readonly InstallerClient $installer,
        private readonly PartnerClient $partner,
        private readonly PricingEngine $pricing,
        private readonly PolicyResolver $policy,
        private readonly Quota $quota,
        private readonly VersionDiff $diff,
        private readonly Features $features,
        private readonly ReviewPipeline $pipeline,
    ) {}

    /** 本卖家的商品（404 = 不存在或不是你的） */
    /** $write：要改它；已删除的商品只读 */
    public function owned(int $productId, array $seller, bool $write = false): array
    {
        $p = $this->catalog->product($productId);
        if ($p === null || (int) $p['owner_partner_id'] !== (int) $seller['subject_id'] || ((int) $seller['subject_id'] === 0 && (int) $p['owner_company_id'] !== (int) $seller['company_id'] && empty($seller['platform']))) {
            throw MarketException::productNotFound();
        }
        if ($write && $p['deleted_at'] !== null) {
            throw new MarketException('PRODUCT_DELETED', '商品已删除，不能再改', 409);
        }

        return $p;
    }

    public function create(array $in, array $seller, int $userId): array
    {
        $type = (string) ($in['product_type'] ?? '');
        if (! in_array($type, Types::PRODUCT_TYPES, true)) {
            throw MarketException::validation(['product_type' => ['商品类型不对']]);
        }
        if ($type === 'BUNDLE' && ! in_array($in['bundle_kind'] ?? 'SAME_OWNER', ['SAME_OWNER', 'ADD_ON', 'JOINT', 'SOLUTION'], true)) {
            throw MarketException::validation(['bundle_kind' => ['伙伴只能建同伙伴组合、搭配购、联合组合或软服一体（策展组合由平台建）']]);
        }
        if ($type === 'BUNDLE' && ($in['bundle_kind'] ?? 'SAME_OWNER') === 'ADD_ON') {
            $this->features->assert('addon_bundle');
        }
        // MKI 集成：联合组合 / 软服一体的组合商品由牵头方在这里建，协议（各方份额与同意）走 MS2 Joint
        if ($type === 'BUNDLE' && ($in['bundle_kind'] ?? '') === 'JOINT') {
            $this->features->assert('joint_bundle');
        }
        if ($type === 'BUNDLE' && ($in['bundle_kind'] ?? '') === 'SOLUTION') {
            $this->features->assert('solution_bundle');
        }
        $source = (string) ($in['source_type'] ?? ($seller['subject_id'] > 0 ? 'own_system' : 'platform'));
        if (! in_array($source, self::SOURCE_TYPES, true) || ($source === 'platform' && $seller['subject_id'] > 0)) {
            throw MarketException::validation(['source_type' => ['作品来源不对']]);
        }
        if ($source === 'derived') {
            $src = $this->catalog->product((int) ($in['source_ref'] ?? 0));
            if ($src === null || (int) $src['owner_partner_id'] !== (int) $seller['subject_id']) {
                throw MarketException::validation(['source_ref' => ['派生商品的源商品必须是本伙伴自有']]);
            }
        }
        $this->checkCategory($in['back_category_id'] ?? null, $seller);
        $in['source_type'] = $source;
        $in['listing_role_id'] = $seller['membership_id'] ?? null;
        unset($in['code'], $in['status'], $in['owner_partner_id'], $in['price_status']);
        $id = $this->editor->createProduct($in, (int) $seller['subject_id'], (int) $seller['company_id'], $userId);

        return $this->detail($id);
    }

    public function update(int $productId, array $in, array $seller): array
    {
        $p = $this->owned($productId, $seller, true);
        if (in_array($p['status'], ['IN_REVIEW', 'FORCE_DELISTED', 'ARCHIVED', 'LOCKED'], true)) {
            throw MarketException::stateConflict((string) $p['status'], ['DRAFT', 'REJECTED', 'APPROVED', 'ON_SALE', 'OFF_SHELF', 'PAUSED'], '商品当前状态不能改资料');
        }
        if (array_key_exists('back_category_id', $in)) {
            $this->checkCategory($in['back_category_id'], $seller);
        }
        unset($in['product_type'], $in['code'], $in['source_type'], $in['source_ref'], $in['status'], $in['owner_partner_id'], $in['bundle_kind'], $in['price_status']);
        $this->editor->updateProduct($productId, $in);

        return $this->detail($productId);
    }

    /** 新增 / 改 SKU：价格先过定价规则（服务端校验，前端校验只是提示），改价写日志（改价频率与价格稳定性用） */
    public function saveSku(int $productId, array $in, array $seller, int $userId, ?int $skuId = null): array
    {
        $p = $this->owned($productId, $seller, true);
        if (in_array($p['status'], ['IN_REVIEW', 'FORCE_DELISTED', 'ARCHIVED', 'LOCKED'], true)) {
            throw MarketException::stateConflict((string) $p['status'], [], '商品当前状态不能改规格');
        }
        unset($in['original_price_cents'], $in['private_company_id']); // K10：划线价不收前端值
        $old = $skuId ? DB::table('mkt_skus')->where('id', $skuId)->where('product_id', $productId)->first() : null;
        if ($skuId && $old === null) {
            throw MarketException::notFound('SKU 不存在');
        }
        if (! $skuId) {
            $policy = $this->policy->resolve($this->pricing->contextFor($p))['policy'];
            if (isset($policy['sku_max_count']) && DB::table('mkt_skus')->where('product_id', $productId)->whereNull('private_company_id')->count() >= (int) $policy['sku_max_count']) {
                throw MarketException::validation(['sku' => ['每个商品最多 '.$policy['sku_max_count'].' 个规格']]);
            }
        }
        if ((int) $p['owner_partner_id'] > 0) {
            $check = $this->pricing->check(['product_id' => $productId, 'sku' => ['sku_id' => $skuId, 'pricing_mode' => $in['pricing_mode'] ?? $old->pricing_mode ?? 'ONE_TIME',
                'price_cents' => (int) ($in['list_price_cents'] ?? $old->list_price_cents ?? 0)]]);
            if (! $check['ok']) {
                $e = $check['errors'][0];
                throw MarketException::pricing($e['code'], $e['message'], $e['field'] ?? null, $e['allowed'] ?? null, $e['trace'] ?? []);
            }
        }
        $id = $this->editor->saveSku($productId, $in, $skuId);
        $new = (int) DB::table('mkt_skus')->where('id', $id)->value('list_price_cents');
        if ($old !== null && (int) $old->list_price_cents !== $new) {
            DB::table('mkp_price_changes')->insert(['product_id' => $productId, 'sku_id' => $id, 'old_cents' => (int) $old->list_price_cents, 'new_cents' => $new,
                'kind' => 'LIST', 'operator_id' => $userId, 'created_at' => now()]);
        }

        return $this->detail($productId);
    }

    /** 同伙伴组合 / 搭配购的子项（子项必须是本伙伴在售商品或平台免费组件） */
    public function saveBundleItems(int $productId, array $items, array $seller): array
    {
        $p = $this->owned($productId, $seller, true);
        if ($p['product_type'] !== 'BUNDLE') {
            throw MarketException::validation(['product_id' => ['不是组合商品']]);
        }
        if (count($items) > 8) {
            throw MarketException::validation(['items' => ['组合子项最多 8 个']]);
        }
        $cross = in_array($p['bundle_kind'] ?? '', ['JOINT', 'SOLUTION'], true);
        foreach ($items as $it) {
            $c = $this->catalog->product((int) ($it['child_product_id'] ?? 0));
            $ownOk = $c !== null && (int) $c['owner_partner_id'] === (int) $p['owner_partner_id'] && in_array($c['status'], ['ON_SALE', 'APPROVED'], true);
            $platformFree = $c !== null && (int) $c['owner_partner_id'] === 0 && (int) DB::table('mkt_skus')->where('id', (int) ($it['child_sku_id'] ?? 0))->value('list_price_cents') === 0;
            // MKI 集成：联合组合可放别家在售且开了「允许联合组合」的商品；软服一体可放别家在售商品。各方是否参与由 Joint 协议逐方同意
            $crossOk = $cross && $c !== null && (int) $c['owner_partner_id'] > 0 && $c['status'] === 'ON_SALE'
                && ($p['bundle_kind'] === 'SOLUTION' || (bool) ($c['allow_joint'] ?? false));
            if (! $ownOk && ! $platformFree && ! $crossOk) {
                throw MarketException::validation(['items' => ['子项只能是本伙伴在售商品或平台免费组件（二期不开放平台付费组件，M2 §3.1）']]);
            }
        }
        $this->editor->saveBundleItems($productId, $items);

        return $this->detail($productId);
    }

    /** 打包：installer package_export → build.done 回来登记包、清单 */
    public function build(int $productId, array $in, array $seller, int $userId): array
    {
        $p = $this->owned($productId, $seller, true);
        if (in_array($p['product_type'], self::PACKAGELESS, true)) {
            throw MarketException::validation(['product_id' => ['组合、服务商品没有安装包，不用打包']]);
        }
        if (\App\Modules\SiteItems\Support\SiteTypes::handles($p)) { // Q1：官网主题 / 区块不经 installer 打包
            throw MarketException::validation(['product_id' => ['官网主题 / 区块请在「官网素材」工作台上传素材包（POST /api/v1/market/partner/site-items/products/{id}/package）']]);
        }
        if (in_array($p['status'], ['FORCE_DELISTED', 'ARCHIVED', 'LOCKED'], true)) {
            throw MarketException::stateConflict((string) $p['status'], [], '商品当前状态不能打包');
        }
        $version = (string) ($in['version'] ?? '');
        if (! preg_match('/^\d+\.\d+\.\d+$/', $version)) {
            throw MarketException::validation(['version' => ['版本号格式为 x.y.z']]);
        }
        if (DB::table('mkl_builds')->where('product_id', $productId)->whereIn('status', ['REQUESTED', 'RUNNING'])->exists()) {
            throw MarketException::stateConflict('PACKAGING', [], '上一次打包还没结束');
        }
        $source = (string) ($p['source_type'] ?: ((int) $p['owner_partner_id'] > 0 ? 'own_system' : 'platform'));
        $ref = (string) ($in['source_ref'] ?? $p['source_ref'] ?? '');
        $kind = self::packageKind($p);
        $systemId = (int) ($in['system_id'] ?? (array_values((array) ($in['system_ids'] ?? []))[0] ?? 0));
        if ($kind !== 'ai_tool' && $systemId <= 0) {
            throw MarketException::validation(['system_id' => ['选择要打包的系统']]);
        }
        if (str_starts_with($kind, 'template.') && $kind !== 'template.form' && ! preg_match('/^col:\d+$/', (string) ($in['anchor'] ?? ''))) {
            throw MarketException::validation(['anchor' => ['模板要指定锚点表单（col:<表单栏目 id>）']]);
        }
        // 源企业：自有系统 = 伙伴企业；委托沙箱作品 = 委托的沙箱企业（MI package_export 从这里只读导出）
        $sourceCompany = (int) $seller['company_id'];
        if ($source === 'sandbox_work') {
            $w = $this->partner->get('/market/works/'.(int) $ref.'?subject_id='.(int) $seller['subject_id']);
            if (($w['reuse_consent'] ?? 'none') === 'none') {
                throw MarketException::validation(['source_ref' => ['这个委托作品不可复用']]);
            }
            $sourceCompany = (int) ($w['sandbox_company_id'] ?? 0);
            if ($sourceCompany <= 0) {
                throw MarketException::validation(['source_ref' => ['这个委托作品没有沙箱企业，不能打包']]);
            }
        }
        $vid = $this->editor->createVersion($productId, ['version' => $version, 'edition' => $in['edition'] ?? null, 'changelog' => $in['changelog'] ?? null, 'channel' => 'stable']);
        $this->sm->versionTransition($vid, 'PACKAGING', '打包', $userId);
        $buildId = (int) DB::table('mkl_builds')->insertGetId(['product_id' => $productId, 'version_id' => $vid, 'owner_partner_id' => (int) $p['owner_partner_id'],
            'company_id' => $sourceCompany, 'source_type' => $source, 'source_ref' => $ref, 'status' => 'REQUESTED', 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        $prevSha = DB::table('mkl_builds')->where('product_id', $productId)->where('status', 'DONE')->where('id', '<>', $buildId)->orderByDesc('id')->value('package_sha256');
        try {
            // 形状照 MI.md §4 MB：package.id = 商品编码（installer 按它找上一版沿用业务键）；extra_needles.partner_floor 让 G2 把伙伴自己的标识当泄漏词扫
            $task = $this->installer->createTask(['task_type' => 'package_export', 'company_id' => $sourceCompany, 'version_id' => $vid,
                'payload' => array_filter(['system_id' => $systemId ?: null, 'kind' => $kind, 'anchor' => $in['anchor'] ?? null,
                    'package' => array_filter(['id' => (string) $p['code'], 'name' => (string) $p['title'], 'version' => $version, 'summary' => $p['subtitle'] ?? null,
                        'publisher' => ['partner_id' => (int) $p['owner_partner_id'], 'name' => (string) ($seller['name'] ?? ($p['owner_partner_id'] ? '' : '平台官方'))]], static fn ($v) => $v !== null),
                    'roles' => array_values((array) ($in['roles'] ?? [])), 'dept_names' => (object) ((array) ($in['dept_names'] ?? [])), 'requires' => $in['requires'] ?? null,
                    'migrations' => $in['migrations'] ?? null, 'source_kind' => $source === 'own_system' ? 'own' : ($source === 'platform' ? 'platform' : $source), 'source_ref' => $ref !== '' ? $ref : null,
                    'extra_needles' => array_filter(['strings' => array_values(array_filter([(string) ($seller['name'] ?? '')])), 'partner_floor' => (int) $p['owner_partner_id'] ?: null]),
                    'previous_sha256' => $prevSha, 'operator_id' => $userId, 'build_id' => $buildId], static fn ($v) => $v !== null && $v !== []),
                'idempotency_key' => 'mkl:build:'.$buildId]);
        } catch (MarketException $e) {
            DB::table('mkl_builds')->where('id', $buildId)->update(['status' => 'FAILED', 'error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now()]);
            $this->sm->versionTransition($vid, 'DRAFT', '打包任务没建成：'.$e->getMessage());
            throw $e;
        }
        DB::table('mkl_builds')->where('id', $buildId)->update(['task_id' => (string) $task['task_id'], 'status' => 'RUNNING', 'updated_at' => now()]);
        DB::table('mkt_product_versions')->where('id', $vid)->update(['build_id' => $buildId, 'updated_at' => now()]);

        return $this->buildShape($buildId);
    }

    /**
     * installer build.done（MI.md §4）：data {build_id, status OK|BLOCKED, package_sha256, content_hash, gates{G1..G4}, fingerprint, departments, roles}；
     * 失败时 {passed:false, status:FAILED, error}。MKI 起事件带 inventory + manifest；老事件不带时清单从 packages/{sha}/inventory 取（取不到就留空，提审时 G8 没清单只能人审）。
     * BLOCKED = G1–G4 有阻断项：包已生成但不能提审，伙伴看报告改完重打。
     */
    public function onBuildDone(array $e): void
    {
        $b = DB::table('mkl_builds')->where('task_id', (string) ($e['task_id'] ?? ''))->first();
        if ($b === null || in_array($b->status, ['DONE', 'BLOCKED', 'FAILED'], true)) {
            return;
        }
        $d = (array) ($e['data'] ?? []);
        $sha = strtolower((string) ($d['package_sha256'] ?? ''));
        $status = strtoupper((string) ($d['status'] ?? ''));
        if ($sha === '' || $status === 'FAILED' || ($d['passed'] ?? true) === false) {
            DB::table('mkl_builds')->where('id', $b->id)->update(['status' => 'FAILED', 'error' => mb_substr((string) ($d['error'] ?? $d['message'] ?? '打包失败'), 0, 500), 'report' => Clock::json($d), 'updated_at' => now()]);
            $this->sm->versionTransition((int) $b->version_id, 'DRAFT', '打包失败');

            return;
        }
        $blocked = $status === 'BLOCKED';
        // MKI：installer 的 build.done 现在直接带 inventory + manifest 摘要（形状同 packages/{sha}/inventory）；老事件没带时再回调取
        $inv = is_array($d['inventory'] ?? null) && is_array($d['manifest'] ?? null) ? $d['manifest'] + ['inventory' => $d['inventory']] : null;
        if ($inv === null) {
            try {
                $inv = $this->installer->inventory($sha);
            } catch (MarketException) {
                $inv = null;
            }
        }
        $manifest = is_array($inv) ? array_intersect_key($inv, array_flip(['package', 'compat', 'requires', 'roles', 'departments', 'children', 'migrations', 'kind', 'content_hash'])) : null;
        DB::table('mkt_product_versions')->where('id', $b->version_id)->update(['package_sha256' => $sha, 'package_kind' => 'jdpkg',
            'manifest_json' => Clock::json($manifest), 'inventory_json' => Clock::json(is_array($inv) ? ($inv['inventory'] ?? null) : null), 'updated_at' => now()]);
        DB::table('mkl_builds')->where('id', $b->id)->update(['status' => $blocked ? 'BLOCKED' : 'DONE', 'package_sha256' => $sha, 'content_hash' => isset($d['content_hash']) ? mb_substr((string) $d['content_hash'], 0, 64) : null,
            'installer_build_id' => isset($d['build_id']) ? (string) $d['build_id'] : null, 'fingerprint' => Clock::json($d['fingerprint'] ?? null),
            'report' => Clock::json(array_diff_key($d, ['fingerprint' => 1, 'inventory' => 1, 'manifest' => 1])), 'error' => $blocked ? '机审 G1–G4 有阻断项，见报告' : null, 'updated_at' => now()]);
        $this->sm->versionTransition((int) $b->version_id, 'DRAFT', $blocked ? '打包完成但机审有阻断项' : '打包完成');
        if (! $blocked && $b->source_type === 'sandbox_work' && (int) $b->owner_partner_id > 0) {
            try { // 作品包哈希登记到 partner（客户同意按包哈希，登记的是未签名包）
                app(\App\Modules\Listing\Services\PartnerWorks::class)->setPackage((int) $b->source_ref, (int) $b->owner_partner_id, $sha);
            } catch (MarketException) {
            }
        }
    }

    /** 商品类型 → installer 包种类（MI 支持 system / template.form|approval|print|dataflow / ai_tool） */
    public static function packageKind(array $p): string
    {
        return match ($p['product_type']) {
            'APP_SYSTEM', 'ADDON' => 'system',
            'AI_TOOL' => 'ai_tool',
            'TEMPLATE' => in_array($p['template_subtype'] ?? 'form', ['form', 'approval', 'print', 'dataflow'], true) ? 'template.'.($p['template_subtype'] ?? 'form')
                : throw MarketException::validation(['template_subtype' => ['installer 暂不支持这种模板打包：'.$p['template_subtype']]]),
            default => throw MarketException::validation(['product_type' => ['这种商品没有安装包']]),
        };
    }

    /**
     * 提审（M2 §2.4）：闸门 → 资料完整 → 类目 → 定价 → 按类型保证金 → 来源合法 → 占配额 → 判小 / 大版本 → 开审核单。
     * 包类商品走 installer 机审；组合 / 服务直接进人审（只审资料与定价）。
     */
    public function submit(int $productId, array $in, array $seller, int $userId): array
    {
        $p = $this->owned($productId, $seller, true);
        if (DB::table('mkl_reviews')->where('product_id', $productId)->where('open_key', 1)->exists()) {
            throw MarketException::stateConflict('IN_REVIEW', [], '这个商品已有进行中的审核');
        }
        $packageless = in_array($p['product_type'], self::PACKAGELESS, true);
        $version = null;
        if (! $packageless) {
            $vid = (int) ($in['version_id'] ?? DB::table('mkt_product_versions')->where('product_id', $productId)->where('review_status', 'DRAFT')->orderByDesc('id')->value('id'));
            $version = $vid ? $this->catalog->version($vid) : null;
            if ($version === null || (int) $version['product_id'] !== $productId) {
                throw MarketException::validation(['version_id' => ['先打包，再提审']]);
            }
            if ($version['review_status'] !== 'DRAFT' || empty($version['package_sha256'])) {
                throw MarketException::stateConflict((string) $version['review_status'], ['DRAFT'], '这个版本还没打好包或已在审核');
            }
            $build = DB::table('mkl_builds')->where('version_id', $version['id'])->orderByDesc('id')->first();
            if ($build !== null && $build->status !== 'DONE') {
                // BLOCKED：installer G1–G4 有阻断项（泄漏 / 脚本 / 结构），包虽生成也不许提审
                throw MarketException::stateConflict((string) $build->status, ['DONE'], '这个版本的打包机审有阻断项，按报告改完重新打包');
            }
        }
        if ($p['product_type'] === 'BUNDLE' && class_exists(\App\Modules\Joint\Services\JointAgreements::class)
            && ! app(\App\Modules\Joint\Services\JointAgreements::class)->readyForReview($productId)) {
            // MS2：联合组合 / 跨伙伴软服一体要各方都同意联合协议（ACTIVE）才能提审
            throw MarketException::stateConflict('JOINT_NOT_READY', ['ACTIVE'], '联合协议还没有全部同意，不能提审');
        }
        $firstListing = in_array($p['status'], ['DRAFT', 'REJECTED'], true);
        if (! $firstListing && ! in_array($p['status'], ['APPROVED', 'ON_SALE', 'OFF_SHELF', 'PAUSED'], true)) {
            throw MarketException::stateConflict((string) $p['status'], ['DRAFT', 'REJECTED', 'APPROVED', 'ON_SALE', 'OFF_SHELF', 'PAUSED'], '商品当前状态不能提审');
        }
        if ($packageless && ! $firstListing) {
            throw MarketException::stateConflict((string) $p['status'], ['DRAFT', 'REJECTED'], '组合 / 服务商品改资料后直接保存即可，不用重新提审');
        }
        $this->requireMaterials($p);
        $this->checkCategory($p['back_category_id'] ?? null, $seller, true);
        $policy = $this->policy->resolve($this->pricing->contextFor($p))['policy'];
        foreach ($this->catalog->skus($productId, null, true) as $s) {
            foreach ($this->pricing->skuErrors($s, $policy, (string) $p['product_type']) as $e) {
                throw MarketException::pricing($e['code'], '规格「'.$s['name'].'」：'.$e['message'], $e['field'] ?? null, $e['allowed'] ?? null);
            }
        }
        if ((int) $p['owner_partner_id'] > 0 && isset($policy['listing_deposit_min_cents'])) {
            $bal = $seller['deposit']['balance_cents'] ?? null;
            if ($bal !== null && (int) $bal < (int) $policy['listing_deposit_min_cents']) {
                throw new MarketException('LISTING_FORBIDDEN', '这类商品要求保证金不低于 ¥'.number_format((int) $policy['listing_deposit_min_cents'] / 100, 2), 403,
                    ['reason' => 'DEPOSIT_SHORTFALL', 'required_cents' => (int) $policy['listing_deposit_min_cents'], 'balance_cents' => (int) $bal]);
            }
        }
        $consentRef = null;
        if ($p['source_type'] === 'sandbox_work' && $version !== null) {
            $v = app(PartnerWorks::class)->verify((int) $p['source_ref'], (int) $p['owner_partner_id'], (string) $version['package_sha256']);
            if (empty($v['ok'])) {
                throw MarketException::validation(['source' => ['委托作品来源校验没过：'.($v['reason'] ?? '未取得客户同意')]], '来源不合法');
            }
            $consentRef = (string) $v['consent_ref'];
            DB::table('mkt_products')->where('id', $productId)->update(['ip_consent_ref' => mb_substr($consentRef, 0, 128), 'updated_at' => now()]);
        }
        if ((int) $p['owner_partner_id'] > 0) {
            $this->quota->acquire($productId, (int) $p['owner_partner_id'], (string) $p['product_type']);
        }
        $judge = $version !== null ? $this->diff->judge($productId, $version) : ['level' => 'MAJOR', 'diff_score' => null, 'reasons' => ['组合 / 服务只审资料与定价']];

        return $this->pipeline->open($p, $version, $judge, $userId, $firstListing, ['consent_ref' => $consentRef]);
    }

    /** 上架 / 重新上架（APPROVED、OFF_SHELF → ON_SALE）；带 on_sale_from 未来时间 = 定时上架（到点由 sweep 切） */
    public function publish(int $productId, array $in, array $seller, int $userId): array
    {
        $p = $this->owned($productId, $seller, true);
        if (! in_array($p['status'], ['APPROVED', 'OFF_SHELF'], true)) {
            throw MarketException::stateConflict((string) $p['status'], ['APPROVED', 'OFF_SHELF'], '只有待上架或已下架的商品能上架');
        }
        $from = isset($in['on_sale_from']) ? Clock::parse((string) $in['on_sale_from']) : null;
        $to = isset($in['on_sale_to']) ? Clock::parse((string) $in['on_sale_to']) : null;
        if ($to !== null && $to <= ($from ?? Clock::now())) {
            throw MarketException::validation(['on_sale_to' => ['定时下架要晚于上架时间']]);
        }
        if (DB::table('mkt_product_holds')->where('product_id', $productId)->where('status', 'ACTIVE')->exists()) {
            throw new MarketException('SALE_HOLD', '平台已限制这个商品销售，不能上架', 409); // 状态机还会再查；这里先挡，免得留下一个永远上不去的定时上架
        }
        DB::table('mkt_products')->where('id', $productId)->update(['on_sale_from' => $from ? Clock::ts($from) : null, 'on_sale_to' => $to ? Clock::ts($to) : null, 'updated_at' => now()]);
        if ($from !== null && $from > Clock::now()) {
            return $this->detail($productId) + ['scheduled' => true];
        }
        $this->goLive($p, $userId, '伙伴上架');

        return $this->detail($productId);
    }

    /** 真正切 ON_SALE：价格须过当前规则（M2 §2.5「重新上架内容未变免审，价格须过当前规则」）；配额还过的重新占 */
    public function goLive(array $p, ?int $userId, string $reason): void
    {
        $policy = $this->policy->resolve($this->pricing->contextFor($p))['policy'];
        foreach ($this->catalog->skus((int) $p['id'], null, true) as $s) {
            foreach ($this->pricing->skuErrors($s, $policy, (string) $p['product_type']) as $e) {
                throw MarketException::pricing($e['code'], '规格「'.$s['name'].'」：'.$e['message'], $e['field'] ?? null, $e['allowed'] ?? null);
            }
        }
        // 先转状态、后占配额，放一个事务：平台限制、已删除等原因转不成时根本不会去占；配额满了，状态一起退回
        DB::transaction(function () use ($p, $reason, $userId) {
            $this->sm->transition((int) $p['id'], 'ON_SALE', $reason, $userId);
            if ((int) $p['owner_partner_id'] > 0) {
                $this->quota->acquire((int) $p['id'], (int) $p['owner_partner_id'], (string) $p['product_type']);
            }
        });
    }

    /** 伙伴自己下架。原因存进状态日志并告诉平台；null = 旧页面没带原因 */
    public function unpublish(int $productId, array $seller, int $userId, ?string $reason = null): array
    {
        $p = $this->owned($productId, $seller, true);
        if (! in_array($p['status'], ['ON_SALE', 'PAUSED'], true)) {
            throw MarketException::stateConflict((string) $p['status'], ['ON_SALE', 'PAUSED'], '只有在售 / 暂停的商品能下架');
        }
        DB::transaction(function () use ($p, $productId, $userId, $reason) {
            $this->sm->transition($productId, 'OFF_SHELF', $reason !== null ? '伙伴下架：'.$reason : '伙伴下架', $userId, ['by' => 'owner']);
            DB::table('mkt_products')->where('id', $productId)->update(['on_sale_to' => null, 'updated_at' => now()]);
            if ((int) $p['owner_partner_id'] > 0) {
                app(GovernNotifier::class)->platform('market.listing.unpublished', '伙伴下架了商品「'.$p['title'].'」', $reason !== null ? '原因：'.$reason : '没有写原因。', 'lun:'.$productId.':'.now()->format('YmdHis'), '/platform-manage/market-products?id='.$productId);
            }
        });

        return $this->detail($productId);
    }

    public function detail(int $productId): array
    {
        $p = $this->catalog->product($productId) ?? throw MarketException::productNotFound();
        unset($p['deleted_by'], $p['delete_review_id']); // 平台内部的，伙伴端也用这个形状
        $p['skus'] = $this->catalog->skus($productId, null, false);
        $p['bundle_items'] = $p['product_type'] === 'BUNDLE' ? $this->catalog->bundleItems($productId) : [];
        $p['versions'] = DB::table('mkt_product_versions')->where('product_id', $productId)->orderByDesc('version_no')->limit(20)
            ->get(['id', 'version', 'version_no', 'edition', 'review_status', 'package_sha256', 'is_major', 'changelog', 'released_at', 'created_at'])->all();
        $p['category_ids'] = DB::table('mkt_product_categories')->where('product_id', $productId)->pluck('category_id')->map(fn ($v) => (int) $v)->all();
        $p['tag_ids'] = DB::table('mkt_product_tags')->where('product_id', $productId)->pluck('tag_id')->map(fn ($v) => (int) $v)->all();
        $p['review'] = $this->pipeline->latestShape($productId);
        $p['quota_held'] = $this->quota->holding($productId);

        return $p;
    }

    public function buildShape(int $id): array
    {
        $b = DB::table('mkl_builds')->where('id', $id)->first() ?? throw MarketException::notFound('打包记录不存在');

        return ['id' => (int) $b->id, 'product_id' => (int) $b->product_id, 'version_id' => $b->version_id !== null ? (int) $b->version_id : null, 'source_type' => $b->source_type,
            'task_id' => $b->task_id, 'status' => $b->status, 'package_sha256' => $b->package_sha256, 'signed_sha256' => $b->signed_sha256, 'content_hash' => $b->content_hash,
            'installer_build_id' => $b->installer_build_id, 'report' => Clock::decode($b->report), 'error' => $b->error, 'created_at' => (string) $b->created_at];
    }

    /** 提审必填（M2 §2.3，按类型）。缺什么一次说全，前端直接定位 */
    private function requireMaterials(array $p): void
    {
        $e = Materials::check($p, count($this->catalog->skus((int) $p['id'], null, true)), $p['product_type'] === 'BUNDLE' ? count($this->catalog->bundleItems((int) $p['id'])) : 0);
        if ($e !== []) {
            throw MarketException::validation($e, '提审资料不完整');
        }
    }

    /** 提审前自查：和 submit() 同一套资料、类目、价格校验，一次列全；只读，不改状态 @return array<int, array{field: string, message: string}> */
    public function readiness(array $p, array $seller): array
    {
        $out = [];
        $try = static function (\Closure $fn) use (&$out): void {
            try {
                $fn();
            } catch (MarketException $e) {
                foreach ((array) ($e->data['errors'] ?? []) as $field => $msgs) {
                    foreach ((array) $msgs as $m) {
                        $out[] = ['field' => (string) $field, 'message' => (string) $m];
                    }
                }
                empty($e->data['errors']) && $out[] = ['field' => 'other', 'message' => $e->getMessage()];
            }
        };
        $try(fn () => $this->requireMaterials($p));
        $try(fn () => $this->checkCategory($p['back_category_id'] ?? null, $seller, true));
        $try(function () use ($p, &$out): void {
            $policy = $this->policy->resolve($this->pricing->contextFor($p))['policy'];
            foreach ($this->catalog->skus((int) $p['id'], null, true) as $s) {
                foreach ($this->pricing->skuErrors($s, $policy, (string) $p['product_type']) as $e) {
                    $out[] = ['field' => 'price', 'message' => '规格「'.$s['name'].'」：'.$e['message']];
                }
            }
        });

        return $out;
    }

    /** 类目白名单（M2 §1.1 ④）：伙伴的白名单为空 = 平台还没限定（邀请制下白名单本身已是门槛） */
    private function checkCategory(mixed $categoryId, array $seller, bool $required = false): void
    {
        if (! $categoryId) {
            return;
        }
        if (! DB::table('mkt_categories')->where('id', (int) $categoryId)->where('status', 'ACTIVE')->exists()) {
            throw MarketException::validation(['back_category_id' => ['类目不存在或已停用']]);
        }
        $allowed = array_map('intval', (array) ($seller['categories_allowed'] ?? []));
        if ((int) ($seller['subject_id'] ?? 0) > 0 && $allowed !== [] && ! in_array((int) $categoryId, $allowed, true)) {
            throw new MarketException('LISTING_FORBIDDEN', '类目不在贵企业的主营类目白名单里', 403, ['reason' => 'CATEGORY_NOT_AUTHORIZED', 'allowed' => $allowed]);
        }
    }
}
