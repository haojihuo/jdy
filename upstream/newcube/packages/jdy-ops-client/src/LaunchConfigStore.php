<?php

namespace Jdy2\OpsClient;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * 「上线准备」的配置存放（product/32 C1）：收款、邮箱这类带密钥、又要各台机器一起生效的配置。
 *
 * 为什么不写 jdy2.conf / .env：配置变更执行器（37）按规定不碰密钥、多机布局下也不开；这里存在服务自己的库里，
 * 用服务的 APP_KEY 加密（各台机器的 APP_KEY 相同，cluster-secrets.sh 保证），读库即生效，不用重启、不用逐台改文件。
 *
 * 三张表（每个用到的服务各建一份，见 createTables）：
 *   launch_configs           每项一行：version（乐观锁）、active_rev_id（正在用的）、candidate_rev_id（填了还没测过的）
 *   launch_config_revisions  每次保存一版，payload 是密文，只增不改；回退 = 把 active_rev_id 指回上一版
 *   launch_config_hosts      各台机器最近一次「读得到、解得开」的记录
 *
 * 流程：save（只进 candidate，不影响正在用的）→ 测试通过 → activate → 核对各机器 → 不行就 rollback。
 * 明文只在 values() 的返回值里，绝不进日志、审计、接口返回。
 */
final class LaunchConfigStore
{
    public const CONFLICT = 'LAUNCH_CONFLICT';

    public static function createTables(): void
    {
        if (! Schema::hasTable('launch_configs')) {
            Schema::create('launch_configs', function (Blueprint $t): void {
                $t->string('item', 32)->primary();
                $t->unsignedInteger('version')->default(0);
                $t->unsignedBigInteger('active_rev_id')->nullable();
                $t->unsignedBigInteger('candidate_rev_id')->nullable();
                $t->boolean('enabled')->default(true);
                $t->boolean('last_test_ok')->nullable();
                $t->string('last_test_code', 48)->nullable();
                $t->string('last_test_message', 300)->nullable();
                $t->timestamp('last_test_at')->nullable();
                $t->unsignedBigInteger('updated_by')->default(0);
                $t->string('updated_by_name', 64)->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('launch_config_revisions')) {
            Schema::create('launch_config_revisions', function (Blueprint $t): void {
                $t->id();
                $t->string('item', 32)->index();
                $t->longText('payload');
                $t->unsignedBigInteger('created_by')->default(0);
                $t->timestamp('activated_at')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('launch_config_hosts')) {
            Schema::create('launch_config_hosts', function (Blueprint $t): void {
                $t->string('host', 64);
                $t->string('item', 32);
                $t->unsignedBigInteger('rev_id')->default(0);
                $t->boolean('ok')->default(false);
                $t->timestamp('seen_at')->nullable();
                $t->primary(['host', 'item']);
            });
        }
    }

    public static function dropTables(): void
    {
        foreach (['launch_config_hosts', 'launch_config_revisions', 'launch_configs'] as $t) {
            Schema::dropIfExists($t);
        }
    }

    public function row(string $item): ?object
    {
        return DB::table('launch_configs')->where('item', $item)->first();
    }

    /**
     * 正在用的值；没有、停用、解不开都返回 null。
     *
     * @return array{rev: int, values: array<string, string>}|null
     */
    public function active(string $item): ?array
    {
        $row = $this->row($item);
        if ($row === null || ! $row->enabled || $row->active_rev_id === null) {
            return null;
        }

        return $this->revision((int) $row->active_rev_id, $item);
    }

    /** @return array{rev: int, values: array<string, string>}|null */
    public function revision(int $revId, string $item): ?array
    {
        $payload = $revId > 0 ? DB::table('launch_config_revisions')->where('id', $revId)->where('item', $item)->value('payload') : null;
        if (! is_string($payload)) {
            return null;
        }
        try {
            $v = json_decode(Crypt::decryptString($payload), true);
        } catch (Throwable) {
            return null; // 这台机器的密钥不对：按「没配」处理，不把密文或异常内容带出去
        }

        return is_array($v) ? ['rev' => $revId, 'values' => array_map('strval', $v)] : null;
    }

    /**
     * 生效过的各版（新 → 旧）：换商户号以后，老单子的回调、退款还要用当时那一版。
     *
     * @return list<array{rev: int, values: array<string, string>}>
     */
    public function everActive(string $item, int $limit = 6): array
    {
        $out = [];
        foreach (DB::table('launch_config_revisions')->where('item', $item)->whereNotNull('activated_at')->orderByDesc('activated_at')->orderByDesc('id')->limit($limit)->pluck('id') as $id) {
            $r = $this->revision((int) $id, $item);
            if ($r !== null) {
                $out[] = $r;
            }
        }

        return $out;
    }

    /** 最新填写的一版（没测过的优先），编辑时「留空 = 不改」用 @return array{rev: int, values: array<string, string>}|null */
    public function latest(string $item): ?array
    {
        $row = $this->row($item);
        $id = (int) ($row->candidate_rev_id ?? $row->active_rev_id ?? 0);

        return $id > 0 ? $this->revision($id, $item) : null;
    }

    /**
     * 存一版新的（candidate）。$build(旧值|null) 返回要存的完整值；在行锁里调用，两个人同时改只有一个成功。
     *
     * @param  callable(array<string, string>|null): array<string, string>  $build
     */
    public function save(string $item, int $version, callable $build, int $actor, string $actorName = ''): object
    {
        DB::table('launch_configs')->insertOrIgnore(['item' => $item, 'version' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return DB::transaction(function () use ($item, $version, $build, $actor, $actorName): object {
            $row = $this->locked($item, $version);
            $old = $this->latest($item);
            $values = $build($old['values'] ?? null);
            $rev = DB::table('launch_config_revisions')->insertGetId([
                'item' => $item, 'payload' => Crypt::encryptString((string) json_encode($values, JSON_UNESCAPED_UNICODE)),
                'created_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('launch_configs')->where('item', $item)->update([
                'version' => (int) $row->version + 1, 'candidate_rev_id' => $rev,
                'last_test_ok' => null, 'last_test_code' => null, 'last_test_message' => null, 'last_test_at' => null,
                'updated_by' => $actor, 'updated_by_name' => mb_substr($actorName, 0, 64), 'updated_at' => now(),
            ]);

            return $this->row($item);
        });
    }

    /** 记一次没通过的测试。正在用的那一版不动；$disable = 正在用的就是这版且对方明确拒绝，停掉它免得客户付不了 */
    public function failed(string $item, int $version, string $code, string $message, bool $disable = false): object
    {
        return DB::transaction(function () use ($item, $version, $code, $message, $disable): object {
            $this->locked($item, $version);
            DB::table('launch_configs')->where('item', $item)->update([
                'last_test_ok' => false, 'last_test_code' => mb_substr($code, 0, 48), 'last_test_message' => mb_substr($message, 0, 300), 'last_test_at' => now(),
                'updated_at' => now(),
            ] + ($disable ? ['enabled' => false] : []));

            return $this->row($item);
        });
    }

    /**
     * 测试通过后切换到 $revId，并核对各机器；$verify 返回 null = 都好，字符串 = 哪里没生效 → 自动回到切换前的样子。
     *
     * @param  callable(int): ?string  $verify
     * @return array{ok: bool, row: object, message: string}
     */
    public function activate(string $item, int $version, int $revId, string $message, callable $verify): array
    {
        // 切换前先让各机器试读这一版：读不到就根本不切
        $bad = $this->guarded($verify, $revId);
        if ($bad !== null) {
            return ['ok' => false, 'row' => $this->failed($item, $version, 'HOST_NOT_READY', $bad.'。原来的配置没有动。'), 'message' => $bad];
        }
        $before = DB::transaction(function () use ($item, $version, $revId, $message): object {
            $row = $this->locked($item, $version);
            DB::table('launch_config_revisions')->where('id', $revId)->update(['activated_at' => now(), 'updated_at' => now()]);
            DB::table('launch_configs')->where('item', $item)->update([
                'version' => (int) $row->version + 1, 'active_rev_id' => $revId, 'candidate_rev_id' => null, 'enabled' => true,
                'last_test_ok' => true, 'last_test_code' => 'OK', 'last_test_message' => mb_substr($message, 0, 300), 'last_test_at' => now(), 'updated_at' => now(),
            ]);

            return $row;
        });
        $bad = $this->guarded($verify, $revId);
        if ($bad === null) {
            return ['ok' => true, 'row' => $this->row($item), 'message' => $message];
        }
        $row = DB::transaction(function () use ($item, $before, $revId, $bad): object {
            $cur = DB::table('launch_configs')->where('item', $item)->lockForUpdate()->first();
            if ((int) $cur->version === (int) $before->version + 1) { // 这期间别人又改了，就不覆盖别人的
                DB::table('launch_configs')->where('item', $item)->update([
                    'version' => (int) $cur->version + 1, 'active_rev_id' => $before->active_rev_id,
                    'candidate_rev_id' => (int) $before->active_rev_id === $revId ? null : $revId, 'enabled' => $before->enabled,
                    'last_test_ok' => false, 'last_test_code' => 'ROLLED_BACK', 'last_test_message' => mb_substr($bad.'。已自动恢复原来的配置。', 0, 300),
                    'last_test_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $this->row($item);
        });

        return ['ok' => false, 'row' => $row, 'message' => $bad];
    }

    /** 停用（客户侧立即看不到）。值还在，重新测试通过就恢复 */
    public function disable(string $item, int $version, int $actor, string $actorName = ''): object
    {
        return DB::transaction(function () use ($item, $version, $actor, $actorName): object {
            $row = $this->locked($item, $version);
            DB::table('launch_configs')->where('item', $item)->update([
                'version' => (int) $row->version + 1, 'enabled' => false, 'last_test_ok' => null, 'last_test_code' => 'DISABLED',
                'last_test_message' => null, 'updated_by' => $actor, 'updated_by_name' => mb_substr($actorName, 0, 64), 'updated_at' => now(),
            ]);

            return $this->row($item);
        });
    }

    /** 这台机器能不能读到并解开各项（定时任务、接口各记一次） @param list<string> $items */
    public function heartbeat(array $items): void
    {
        $host = mb_substr((string) (gethostname() ?: 'unknown'), 0, 64);
        foreach ($items as $item) {
            $row = $this->row($item);
            if ($row === null || $row->active_rev_id === null) {
                continue;
            }
            DB::table('launch_config_hosts')->upsert([[
                'host' => $host, 'item' => $item, 'rev_id' => (int) $row->active_rev_id,
                'ok' => $this->revision((int) $row->active_rev_id, $item) !== null, 'seen_at' => now(),
            ]], ['host', 'item'], ['rev_id', 'ok', 'seen_at']);
        }
    }

    /** @return list<array{host: string, ok: bool, current: bool, seen_at: string}> */
    public function hosts(string $item): array
    {
        $rev = (int) ($this->row($item)->active_rev_id ?? 0);

        return $rev === 0 ? [] : DB::table('launch_config_hosts')->where('item', $item)->where('seen_at', '>', now()->subDay())->orderBy('host')->get()
            ->map(fn ($h) => ['host' => (string) $h->host, 'ok' => (bool) $h->ok, 'current' => (int) $h->rev_id === $rev, 'seen_at' => (string) $h->seen_at])->all();
    }

    private function locked(string $item, int $version): object
    {
        $row = DB::table('launch_configs')->where('item', $item)->lockForUpdate()->first();
        if ($row === null || (int) $row->version !== $version) {
            throw new RuntimeException(self::CONFLICT);
        }

        return $row;
    }

    private function guarded(callable $verify, int $revId): ?string
    {
        try {
            return $verify($revId);
        } catch (Throwable) {
            return '核对各台机器时出错';
        }
    }

    /** 掩码：只露末 4 位；太短的和整段密钥文件不露 */
    public static function mask(string $v): string
    {
        $v = trim($v);
        if ($v === '') {
            return '';
        }
        if (str_contains($v, '-----') || mb_strlen($v) > 200 || mb_strlen($v) < 10) {
            return '••••••••';
        }

        return '••••••••'.mb_substr($v, -4);
    }
}
