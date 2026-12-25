<?php

namespace App\Modules\Listing\Services;

use App\Modules\Core\Services\InstallerClient;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Support\Clock;
use App\Support\MarketException;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * 平台自营商品「打新版本 / 提交审核」：给页面的只读信息，外加两道小校验（版本号必须比发布过的都大；同一商品同一时刻只收一个打包 / 提审请求）。
 * 打包和提审本身仍是 Listings::build / submit，这里不改状态。
 */
final class PlatformRelease
{
    private const DONE = ['RELEASED', 'SUPERSEDED'];

    public function __construct(private readonly InstallerClient $installer, private readonly Listings $listings) {}

    public function info(array $p, array $seller, int $userId): array
    {
        $id = (int) $p['id'];
        $versions = DB::table('mkt_product_versions')->where('product_id', $id)->orderByDesc('id')->get(['id', 'version', 'edition', 'review_status', 'package_sha256'])->all();
        $builds = DB::table('mkl_builds')->where('product_id', $id)->orderBy('id')->get()->keyBy('version_id'); // 同一版本取最后一次
        $review = DB::table('mkl_reviews')->where('product_id', $id)->orderByDesc('id')->first(); // 最近一张；open_key = 1 才是进行中
        $open = $review !== null && (int) $review->open_key === 1;
        $current = collect($versions)->firstWhere('id', $p['current_version_id'] ?? null);
        $running = $builds->first(static fn ($b) => in_array($b->status, ['REQUESTED', 'RUNNING'], true));
        $submittable = in_array($p['status'], ['DRAFT', 'REJECTED', 'APPROVED', 'ON_SALE', 'OFF_SHELF', 'PAUSED'], true);
        $rows = [];
        foreach ($versions as $v) {
            $b = $builds->get($v->id);
            $rows[] = ['id' => (int) $v->id, 'version' => $v->version, 'review_status' => $v->review_status, 'build_status' => $b?->status, 'build_error' => $b?->error,
                // 和 Listings::submit 的条件一致；资料、价格是否齐全由提审接口判
                'can_submit' => $submittable && ! $open && $v->review_status === 'DRAFT' && ! empty($v->package_sha256) && ($b === null || $b->status === 'DONE')];
        }
        $base = $this->baseBuild($id, $versions, $builds);
        // 还没发布过（首次上架被驳回、机审没过）：照最近一次打包带；一次都没打成过就由页面选系统
        $from = $base ?? $builds->sortByDesc('id')->first(static fn ($b) => ! empty($b->installer_build_id));
        $pick = $from === null && $p['product_type'] === 'APP_SYSTEM';
        [$source, $sourceError] = $from === null ? [null, '没有打包记录，不知道从哪个系统打包'] : $this->ask($from, ['with' => 'source']);
        $newest = collect($versions)->first(static fn ($v) => $v->review_status !== 'REJECTED' && ! in_array($v->review_status, [...self::DONE, 'YANKED'], true) && ! empty($v->package_sha256));
        $nb = $newest !== null ? $builds->get($newest->id) : null;
        // 没有上一版可比时和自己比：只拿对象数和菜单带不带顺序
        [$diff, $diffError] = $nb === null ? [null, null] : $this->ask($nb, ['with' => 'diff', 'base' => ($base ?? $nb)->installer_build_id]);
        if ($diff !== null && $base === null) {
            $diff['base_version'] = null;
        }

        return [
            'product_id' => $id, 'user_id' => $userId, 'status' => $p['status'], 'first_listing' => in_array($p['status'], ['DRAFT', 'IN_REVIEW', 'REJECTED', 'APPROVED'], true),
            'current' => $current !== null ? ['id' => (int) $current->id, 'version' => $current->version] : null,
            'next_version' => self::next(array_map(static fn ($v) => (string) $v->version, $versions)),
            'min_version' => $this->highestReleased($id), 'used_versions' => array_values(array_unique(array_map(static fn ($v) => (string) $v->version, $versions))),
            'build_block' => $this->buildBlock($p, $running, $source, $pick ? null : $sourceError, (int) $seller['company_id']),
            'need_source' => $pick, 'checks' => $this->listings->readiness($p, $seller),
            'source' => $source, 'running' => $running !== null ? ['version_id' => (int) $running->version_id] : null, 'versions' => $rows,
            'review' => $review !== null ? $this->review($review, $open, $userId) : null,
            'diff' => $diff !== null ? ['version_id' => (int) $newest->id, 'version' => $newest->version] + $diff : null, 'diff_error' => $diffError,
        ];
    }

    /** 新版本号必须比发布过的都大（格式不对交给 Listings::build 报） */
    public function assertNewer(int $productId, string $version): void
    {
        $max = $this->highestReleased($productId);
        if ($max !== null && preg_match('/^\d+\.\d+\.\d+$/', $version) && version_compare($version, $max, '<=')) {
            throw MarketException::validation(['version' => ['新版本号要大于已发布的 '.$max]], '新版本号要大于已发布的 '.$max);
        }
    }

    /** 同一商品同一时刻只处理一个打包 / 提审请求：连点或两个人同时点，后到的直接 409（两台应用机共用数据库锁） */
    public function once(int $productId, Closure $fn): mixed
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return $fn();
        }
        $key = 'mkt-release:'.$productId;
        if ((int) DB::selectOne('SELECT GET_LOCK(?, 0) AS ok', [$key])->ok !== 1) {
            throw MarketException::stateConflict('BUSY', [], '这个商品正在处理上一次点击，请稍等');
        }
        try {
            return $fn();
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS ok', [$key]);
        }
    }

    private function highestReleased(int $productId): ?string
    {
        $all = DB::table('mkt_product_versions')->where('product_id', $productId)->whereIn('review_status', [...self::DONE, 'YANKED'])->pluck('version')->all();
        usort($all, 'version_compare');

        return $all === [] ? null : (string) end($all);
    }

    /** 已有版本号里最大的一个，末位加一（失败过的版本号也占着，不能重用） */
    private static function next(array $all): string
    {
        $all = array_values(array_filter($all, static fn ($v) => preg_match('/^\d+\.\d+\.\d+$/', $v) === 1));
        if ($all === []) {
            return '1.0.0';
        }
        usort($all, 'version_compare');
        $n = explode('.', (string) end($all));

        return $n[0].'.'.$n[1].'.'.((int) $n[2] + 1);
    }

    /** 上一版 = 最近一个发布过、且有打包记录的版本 */
    private function baseBuild(int $productId, array $versions, $builds): ?object
    {
        foreach ($versions as $v) {
            $b = $builds->get($v->id);
            if (in_array($v->review_status, self::DONE, true) && $b !== null && $b->status === 'DONE' && $b->installer_build_id) {
                return $b;
            }
        }

        return null;
    }

    private function buildBlock(array $p, ?object $running, ?array $source, ?string $sourceError, int $companyId): ?string
    {
        return match (true) {
            SiteTypes::handles($p) => '官网主题、区块在「官网素材」里上传素材包，不在这里打包',
            $p['product_type'] !== 'APP_SYSTEM' => '只有整系统商品能在这里打新版本',
            in_array($p['status'], ['FORCE_DELISTED', 'ARCHIVED', 'LOCKED'], true) => '商品当前状态不能打包',
            $running !== null => '正在打包，请等这一次结束',
            $source === null => $sourceError, // null = 页面自己选系统
            (int) $source['company_id'] !== $companyId => '上一版是从企业 '.$source['company_id'].' 打的包，请切换到那个企业再操作',
            empty($source['exists']) => '上一版的来源系统已经不在了',
            empty($source['plain']) => '上一版打包时带了部门、依赖或迁移设置，这里还不支持照抄，请联系技术处理',
            default => null,
        };
    }

    /** 平台自营商品各是从哪个系统打的包（「从系统一键打包」用来提醒别重复建商品） */
    public function packedSystems(int $companyId): array
    {
        $rows = DB::table('mkl_builds as b')->join('mkt_products as p', 'p.id', '=', 'b.product_id')->where('p.owner_partner_id', 0)->where('p.status', '<>', 'ARCHIVED')->where('b.company_id', $companyId)
            ->whereNotNull('b.task_id')->orderByDesc('b.id')->limit(500)->get(['b.task_id', 'p.id', 'p.title', 'p.status'])->all();
        if ($rows === []) {
            return ['items' => [], 'error' => null];
        }
        try {
            $sys = $this->installer->buildReport(0, ['with' => 'systems', 'tasks' => implode(',', array_map(static fn ($r) => (int) $r->task_id, $rows))])['systems'] ?? null;
        } catch (MarketException $e) {
            return ['items' => [], 'error' => '查不到哪些系统打过包：'.$e->getMessage()];
        }
        if (! is_array($sys)) {
            return ['items' => [], 'error' => '安装服务还没更新，查不到哪些系统打过包'];
        }
        $items = [];
        foreach ($rows as $r) {
            $s = (int) ($sys[(string) $r->task_id] ?? 0);
            $s > 0 && $items[$s.':'.$r->id] ??= ['system_id' => $s, 'product_id' => (int) $r->id, 'title' => $r->title, 'status' => $r->status];
        }

        return ['items' => array_values($items), 'error' => null];
    }

    /** 审核单 → 页面进度条。自动检查没过只给看得懂的概括，原始日志留在「上架审核」 */
    private function review(object $r, bool $open, int $userId): array
    {
        $logs = DB::table('mkl_review_logs')->where('review_id', $r->id)->orderBy('id')->get(['stage', 'event', 'operator_id'])->all();
        $end = collect($logs)->last(static fn ($l) => $l->event === 'rejected');
        $last = end($logs) ?: null;
        $auto = $end !== null && (int) $end->operator_id === 0;

        return ['id' => (int) $r->id, 'version_id' => $r->version_id !== null ? (int) $r->version_id : null, 'stage' => $r->stage, 'status' => $r->status, 'open' => $open,
            'mine' => (int) $r->submitted_by === $userId, 'failed_stage' => $r->status === 'REJECTED' ? ($end->stage ?? 'MANUAL_REVIEW') : null,
            'reason' => $r->status !== 'REJECTED' ? null : ($auto ? self::plainReason((string) $end->stage, (array) Clock::decode($r->reports)) : (string) $r->reason),
            // 任务没建成：单子停在这一步，要到「上架审核」点「重跑当前阶段」
            'stuck' => $open && $r->status === 'RUNNING' && $last !== null && $last->event === 'task_failed'];
    }

    private static function plainReason(string $stage, array $rep): string
    {
        if ($stage === 'MACHINE_REVIEW') {
            $bad = [];
            foreach (['G1' => '不符合市场规范', 'G2' => '带了源企业的数据', 'G3' => '含个人信息', 'G4' => '内容安全没过'] as $k => $name) {
                $g = (array) ($rep['verify']['gates'][$k] ?? []);
                in_array(strtolower((string) ($g['status'] ?? '')), ['fail', 'failed', 'block'], true) && $bad[] = $name.(($g['count'] ?? 0) ? '（'.(int) $g['count'].' 处）' : '');
            }

            return $bad === [] ? '自动检查没通过' : implode('、', $bad);
        }
        if ($stage === 'SMOKE_INSTALL') {
            $s = (array) ($rep['smoke'] ?? []);

            return match (true) {
                ($s['install_status'] ?? '') === 'failed' => '装到测试企业时出错，没有装完',
                ($s['g5']['status'] ?? '') === 'fail' => '装完后有 '.count((array) ($s['g5']['diffs'] ?? [])).' 处和包里的内容对不上',
                ($s['g6']['status'] ?? '') === 'fail' => '装完后试用检查有 '.(int) ($s['g6']['failed'] ?? 0).' 项没通过',
                default => '试装没通过',
            };
        }

        return $stage === 'UPGRADE_DRILL' ? '从上一版升级到这一版时出错' : '自动检查没通过';
    }

    /** @return array{0: ?array, 1: ?string} [结果, 拿不到的原因] */
    private function ask(object $build, array $query): array
    {
        if (! $build->installer_build_id) {
            return [null, '没有打包记录，拿不到'];
        }
        try {
            $d = $this->installer->buildReport((string) $build->installer_build_id, $query);
        } catch (MarketException $e) {
            return [null, '安装服务没答复：'.$e->getMessage()];
        }

        return isset($d[$query['with'] === 'source' ? 'company_id' : 'menu']) ? [$d, null] : [null, '安装服务还没更新，拿不到'];
    }
}
