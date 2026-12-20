<?php

namespace App\Console\Commands;

use App\Insight\Semantic\SemanticCardRepository;
use App\Insight\Semantic\SemanticEnricher;
use App\Models\AiGenSession;
use Illuminate\Console\Command;

/**
 * 重建 AI 问数用的语义卡。
 *
 *   php artisan ai:insight-semantics --all             所有已发布系统，从蓝图重建
 *   php artisan ai:insight-semantics --session=12      某个会话
 *   php artisan ai:insight-semantics --company=1 --system=35 --from-designer   从设计器最新定义刷新
 *   加 --enrich 让模型补充用途 / 同义词（要调一次 DeepSeek）
 */
class InsightSemanticsCommand extends Command
{
    protected $signature = 'ai:insight-semantics
        {--all : 所有已发布系统}
        {--session= : 只处理这个 AI 会话}
        {--company= : 配合 --system 使用}
        {--system= : 只处理这个系统 app id}
        {--from-designer : 从 forms-service 设计器定义刷新（而不是蓝图）}
        {--enrich : 用模型补充用途与同义词}';

    protected $description = '重建 / 刷新 AI 问数语义卡';

    public function handle(SemanticCardRepository $cards, SemanticEnricher $enricher): int
    {
        $sessions = $this->targetSessions();

        if ($sessions === [] && ! ($this->option('company') && $this->option('system'))) {
            $this->warn('没有可处理的会话：用 --all / --session= / --company= + --system= 指定目标。');

            return self::INVALID;
        }

        $pairs = [];

        foreach ($sessions as $session) {
            $companyId = (int) $session->company_id;
            $systemAppId = (int) $session->target_system_app_id;

            if ($this->option('from-designer')) {
                $stats = $cards->refreshSystem($companyId, $systemAppId);
            } else {
                $stats = $cards->syncFromSession($session);
            }

            $this->line(sprintf('会话 #%d → 系统 %d：%s', $session->id, $systemAppId, json_encode($stats, JSON_UNESCAPED_UNICODE)));
            $pairs[$companyId.':'.$systemAppId] = [$companyId, $systemAppId, (string) ($session->title ?? '')];
        }

        if ($sessions === [] && $this->option('company') && $this->option('system')) {
            $companyId = (int) $this->option('company');
            $systemAppId = (int) $this->option('system');
            $stats = $cards->refreshSystem($companyId, $systemAppId);
            $this->line(sprintf('系统 %d：%s', $systemAppId, json_encode($stats, JSON_UNESCAPED_UNICODE)));
            $pairs[$companyId.':'.$systemAppId] = [$companyId, $systemAppId, ''];
        }

        if ($this->option('enrich')) {
            foreach ($pairs as [$companyId, $systemAppId, $name]) {
                $n = $enricher->enrich($cards->forSystem($companyId, $systemAppId), $name);
                $this->line(sprintf('系统 %d：模型补充 %d 张卡', $systemAppId, $n));
            }
        }

        return self::SUCCESS;
    }

    /** @return list<AiGenSession> */
    private function targetSessions(): array
    {
        $query = AiGenSession::query()
            ->where('target_system_app_id', '>', 0)
            ->where('published_blueprint_id', '>', 0);

        if ($this->option('session')) {
            return $query->where('id', (int) $this->option('session'))->get()->all();
        }

        if ($this->option('system')) {
            $query->where('target_system_app_id', (int) $this->option('system'));
            if ($this->option('company')) {
                $query->where('company_id', (int) $this->option('company'));
            }

            return $query->orderByDesc('id')->limit(1)->get()->all();
        }

        if ($this->option('all')) {
            // 同一系统可能有多个会话（重发布）：取最新的一条。
            // system_app_id 是各企业自己的编号，不同企业会撞号，所以要按「企业 + 系统」去重
            return $query->orderByDesc('id')->get()
                ->unique(fn (AiGenSession $s): string => $s->company_id.':'.$s->target_system_app_id)
                ->values()
                ->all();
        }

        return [];
    }
}
