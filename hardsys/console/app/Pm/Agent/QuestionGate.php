<?php

namespace App\Pm\Agent;

use App\Llm\ChatRequest;
use App\Models\HsPmSession;
use App\Models\HsQuestion;
use App\Models\HsRequirement;
use App\Models\HsResearchCard;
use App\Pm\Llm;
use Throwable;

/**
 * 提问质量门（方案 §3.1「提问不设上限，但每一问都要有依据」）：
 *  1) 本地硬规则：必须挂到存在的检查项、该项未答满、不与历史问题重复、必须有「为什么问」；
 *  2) 第二意见（另一家模型）：剔除「研究就能查到的」「用户已经答过的」「与本系统无关的」，并润色选项。
 */
final class QuestionGate
{
    public const MAX_PER_ROUND = 5;

    public function __construct(private readonly Llm $llm) {}

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array{kept: list<array<string, mixed>>, dropped: list<array{question: string, reason: string}>}
     */
    public function filter(HsPmSession $s, array $candidates, HsRequirement $req): array
    {
        $checklist = [];
        foreach ($req->checklist as $it) {
            $checklist[$it['key']] = $it;
        }
        $history = HsQuestion::query()->where('session_id', $s->id)->get(['question', 'checklist_key', 'status', 'answer']);
        $kept = [];
        $dropped = [];
        foreach ($candidates as $c) {
            if (! is_array($c)) {
                continue;
            }
            $key = (string) ($c['checklist_key'] ?? '');
            $q = trim((string) ($c['question'] ?? ''));
            $why = trim((string) ($c['why'] ?? ''));
            if ($q === '') {
                continue;
            }
            if ($key === '' || ! isset($checklist[$key])) {
                $dropped[] = ['question' => $q, 'reason' => "没有挂到有效检查项（{$key}）"];

                continue;
            }
            if ((float) ($checklist[$key]['confidence'] ?? 0) >= 0.95) {
                $dropped[] = ['question' => $q, 'reason' => '该检查项已经确认过'];

                continue;
            }
            if ($why === '') {
                $dropped[] = ['question' => $q, 'reason' => '没有说明为什么问'];

                continue;
            }
            $dup = false;
            foreach ($history as $h) {
                similar_text($this->norm($q), $this->norm((string) $h->question), $pct);
                // 同一检查项只问一次：已答 / 已默认 / 还挂着没答（pending）都算重复，只有被 skipped 的才允许换个问法再问
                if ($pct >= 80 || ($h->checklist_key === $key && in_array($h->status, ['pending', 'answered', 'defaulted'], true))) {
                    $dup = true;
                    break;
                }
            }
            if (! $dup) {
                foreach ($kept as $k) {
                    if ($k['checklist_key'] === $key) {
                        $dup = true;   // 同一批里两个问题挂同一检查项，只留第一个
                        break;
                    }
                }
            }
            if ($dup) {
                $dropped[] = ['question' => $q, 'reason' => '与已问 / 已答过的问题重复'];

                continue;
            }
            $options = [];
            foreach ((array) ($c['options'] ?? []) as $o) {
                if (is_array($o) && trim((string) ($o['label'] ?? '')) !== '') {
                    $options[] = ['value' => mb_substr((string) ($o['value'] ?? $o['label']), 0, 100), 'label' => mb_substr((string) $o['label'], 0, 200), 'note' => isset($o['note']) ? mb_substr((string) $o['note'], 0, 300) : null];
                }
            }
            $kept[] = [
                'checklist_key' => $key,
                'question' => mb_substr($q, 0, 500),
                'why' => mb_substr($why, 0, 800),
                'options' => $options,
                'recommended' => isset($c['recommended']) ? mb_substr((string) $c['recommended'], 0, 200) : null,
                'recommend_reason' => isset($c['recommend_reason']) ? mb_substr((string) $c['recommend_reason'], 0, 500) : null,
                'weight' => (int) ($checklist[$key]['weight'] ?? 3),
                'confidence' => (float) ($checklist[$key]['confidence'] ?? 0),
            ];
        }
        // 先问权重高、置信低的
        usort($kept, fn (array $a, array $b): int => ($b['weight'] * (1 - $b['confidence'])) <=> ($a['weight'] * (1 - $a['confidence'])));
        $kept = array_slice($kept, 0, self::MAX_PER_ROUND);

        if ($kept !== []) {
            try {
                [$kept, $more] = $this->secondOpinion($s, $kept, $history->all());
                $dropped = array_merge($dropped, $more);
            } catch (Throwable) {
                // 第二意见失败不阻塞提问
            }
        }

        return ['kept' => array_values($kept), 'dropped' => $dropped];
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<array{question: string, reason: string}>} */
    private function secondOpinion(HsPmSession $s, array $kept, array $history): array
    {
        $claims = [];
        foreach (HsResearchCard::query()->where('session_id', $s->id)->whereIn('status', ['done', 'unverified'])->get() as $card) {
            foreach (array_slice((array) $card->findings, 0, 15) as $f) {
                $claims[] = "[{$card->term}] {$f['claim']}";
            }
        }
        $hist = array_map(fn ($h): string => "Q: {$h->question}".($h->answer ? " / A: {$h->answer}" : " ({$h->status})"), $history);
        $system = '你是产品经理的审稿人。审查即将向客户提出的问题。对每个问题判定 keep 或 drop：drop 的理由只能是三种——「研究结论里已经有答案」「客户已经回答过」「与这套系统无关」。keep 的可以润色 question / options / recommended（更口语、选项互斥、推荐项有理由），但不要改 checklist_key 和 why 的事实。只输出 JSON：{"decisions":[{"index":0,"keep":true,"reason":"","question":"","options":[{"value":"","label":"","note":""}],"recommended":"","recommend_reason":""}]}';
        $user = "系统需求：{$s->brief}\n\n研究结论（客户不必回答的事）：\n".implode("\n", array_slice($claims, 0, 80))."\n\n历史问答：\n".implode("\n", array_slice($hist, -30))."\n\n待审问题：\n".json_encode(array_map(fn (array $k, int $i): array => ['index' => $i] + $k, $kept, array_keys($kept)), JSON_UNESCAPED_UNICODE);
        $j = $this->llm->json($s, 'pm_brain', ChatRequest::prompt($user, $system)->with(['maxTokens' => 4000, 'effort' => 'high']), 'reviewer', 'question_review');
        $out = [];
        $dropped = [];
        $decided = [];
        foreach ((array) ($j['decisions'] ?? []) as $d) {
            if (! is_array($d) || ! isset($d['index']) || ! isset($kept[(int) $d['index']])) {
                continue;
            }
            $i = (int) $d['index'];
            $decided[$i] = true;
            if (! ($d['keep'] ?? true)) {
                $dropped[] = ['question' => $kept[$i]['question'], 'reason' => '第二意见：'.mb_substr((string) ($d['reason'] ?? ''), 0, 200)];

                continue;
            }
            $k = $kept[$i];
            if (! empty($d['question'])) {
                $k['question'] = mb_substr((string) $d['question'], 0, 500);
            }
            if (! empty($d['options']) && is_array($d['options'])) {
                $k['options'] = array_values(array_filter(array_map(fn ($o) => is_array($o) && ! empty($o['label']) ? ['value' => mb_substr((string) ($o['value'] ?? $o['label']), 0, 100), 'label' => mb_substr((string) $o['label'], 0, 200), 'note' => isset($o['note']) ? mb_substr((string) $o['note'], 0, 300) : null] : null, $d['options'])));
            }
            if (! empty($d['recommended'])) {
                $k['recommended'] = mb_substr((string) $d['recommended'], 0, 200);
            }
            if (! empty($d['recommend_reason'])) {
                $k['recommend_reason'] = mb_substr((string) $d['recommend_reason'], 0, 500);
            }
            $out[] = $k;
        }
        // reviewer 漏判的保留原样
        foreach ($kept as $i => $k) {
            if (! isset($decided[$i])) {
                $out[] = $k;
            }
        }

        return [$out, $dropped];
    }

    private function norm(string $t): string
    {
        return preg_replace('/[\s\p{P}]+/u', '', mb_strtolower($t)) ?? '';
    }
}
