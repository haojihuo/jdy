<?php

namespace App\SiteContent;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 内容开通：开通官网时在企业里建应用「官网内容」+ 5 张表单（新闻 / 案例 / 项目公示 / 资质证书 / 官网线索）。
 *   - 只调现有接口（AtomicClient）；身份 = 站点 owner_user_id（开通的企业管理员），平台代建的站点没有 owner 时不自动建（等企业管理员点「一键创建」）；
 *   - 幂等续建：site_content_provisions.steps 记下每步的 id；栏目用 client_node_id = site-content-<kind>（company-service 幂等）；
 *     定义只插一次（forms-service 定义接口是 insert-only），已记 definition_id 的不再建；
 *   - 企业已经自己绑了（selected）的那类内容跳过，不建重复表单；
 *   - 失败：状态 partial / failed + 错误一句话，企业或平台可重试（POST /website/content/provision）；兜底 = 选已有表单（ContentBindings::bindExisting）。
 */
final class Provisioner
{
    public function __construct(private readonly ContentBindings $bindings) {}

    /** SiteCreated 监听：开关开着、有 owner 才自动建；任何异常只记日志（不影响开通本身） */
    public function onSiteCreated(Site $site, SiteActor $actor): void
    {
        if (! (bool) config('site_admin.content_auto_provision', true)) {
            return;
        }
        $uid = (int) $site->owner_user_id ?: ($actor->isTenant() ? $actor->userId : 0);
        if ($uid <= 0) {
            return;
        }
        try {
            $this->run((int) $site->company_id, $uid, $actor);
        } catch (Throwable $e) {
            Log::warning('site_content.provision_failed', ['company_id' => $site->company_id, 'error' => class_basename($e)]);
        }
    }

    /** @return array<string, mixed> ContentBindings::state */
    public function run(int $companyId, int $userId, SiteActor $actor): array
    {
        if ($companyId <= 0 || $userId <= 0) {
            throw new SiteException(422, 'CONTENT_NO_OWNER', '缺少建表身份（企业管理员）');
        }
        $lock = Cache::lock('site:content:provision:'.$companyId, 120);
        if (! $lock->get()) {
            throw new SiteException(409, 'CONTENT_PROVISION_BUSY', '正在创建内容表单，请稍等');
        }
        try {
            $row = DB::table('site_content_provisions')->where('company_id', $companyId)->first();
            if ($row === null) {
                DB::table('site_content_provisions')->insert([
                    'company_id' => $companyId, 'status' => 'running', 'user_id' => $userId, 'attempts' => 1, 'steps' => '{}',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $row = DB::table('site_content_provisions')->where('company_id', $companyId)->first();
            } else {
                DB::table('site_content_provisions')->where('company_id', $companyId)->update([
                    'status' => 'running', 'user_id' => $userId, 'attempts' => (int) $row->attempts + 1, 'error' => null, 'updated_at' => now(),
                ]);
            }
            $steps = json_decode((string) ($row->steps ?? '{}'), true) ?: [];
            $appId = $row->app_id !== null ? (int) $row->app_id : 0;
            $client = $this->client($companyId, $userId);
            $existing = DB::table('site_content_bindings')->where('company_id', $companyId)->pluck('source', 'kind')->all();
            $error = null;
            $done = 0;

            try {
                if ($appId <= 0) {
                    $appId = $client->createApp((string) config('site_admin.content_app_name', '官网内容'), '企业官网的新闻、案例、项目公示、资质证书与官网留言（开通官网时自动创建，可在这里录入与管理）');
                    $this->save($companyId, $appId, $steps);
                }
                foreach (ContentKinds::all() as $kind => $k) {
                    if (($existing[$kind] ?? null) === 'selected') {
                        $done++;

                        continue;
                    }
                    $st = is_array($steps[$kind] ?? null) ? $steps[$kind] : [];
                    if ((int) ($st['column_id'] ?? 0) <= 0) {
                        $st['column_id'] = $client->createColumn($appId, $k['form'], 'site-content-'.$kind);
                        $steps[$kind] = $st;
                        $this->save($companyId, $appId, $steps);
                    }
                    if ((int) ($st['definition_id'] ?? 0) <= 0) {
                        $st['definition_id'] = $client->createDefinition($appId, (int) $st['column_id'], ContentKinds::document($kind));
                        $steps[$kind] = $st;
                        $this->save($companyId, $appId, $steps);
                    }
                    if (empty($st['published'])) {
                        $client->publishForm($appId, (int) $st['column_id']);
                        $st['published'] = true;
                        $steps[$kind] = $st;
                        $this->save($companyId, $appId, $steps);
                    }
                    $this->bindings->record($companyId, $kind, $appId, (int) $st['column_id'], (int) $st['definition_id'], 'provisioned', $k['form'], $k['slot_map'], $userId);
                    $done++;
                }
            } catch (SiteException $e) {
                $error = $e->getMessage();
            }

            $status = $error === null ? 'done' : ($done > 0 || $appId > 0 ? 'partial' : 'failed');
            DB::table('site_content_provisions')->where('company_id', $companyId)->update([
                'status' => $status, 'error' => $error !== null ? mb_substr($error, 0, 500) : null, 'updated_at' => now(),
            ]);
            SiteAudit::record($actor, 'content.provision', null, ['company_id' => $companyId, 'status' => $status, 'app_id' => $appId ?: null, 'forms' => $done], $error === null ? 'success' : 'fail', 2);

            return $this->bindings->state($companyId);
        } finally {
            $lock->release();
        }
    }

    /** 测试可替换 */
    protected function client(int $companyId, int $userId): AtomicClient
    {
        return new AtomicClient($companyId, $userId);
    }

    private function save(int $companyId, int $appId, array $steps): void
    {
        DB::table('site_content_provisions')->where('company_id', $companyId)->update([
            'app_id' => $appId ?: null, 'steps' => json_encode($steps === [] ? (object) [] : $steps), 'updated_at' => now(),
        ]);
    }
}
