<?php

namespace App\Jdy2;

use App\Infrastructure\Mongo\MongoBsonJson;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

/**
 * jdy2-auto：改一张单的正文时，写的那一下单子必须还是检查时看到的样子（状态和主表内容都没变）。
 *
 * 检查和写入之间别人可能刚好提交、修改或删除了这张单：不拦的话，没查过的内容会进已提交的单，或者把它改回草稿。
 * 正文每次写都会换 updated_at（毫秒），所以拿「状态 + updated_at」做写入条件，由 Mongo 在一条语句里判断，不加锁。
 * 只是修改时刻变了、内容没变（别人改了明细、或者存了一样的内容）不算冲突，换上新的时刻再写一次。
 */
final class GuardedInstanceWrite
{
    /** 校验规则（或导入）检查时看到的样子：{id, status, root}，status 为 null 表示没看 */
    private const SEEN = 'jdy2_instance_seen';

    /** 普通表单已提交的单子带 submit_mode=draft 来改时，返回里多带的说明 */
    public const DRAFT_IGNORED = ['draft_ignored' => true, 'draft_ignored_message' => '这张单已经提交过，内容已保存，状态仍是「已提交」'];

    public static function see(?Request $request, string $id, ?string $status, array $root): void
    {
        $request?->attributes->set(self::SEEN, ['id' => strtolower($id), 'status' => $status, 'root' => $root]);
    }

    /**
     * 前面检查规则时看到的，和现在读到的是不是同一个样子。没检查过规则的返回 true。
     * 这次写完和现在一模一样（同一个请求连点两次）也算没问题。
     */
    public static function unchangedSinceSeen(?Request $request, string $id, array $main, string $finalStatus, array $finalRoot): bool
    {
        $seen = $request?->attributes->get(self::SEEN);
        if (! is_array($seen) || $seen['id'] !== strtolower($id)) {
            return true;
        }
        [$status, $root] = self::view($main);
        $own = array_flip(self::computed($main));   // 由系统加减的数随时在变，不算「被别人改过」

        return (($seen['status'] === null || $seen['status'] === $status) && array_diff_key($seen['root'], $own) === $root)
            || ($finalStatus === $status && array_diff_key($finalRoot, $own) === $root);
    }

    /**
     * @param  array<string, mixed>  $main  检查时读到的正文（TenantMongoWriter::findOneById 的返回）
     * @param  array<string, mixed>  $set  要改的键；空数组 = 只确认没变并记下修改时刻
     * @param  array<string, mixed>  $where  写的时候还要满足的条件
     * @return bool false = 单子已经不是检查时的样子，什么都没有写
     */
    public static function write(string $dsn, string $dbName, string $collection, string $id, array $main, array $set, array $where = []): bool
    {
        $set = self::keepComputed($main, $set);
        $manager = new Manager($dsn);
        $oid = new ObjectId($id);
        for ($try = 0; $try < 5; $try++) {
            $doc = $manager->executeQuery($dbName.'.'.$collection, new Query(['_id' => $oid], ['limit' => 1, 'projection' => ['status' => 1, 'root_values' => 1, 'updated_at' => 1, 'jdy2_counter_seq' => 1]]))->toArray()[0] ?? null;
            if ($doc === null || self::view(MongoBsonJson::normalize((array) $doc)) !== self::view($main)) {
                return false;
            }
            // 时刻一定往前走：同一毫秒里的两次写也分得出先后
            $was = $doc->updated_at ?? null;
            $now = (int) (microtime(true) * 1000);
            $next = $was instanceof UTCDateTime ? max($now, (int) (string) $was + 1) : $now;
            $bulk = new BulkWrite;
            $bulk->update(['_id' => $oid, 'status' => $doc->status ?? null, 'updated_at' => $was] + $where, ['$set' => ['updated_at' => new UTCDateTime($next)] + $set], ['multi' => false]);
            if ($manager->executeBulkWrite($dbName.'.'.$collection, $bulk)->getMatchedCount() === 1) {
                return true;   // 看的是「找到了几条」，不是「改了几条」：内容没变化也算写成
            }
        }

        return false;
    }

    /**
     * 没写成的时候再看一眼：现在库里的状态和主表内容，是不是已经和这次要存的一模一样（同一个请求连点两下）。
     * 第一下可能刚占了版本、正文还没写进去：库里还是原来的样子就等一小会儿再看，最多约 0.4 秒；变成了别的内容马上算冲突。
     */
    public static function alreadySaved(string $dsn, string $dbName, string $collection, string $id, array $main, array $set, array $serials = []): bool
    {
        $manager = new Manager($dsn);
        for ($try = 0; $try < 8; $try++) {
            $try === 0 || usleep(50000);
            $doc = $manager->executeQuery($dbName.'.'.$collection, new Query(['_id' => new ObjectId($id)], ['limit' => 1, 'projection' => ['status' => 1, 'root_values' => 1, 'jdy2_counter_seq' => 1]]))->toArray()[0] ?? null;
            $now = $doc === null ? null : self::view(MongoBsonJson::normalize((array) $doc));
            // 刚领的流水号：连点两下各领一个，号不一样不算内容不同；库里得已经有号
            foreach ($serials as $code) {
                if (isset($set['root_values'][$code]) && ($now[1][$code] ?? '') !== '') {
                    $set['root_values'][$code] = $now[1][$code];
                }
            }
            if ($now === self::view(['jdy2_counter_seq' => ($now === null ? [] : (array) ($doc->jdy2_counter_seq ?? []))] + $set + $main)) {
                return true;
            }
            if ($now !== self::view($main)) {
                return false;
            }
        }

        return false;
    }

    /**
     * 索引行的 updated_at 只到秒，页面拿它判断「打开以后有没有人改过」。每次保存至少往前走一秒，同一秒里的两次修改才分得出来。
     */
    public static function nextUpdatedAt(string $conn): mixed
    {
        $db = DB::connection($conn);
        $now = Carbon::now();

        return $db->getDriverName() === 'mysql'
            ? $db->raw("GREATEST('".$now->format('Y-m-d H:i:s')."', COALESCE(`updated_at` + INTERVAL 1 SECOND, '".$now->format('Y-m-d H:i:s')."'))")
            : $now;
    }

    /** 这条记录上由系统加减的那些数（存储标识）；只有被规则改过的记录才有 */
    private static function computed(array $doc): array
    {
        return array_map('strval', array_keys((array) ($doc['jdy2_counter_seq'] ?? [])));
    }

    /** 整份主表写回去会把系统刚算好的数盖成旧值：有这种数的记录，改成逐项写，绕开它们 */
    private static function keepComputed(array $main, array $set): array
    {
        $own = self::computed($main);
        if ($own === [] || ! is_array($set['root_values'] ?? null)) {
            return $set;
        }
        foreach (array_diff_key($set['root_values'], array_flip($own)) as $k => $v) {
            if ((string) $k === '' || strpbrk((string) $k, '.$') !== false) {
                continue;   // 这种键没法逐项写；表单字段的标识里也没有
            }
            $set['root_values.'.$k] = $v;
        }
        unset($set['root_values']);

        return $set;
    }

    /** @return array{0: string, 1: array<string|int, mixed>} */
    private static function view(array $doc): array
    {
        return [(string) ($doc['status'] ?? ''), array_diff_key(is_array($doc['root_values'] ?? null) ? $doc['root_values'] : [], array_flip(self::computed($doc)))];
    }
}
