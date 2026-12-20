<?php

namespace App\Domain\Generation\DemoData;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Prompt\DemoDataPrompt;
use App\Domain\Generation\SessionService;
use App\Infrastructure\Llm\ModelGateway;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * 演示数据：ai-service 这边只管「填表顺序」和「编每一张表的内容」。
 *
 * 真正写进租户库的是网关（它才有表单定义 id、企业成员、写接口的权限），
 * 所以这里的两个入口都是给网关调的：
 *  - plan()：按已发布的那版蓝图，给出拓扑排好序的表单清单与字段说明
 *  - rows()：给一张表单编 N 行，关联字段用序号指向网关传来的父表样例
 */
class DemoDataService
{
    public const DEFAULT_ROWS = 6;

    public const MAX_ROWS = 10;

    public function __construct(
        private readonly ModelGateway $client,
        private readonly BlueprintRepository $blueprints,
        private readonly SessionService $sessions,
    ) {}

    /** @return array<string, mixed> */
    public function plan(AiGenSession $session): array
    {
        return DemoDataPlan::build($this->publishedBlueprint($session));
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $parentSamples  formKey → 已写入的父表行（展示值）
     * @return array{form_key: string, rows: array<int, array<string, mixed>>, notes: array<int, string>}
     */
    public function rows(AiGenSession $session, string $formKey, array $parentSamples, int $count, string $hint = ''): array
    {
        $plan = $this->plan($session);
        $form = null;

        foreach ($plan['forms'] as $candidate) {
            if ($candidate['key'] === $formKey) {
                $form = $candidate;

                break;
            }
        }

        if ($form === null) {
            throw new InvalidArgumentException("表单 {$formKey} 不在演示数据计划里（可能没有字段）。");
        }

        // 复测 F11（会话 77 演示数据）：宽表（整改单 30 多项 + 明细）10 行编出来超过输出上限，JSON 被截断、修复一轮也截断，
        // 整张表一行都没有，看板上整改相关的全是 0。按表的宽度先估一下一次能放几行；还是截断就减半再问一次
        $count = max(1, min(self::MAX_ROWS, $count, self::rowsThatFit($form)));
        $today = new DateTimeImmutable('today');
        $prompt = new DemoDataPrompt;
        $ask = fn (int $n) => $this->client->chatJson([
            ['role' => 'system', 'content' => $prompt->system()],
            ['role' => 'user', 'content' => $prompt->user($form, [
                'app' => $plan['app'],
                'today' => $today->format('Y-m-d'),
                'count' => $n,
                'parent_samples' => $parentSamples,
                'hint' => $hint,
            ])],
        ], $prompt->options() + ['model' => $this->client->defaultModel()]);

        try {
            $result = $ask($count);
        } catch (\App\Infrastructure\DeepSeek\DeepSeekException $e) {
            if ($count <= 3 || ! str_contains($e->getMessage(), '不是合法 JSON')) {
                throw $e;
            }
            $count = max(3, intdiv($count, 2));
            $result = $ask($count);
        }

        $this->sessions->addUsage($session, $result->usage, $result->model);

        $normalized = (new DemoDataRowValidator($today))->normalize($form, $parentSamples, $result->json(), $count);
        // W2：报表要用的几列整理出像样的分布（下拉有多有少、日期散在半年里、有到期有过期），看板一打开就好看
        $normalized['rows'] = DemoDataShaper::shape($form, $normalized['rows'], $today);

        return [
            'form_key' => $formKey,
            'rows' => $normalized['rows'],
            'notes' => $normalized['notes'],
        ];
    }

    /** 一次能编几行：按每行大约要多少输出估（主表每项约 22 token，明细每列按 3 行算），留出余量 */
    public static function rowsThatFit(array $form): int
    {
        $root = count((array) ($form['fields'] ?? []));
        $sub = 0;
        foreach ((array) ($form['subforms'] ?? []) as $s) {
            $sub += count((array) ($s['fields'] ?? []));
        }
        $perRow = max(1, 22 * $root + 66 * $sub);

        return max(3, intdiv(6500, $perRow));
    }

    private function publishedBlueprint(AiGenSession $session): \App\Domain\Generation\Blueprint\Blueprint
    {
        $record = AiGenBlueprint::query()
            ->where('session_id', $session->id)
            ->whereKey($session->published_blueprint_id)
            ->first();

        if ($record !== null && is_array($record->blueprint_json)) {
            return \App\Domain\Generation\Blueprint\Blueprint::fromArray($record->blueprint_json);
        }

        // 还没发布过（理论上网关不会在这时候来问），退回最新蓝图
        return $this->blueprints->latest($session);
    }
}
