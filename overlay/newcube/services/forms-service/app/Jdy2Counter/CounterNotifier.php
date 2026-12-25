<?php

namespace App\Jdy2Counter;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件：通知企业管理员（平台统一的发通知接口，和 docgen-service 的 Jdy2Notify 同一个）。
 * 只发站内信，不带微信模板消息。发不出去只记日志，单子照常。地址没配就不发；隔离环境里地址写死成假的。
 */
class CounterNotifier
{
    /** @param array{system_id: int, column_id: int, record_id: string, message: string, targets: list<array<string, mixed>>} $what 哪张单、牵涉哪几条记录 */
    public function review(int $companyId, array $what): void
    {
        Log::warning('jdy2.counter.review', ['company_id' => $companyId] + $what);
        $names = implode('」「', array_unique(array_column($what['targets'], 'field_label')));
        $this->send($companyId, '有一张单的自动加减要人工核对', $what['message'].($names === '' ? '' : "牵涉的数：「{$names}」。").'处理办法：打开这张表单的「自动加减」，看「待核对」。', 'jdy2-counter-review:'.$companyId.':'.$what['record_id'].':'.date('Ymd'));
    }

    /** 允许超出、但要提醒的：同一个数一小时最多说一次，免得刷屏 @param list<string> $labels */
    public function exceeded(int $companyId, string $recordId, array $labels): void
    {
        $key = 'jdy2-counter-over:'.$companyId.':'.sha1(implode('|', $labels)).':'.date('YmdH');
        try {
            if (! Cache::add($key, 1, 3600)) {
                return;
            }
        } catch (\Throwable) {
            // 缓存不可用：靠对方按键去重
        }
        $this->send($companyId, '自动加减：有数量超出了限制', '「'.implode('」「', $labels).'」因为新提交的单子超出了设置的范围，单子已经照常保存，请核实。一小时内同样的提醒只发一次。', $key);
    }

    /** 规则被停用。现有通道只能发给企业主和超级管理员，只管部分系统的管理员收不到；不写改的是哪张表、哪个数 */
    public function disabled(int $companyId, int $ruleId, string $rule, string $actor, string $time): void
    {
        $this->send($companyId, '自动加减规则已停用', '「'.$rule.'」在 '.$time.' 被'.($actor === '' ? '管理员' : ' '.$actor.' ').'停用。停用后新提交的单子不再加减，被它加减的那张表，数会对不上实际；以前算过的单子不受影响。如果不该停，请尽快重新启用并核对起点。',
            'jdy2-counter-off:'.$companyId.':'.$ruleId.':'.$time);
    }

    private function send(int $companyId, string $title, string $content, string $key): void
    {
        $url = trim((string) config('jdy2_counter.notify_url', ''));
        $token = (string) config('jdy2_audit.internal_token', '');
        if ($url === '' || $token === '') {
            Log::info('jdy2.counter.notify_not_configured', ['key' => $key]);

            return;
        }
        try {
            $res = Http::timeout(4)->connectTimeout(1)->acceptJson()->withHeaders(['X-Internal-Service-Token' => $token, 'X-Service-Name' => 'forms-service'])
                ->post($url, ['company_id' => $companyId, 'user_ids' => [], 'to_admins' => true, 'wechat' => false, 'title' => $title, 'content' => $content, 'link' => '', 'level' => 'normal', 'source' => '自动加减', 'idempotency_key' => mb_substr($key, 0, 160)]);
            if (! $res->successful() || $res->json('ok') !== true) {
                Log::warning('jdy2.counter.notify_failed', ['key' => $key, 'status' => $res->status()]);
            }
        } catch (\Throwable $e) {
            Log::warning('jdy2.counter.notify_failed', ['key' => $key, 'error' => class_basename($e)]);
        }
    }
}
