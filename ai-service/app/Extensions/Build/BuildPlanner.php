<?php

namespace App\Extensions\Build;

use App\Models\AiTool;
use App\Models\AiToolVersion;
use App\Tools\Templates\TemplateRegistry;

/**
 * 听完一句话，决定下一步做什么。只看、不改、不调模型：PlanGate 也用它判断这一句要不要花钱。
 *
 * 返回 {do, model, meta, …}：do 是下一步，model=true 表示要调模型，meta 是记住的内容（已合并这一句）。
 */
class BuildPlanner
{
    public const MAX_ASKS = 2;

    public function __construct(private readonly CertFields $certs, private readonly TemplateRegistry $templates) {}

    /**
     * @param  array{text?: string, answers?: array<string, string>, target?: array<string, mixed>|null, images?: list<string>}  $in
     * @return array<string, mixed>
     */
    public function plan(BuildSession $s, ?AiTool $tool, array $in): array
    {
        $text = Intent::normalize(trim((string) ($in['text'] ?? '')));
        $answers = (array) ($in['answers'] ?? []);
        $meta = $s->metaArray();

        foreach ([$text, Intent::normalize((string) ($answers['fields'] ?? ''))] as $said) {
            if ($said !== '' && ($reason = Intent::refusal($said)) !== null) {
                return $this->step('refuse', $meta, ['reason' => $reason]);
            }
        }
        if ($text !== '' && Intent::restart($text)) {
            return $this->step('restart', array_intersect_key($meta, ['create_token' => 1, 'target_done' => 1]), ['asks' => [$this->fieldsAsk()]]);
        }

        return $tool !== null ? $this->edit($s, $tool, $text, $answers, $in, $meta) : $this->fresh($s, $text, $answers, $in, $meta);
    }

    // ---------- 还没出说明卡 ----------

    /** @return array<string, mixed> */
    private function fresh(BuildSession $s, string $text, array $answers, array $in, array $meta): array
    {
        $company = (int) $s->company_id;
        $pending = array_column((array) $s->pending_asks, 'key');
        // 没点选项、直接打字回答的
        if ($text !== '') {
            if (in_array('target', $pending, true) && preg_match('/不挂|先不|以后再/u', $text) === 1) {
                $answers += ['target' => 'none'];
            }
            if (in_array('reuse', $pending, true)) {
                if (preg_match('/另做|另外做|新做|重做|再做一个|不用现成|不用它/u', $text) === 1) {
                    $answers += ['reuse' => 'new'];
                } elseif (preg_match('/现成|用它|用已有|用原来/u', $text) === 1) {
                    $answers += ['reuse' => (string) (((array) $s->pending_asks)[0]['options'][0]['value'] ?? 'new')];
                }
            }
        }
        if (($answers['reuse'] ?? '') !== '') {
            if (str_starts_with($answers['reuse'], 'tool:')) {
                return $this->step('use', $meta, ['tool_id' => (int) substr($answers['reuse'], 5)]);
            }
            $meta['reuse'] = 'new';
        }
        if (isset($answers['method'])) {
            $meta['method'] = $answers['method'];
        }
        if (isset($answers['target']) || is_array($in['target'] ?? null)) {
            $meta['target_done'] = true;
        }
        $said = $text;
        if (str_starts_with((string) ($answers['fields'] ?? ''), 'tpl:')) {
            $meta['template'] = substr($answers['fields'], 4);
        } elseif (($answers['fields'] ?? '') !== '' && $answers['fields'] !== 'auto') {
            $said = trim($said."\n".Intent::normalize($answers['fields']));
        }
        $brief = mb_substr(trim(($meta['brief'] ?? '')."\n".$said), 0, 2000);
        $images = (array) ($in['images'] ?? []);
        if ($images !== []) {
            $meta['images'] = array_slice([...(array) ($meta['images'] ?? []), ...$images], -3);
        }
        if (! empty($meta['images']) && Intent::vague($brief)) {
            $brief = trim($brief."\n按样例图上印着的内容来做，图上有什么就认什么。");
        }
        $meta['brief'] = $brief;

        $mentioned = $this->certs->mentioned($brief);
        $template = $meta['template'] ?? $mentioned[0] ?? null;
        $isCert = $template !== null && $this->isCert($template);
        $usable = $isCert && $this->certs->available($template);
        $canAsk = $s->asks_used < self::MAX_ASKS;

        if ($template !== null && ($meta['reuse'] ?? '') === '' && $canAsk && ($have = $this->existing($company, (int) $s->user_id, $template)) !== []) {
            return $this->ask($meta, [$this->reuseAsk($template, $have)]);
        }
        if ($template === null && Intent::vague($brief)) {
            return $canAsk
                ? $this->ask($meta, [$this->fieldsAsk()])
                : $this->step('say', $meta, ['text' => '还不知道您要认什么。请说一句具体的，比如「拍设备铭牌，读出型号和出厂编号」。']);
        }

        $method = $meta['method'] ?? Intent::method($brief);
        $named = $isCert ? $this->certs->parse($template, $brief) : ['add' => [], 'remove' => [], 'only' => false, 'unsupported' => []];
        $clear = ! $isCert || $named['add'] !== [] || ! empty($meta['tpl_only']);
        if (! $clear && $canAsk) {
            $asks = [];
            if ($s->origin === 'center' && $s->target === null && empty($meta['target_done'])) {
                $asks[] = $this->targetAsk();
            }
            if ($usable && $method === null) {
                $asks[] = $this->methodAsk();
            }
            if ($asks !== []) {
                return $this->ask($meta, $asks);
            }
        }

        if ($usable && $method !== 'platform_ai') {
            $also = array_values(array_diff($mentioned, [$template]));

            return $this->step('cert', ['template' => $template] + $meta, [
                'template' => $template, 'keys' => $named['add'], 'without' => $named['remove'], 'unsupported' => $named['unsupported'],
                'also' => empty($meta['template']) ? array_map(CertFields::label(...), $also) : [],
            ]);
        }
        if ($template !== null && ! $isCert && $this->plainTemplate($template)) {
            return $this->step('template', $meta, ['template' => $template]);
        }

        return $this->step('draft', $meta, ['brief' => $brief, 'images' => (array) ($meta['images'] ?? []), 'cert_off' => $isCert && ! $usable], true);
    }

    // ---------- 已经有说明卡，接着改 ----------

    /** @return array<string, mixed> */
    private function edit(BuildSession $s, AiTool $tool, string $text, array $answers, array $in, array $meta): array
    {
        $def = (array) $tool->draft;
        $mode = $def['logic']['mode'] ?? 'prompt';
        if ($text === '' && ($answers['fields'] ?? '') !== '') {
            $text = Intent::normalize((string) $answers['fields']);
        }
        if ($text === '') {
            return is_array($in['target'] ?? null) || isset($answers['target'])
                ? $this->step('target', $meta)
                : $this->step('say', $meta, ['text' => '照片收到了。要改哪里请说一句，或者点「试一次」拿它试试。']);
        }
        if (Intent::wantsPublish($text)) {
            return $this->step('say', $meta, ['text' => '先试一次，对照结果点「都对」，就可以点「发布」了。']);
        }
        if (($name = Intent::rename($text)) !== null) {
            return $this->step('rename', $meta, ['name' => $name]);
        }
        if (! in_array($mode, ['prompt', 'ocr'], true)) {
            return $this->step('say', $meta, ['text' => '这一个在搭建页里改过处理方式，说话改不了它，请到搭建页里接着改。']);
        }

        $current = $mode === 'ocr' ? (string) ($def['logic']['ocr_template'] ?? '') : '';
        $method = Intent::method($text);
        $other = array_values(array_filter($this->certs->mentioned($text), fn (string $t): bool => $t !== $current && $this->certs->available($t)));
        $switch = $mode === 'ocr' ? $other !== [] : ($method === 'platform_ocr' && $other !== []);
        if ($switch) {
            $p = $this->certs->parse($other[0], $text);

            return $this->step('cert', ['template' => $other[0], 'brief' => $text] + $meta, ['template' => $other[0], 'keys' => $p['add'], 'without' => $p['remove'], 'unsupported' => $p['unsupported'], 'also' => []]);
        }
        $brief = mb_substr(trim(($meta['brief'] ?? '')."\n".$text), -2000);
        if ($mode === 'prompt') {
            if ($this->onlyForm($text) && $s->asks_used < self::MAX_ASKS && $s->origin === 'center') {
                return $this->ask($meta, [$this->targetAsk()]);
            }

            return $this->step('refine', ['brief' => $brief] + $meta, ['instruction' => $text], true);
        }
        if ($method === 'platform_ai') {
            return $this->step('draft', ['brief' => $brief, 'method' => 'platform_ai'] + $meta, ['brief' => $brief, 'images' => (array) ($in['images'] ?? []), 'cert_off' => false], true);
        }

        $p = $this->certs->parse($current, $text);
        $have = array_column((array) ($def['outputs'] ?? []), 'key');
        $add = array_values(array_diff($p['add'], $have));
        $remove = array_values(array_intersect($p['remove'], $have));
        if ($add !== [] || $remove !== [] || ($p['only'] && array_diff($have, $p['add']) !== [])) {
            return $this->step('cert_edit', $meta, ['template' => $current, 'add' => $p['add'], 'remove' => $p['remove'], 'only' => $p['only'], 'unsupported' => $p['unsupported']]);
        }
        if ($p['add'] !== [] || $p['remove'] !== []) {
            return $this->step('say', $meta, ['text' => '现在就是这样的，没有要改的。']);
        }
        if ($this->onlyForm($text)) {
            return $s->asks_used < self::MAX_ASKS && $s->origin === 'center'
                ? $this->ask($meta, [$this->targetAsk()])
                : $this->step('say', $meta, ['text' => '要换填到哪张表，请在说明卡上重新选一下。']);
        }
        if ($p['unsupported'] !== []) {
            return $this->step('say', $meta, ['text' => self::cannotGive($current, $p['unsupported'])]);
        }
        if ($this->certs->mentioned($text) !== []) {
            return $this->step('say', $meta, ['text' => '现在认的就是'.CertFields::label($current).'。要加减哪一项，说名字就行。']);
        }

        return $this->step('pick', $meta, ['template' => $current, 'instruction' => $text], true);
    }

    private function onlyForm(string $text): bool
    {
        return Intent::changesForm($text) && preg_match('/加|删|去掉|不要(?!了?[，。]?\s*是)|改成.{0,6}(类型|选项)/u', $text) !== 1;
    }

    /** @param  list<string>  $names */
    public static function cannotGive(string $template, array $names): string
    {
        return '平台的证照识别给不出「'.implode('」「', $names).'」。'.CertFields::label($template).'能认的有：'.implode('、', CertFields::options($template)).'。确实要的话，可以说「改用平台 AI」。';
    }

    // ---------- 问什么 ----------

    /** @return array<string, mixed> */
    private function targetAsk(): array
    {
        // 有哪些表由页面自己查（按这个人的权限），后台只给「先不挂」
        return ['key' => 'target', 'title' => '认出来的内容填到哪张表？', 'options' => [
            ['value' => 'none', 'label' => '先不挂', 'hint' => '发布以后随时可以再挂', 'recommended' => false],
        ], 'allow_text' => false];
    }

    /** @return array<string, mixed> */
    private function methodAsk(): array
    {
        return ['key' => 'method', 'title' => '用什么来认？', 'options' => [
            ['value' => 'platform_ocr', 'label' => '平台的证照识别', 'hint' => '专门认证照，字认得准', 'recommended' => true],
            ['value' => 'platform_ai', 'label' => '平台 AI', 'hint' => '证照上没有固定位置的内容也能认，按用量扣点', 'recommended' => false],
        ], 'allow_text' => false];
    }

    /** @return array<string, mixed> */
    private function fieldsAsk(): array
    {
        $options = [];
        foreach (array_slice($this->certs->catalog(), 0, 4) as $i => $t) {
            $options[] = ['value' => 'tpl:'.$t, 'label' => CertFields::label($t), 'hint' => implode('、', array_slice(CertFields::options($t), 0, 3)).'等', 'recommended' => $i === 0];
        }

        return ['key' => 'fields', 'title' => '要认什么、填哪几项？可以直接写，比如「设备铭牌，读型号和出厂编号」', 'options' => $options, 'allow_text' => true];
    }

    /**
     * @param  list<array{id: int, name: string, labels: list<string>}>  $have
     * @return array<string, mixed>
     */
    private function reuseAsk(string $template, array $have): array
    {
        $options = [];
        foreach ($have as $i => $t) {
            $options[] = ['value' => 'tool:'.$t['id'], 'label' => '用现成的「'.$t['name'].'」', 'hint' => '能认：'.implode('、', array_slice($t['labels'], 0, 4)).(count($t['labels']) > 4 ? '等 '.count($t['labels']).' 项' : ''), 'recommended' => $i === 0];
        }
        $options[] = ['value' => 'new', 'label' => '另做一个', 'hint' => '', 'recommended' => false];
        $what = $this->isCert($template) ? '能认'.CertFields::label($template).'的' : '同样的';

        return ['key' => 'reuse', 'title' => "企业里已经有{$what}，用现成的吗？", 'options' => $options, 'allow_text' => false];
    }

    /**
     * 企业里已经发布、大家都能用的同类扩展，最多 3 个。
     *
     * @return list<array{id: int, name: string, labels: list<string>}>
     */
    public function existing(int $companyId, int $userId, string $template): array
    {
        $out = [];
        $rows = AiTool::query()->where('company_id', $companyId)->where('status', AiTool::STATUS_PUBLISHED)->where('version', '>', 0)
            ->orderByDesc('updated_at')->limit(200)->get();
        foreach ($rows as $t) {
            $same = $t->source_key === $template || ($t->draft['logic']['ocr_template'] ?? null) === $template;
            if (! $same || ! $t->visibleTo($userId)) {
                continue;
            }
            $def = AiToolVersion::definitionOf((int) $t->id, (int) $t->version);
            $out[] = ['id' => (int) $t->id, 'name' => (string) $t->name, 'labels' => array_column((array) ($def['outputs'] ?? []), 'label')];
            if (count($out) === 3) {
                break;
            }
        }

        return $out;
    }

    private function isCert(string $template): bool
    {
        return isset(\App\Tools\Capabilities\TencentOcr::TEMPLATES[$template]);
    }

    /** 平台 AI 做的现成模板（特种作业证、铭牌这些），可以直接拿来用 */
    public function plainTemplate(string $template): bool
    {
        $def = (array) ($this->templates->get($template)['definition'] ?? []);

        return ($def['logic']['mode'] ?? '') === 'prompt' && ! empty($def['outputs']);
    }

    /** @param  list<array<string, mixed>>  $asks */
    private function ask(array $meta, array $asks): array
    {
        return $this->step('ask', $meta, ['asks' => array_slice($asks, 0, 2)]);
    }

    /** @return array<string, mixed> */
    private function step(string $do, array $meta, array $more = [], bool $model = false): array
    {
        return ['do' => $do, 'model' => $model, 'meta' => $meta] + $more;
    }
}
