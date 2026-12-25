<?php

namespace App\Jdy2Automation;

use App\Services\Tenant\AppObjectNames;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件：普通表单「首次提交」的记录，给「自动化」用（docgen-service 来取）。
 *
 * 记录和索引行的状态在企业库的同一个事务里写：单子提交成功就一定有记录，记录写不进去提交也不算成功，不会只成一个。
 * 一张单只有一行「首次提交」（唯一索引），草稿反复转提交、同一次请求重发都不会多出来。
 *
 * 只记「该触发」的：页面、手机、带登录的接口、AI 代填、分享链接、别的规则生成的单子。
 * 导入、示例数据、恢复、程序回写走的不是这几条路，不记。流程表单不记，它靠审批结束触发。
 *
 * event 现在只有 submitted。以后要记修改、删除，加新的 event 值和 version 即可，表不用改。
 */
final class RecordEvents
{
    public const TABLE = 'jdy2_record_events';

    public const SUBMITTED = 'submitted';

    private const FLOW_FORM = 'flow_form';

    public static function enabledFor(int $companyId): bool
    {
        if ($companyId <= 0 || config('jdy2_automation.enabled') !== true) {
            return false;
        }
        $only = (array) config('jdy2_automation.companies', []);

        return $only === [] || in_array($companyId, $only, true);
    }

    /**
     * 执行 $write（把索引行改成最终状态的那一句），需要时在同一个事务里记下「首次提交」。
     *
     * @param  bool  $first  这一次是不是「从没提交变成已提交」
     * @param  string|null  $source  从哪来的（sourceOf / 'recovered'）；null = 不触发自动化
     */
    public static function commit(
        string $conn, int $companyId, int $systemId, int $columnId, string $recordId, int $actorId, bool $first, ?string $source, callable $write, ?int $occurredTs = null,
    ): void {
        if (! $first || $source === null || ! self::enabledFor($companyId) || $systemId <= 0 || $columnId <= 0 || self::isFlowForm($conn, $systemId, $columnId)) {
            $write();

            return;
        }
        $now = time();
        $row = [
            'system_id' => $systemId, 'column_id' => $columnId, 'record_id' => $recordId,
            'event' => self::SUBMITTED, 'version' => 0, 'source' => $source, 'actor_id' => max(0, $actorId),
            'occurred_ts' => $occurredTs ?? $now, 'created_ts' => $now,
        ];
        $run = static fn () => DB::connection($conn)->transaction(static function () use ($conn, $write, $row): void {
            $write();
            DB::connection($conn)->table(self::TABLE)->insertOrIgnore($row);
        });
        try {
            $run();
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '42S02') {
                throw $e;
            }
            // 这家企业第一次用：建表会隐式提交事务，所以等上面整个回滚以后再建、再重来一遍
            self::createTable($conn);
            $run();
        }
        // 没有规则的企业没人来取，也就没人清：写的时候顺手清，平均写 200 条清一次、一次最多 500 条，只会越清越少
        if (random_int(1, 200) === 1) {
            try {
                self::prune($conn, 500);
            } catch (Throwable) {
                // 清不掉不影响提交
            }
        }
    }

    /** 删掉过了保留天数的提交记录 */
    public static function prune(string $conn, int $limit): int
    {
        return DB::connection($conn)->table(self::TABLE)
            ->where('created_ts', '<', time() - 86400 * max(8, (int) config('jdy2_automation.keep_days', 30)))->limit($limit)->delete();
    }

    /**
     * 这次写入是从哪来的；null = 不该触发。只认公开的「建一条 / 改一条」接口和内部建单，别的入口一律不触发。
     */
    public static function sourceOf(string $readonlyMode = ''): ?string
    {
        if ($readonlyMode === 'none') {
            return 'docgen';
        }
        $request = request();
        if (trim($request->path(), '/') !== 'api/v1/forms/instances') {
            return null;
        }
        if ($request->headers->get('X-Jdy2-Submit-Source') === 'share') {
            return 'share';
        }

        // 有人在操作：网关转发（带数据权限头或登录凭证）、AI 代填（带数据权限头）。
        // 都没有的是服务自己写的（AI 搭建放示例数据），不触发
        return $request->headers->get('X-Form-Access-Enforce') === '1' || (string) $request->bearerToken() !== '' ? 'user' : null;
    }

    public static function createTable(string $conn): void
    {
        if (Schema::connection($conn)->hasTable(self::TABLE)) {
            return;
        }
        try {
            Schema::connection($conn)->create(self::TABLE, static function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('system_id');
                $t->unsignedBigInteger('column_id');
                $t->string('record_id', 24);
                $t->string('event', 16);
                $t->unsignedInteger('version')->default(0);
                $t->string('source', 16);
                $t->unsignedBigInteger('actor_id')->default(0);
                $t->unsignedBigInteger('occurred_ts');
                $t->unsignedBigInteger('created_ts');
                $t->unique(['system_id', 'record_id', 'event', 'version'], 'jdy2_record_events_once');
                $t->index(['created_ts'], 'jdy2_record_events_created');
            });
        } catch (QueryException $e) {
            // 两个提交同时第一次建表：另一个已经建好了
            if (! Schema::connection($conn)->hasTable(self::TABLE)) {
                throw $e;
            }
        }
    }

    private static function isFlowForm(string $conn, int $systemId, int $columnId): bool
    {
        $table = app(AppObjectNames::class)->columns($systemId);
        try {
            return (string) DB::connection($conn)->table($table)->where('id', $columnId)->value('node_type') === self::FLOW_FORM;
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '42S02') {
                return false;
            }
            throw $e;
        }
    }
}
