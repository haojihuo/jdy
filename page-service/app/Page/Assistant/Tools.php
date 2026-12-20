<?php

namespace App\Page\Assistant;

use App\Billing\AiService;
use App\Http\Controllers\Present;
use App\Llm\ModelGateway;
use App\Models\AssistEvent;
use App\Models\PageVersion;
use App\Page\Access\DataScope;
use App\Page\Assistant\Shot\ShotFailed;
use App\Page\Assistant\Shot\ShotTaker;
use App\Page\Build\BuildUnavailable;
use App\Page\Build\VersionBuilder;
use App\Page\Manifest\ManifestValidator;
use App\Page\Platform\CompanyClient;
use App\Page\Platform\DataFactoryClient;
use App\Page\Platform\FormsClient;
use App\Page\Platform\PlatformUnavailable;
use App\Page\Query\QueryRejected;
use App\Page\Query\QueryRunner;

/**
 * 助手的工具。每个工具都只在这个页面所在的企业和系统里干活：
 *   - 看：系统里的表单和数据流、字段、几行样例（样例要企业开了外部 AI 授权）；
 *   - 问：问用户、交方案等确认（停下来，等人回答了再接着干）；
 *   - 写：清单草稿、源码草稿（都在这一轮任务的 state 里），编译通过才存成这个页面的一个草稿版本；
 *   - 看图、交付。
 * 没有发布的工具，也没有写别的页面的工具——助手手里只有这一页的草稿。
 * 企业号不经过这里：下面用到的平台客户端都只从 CompanyContext 取。
 *
 * 每调一次工具，界面上是一条 step 事件（进行中 → 完成 / 没成 / 等你）。
 */
final class Tools
{
    public function __construct(
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly DataFactoryClient $flows,
        private readonly ManifestValidator $validator,
        private readonly VersionBuilder $builder,
        private readonly QueryRunner $runner,
        private readonly AiService $ai,
        private readonly ModelGateway $gateway,
        private readonly ShotTaker $shots,
        private readonly \App\Support\Billing\BillingClient $billing,
    ) {}

    public function canShoot(): bool
    {
        return $this->shots->available();
    }

    /**
     * 执行一次工具调用。
     *
     * @param  array<string, mixed>  $args
     * @return array{result: string|null, wait: string|null, ref: string|null, step: string, done: bool}
     *                                                                                                   result = 回给模型的话；null = 要等人（wait 是 ask 或 plan，ref 是问题 / 方案的号）
     *
     * @throws RunStop
     */
    public function run(RunContext $c, string $name, array $args): array
    {
        $stepRef = $c->ref('s');
        $step = $c->emit('step', ['id' => $stepRef, 'tool' => $name, 'label' => $this->label($name, $args), 'status' => 'running'], $stepRef);
        $c->activity('tool', $this->label($name, $args));
        $out = ['result' => null, 'wait' => null, 'ref' => null, 'step' => $stepRef, 'done' => false];

        try {
            $r = match ($name) {
                'list_sources' => $this->listSources($c),
                'get_fields' => $this->getFields($c, $args),
                'sample_rows' => $this->sampleRows($c, $args),
                'ask_user' => $this->askUser($c, $args),
                'propose_plan' => $this->proposePlan($c, $args),
                'save_manifest' => $this->saveManifest($c, $args),
                'write_page' => $this->writePage($c, $args),
                'edit_page' => $this->editPage($c, $args),
                'read_page' => $this->readPage($c, $args),
                'build' => $this->build($c),
                'screenshot' => $this->screenshot($c),
                'done' => $this->done($c, $args),
                default => self::fail("没有 {$name} 这个工具。"),
            };
        } catch (RunStop $e) {
            $this->end($c, $step, 'failed', $e->getMessage());
            throw $e;
        }

        if (isset($r['wait'])) {
            // 问题 / 方案已经摆到用户面前了：这一步就算做完（界面约定里步骤只有 进行中 / 完成 / 没成 三种）。
            // 等人的状态看任务的 status（waiting_user / waiting_plan）和问题、方案那条事件自己
            $this->end($c, $step, 'ok', $r['detail'] ?? null);

            return ['wait' => $r['wait'], 'ref' => $r['ref']] + $out;
        }
        $this->end($c, $step, $r['ok'] ? 'ok' : 'failed', $r['detail'] ?? null);
        $text = (string) $r['text'];
        $max = (int) config('assistant.max_tool_result_chars');
        if (mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, $max)."\n……（太长，后面的截掉了）";
        }

        return ['result' => $text, 'done' => (bool) ($r['done'] ?? false)] + $out;
    }

    /** 等人的那一步有了结果：把界面上那条步骤改成完成 */
    public function settle(RunContext $c, string $stepRef, string $detail): void
    {
        $step = $c->events->byRef($c->page->id, $stepRef);
        if ($step !== null) {
            $this->end($c, $step, 'ok', $detail);
        }
    }

    private function end(RunContext $c, AssistEvent $step, string $status, ?string $detail): void
    {
        $changes = ['status' => $status];
        if ($detail !== null && $detail !== '') {
            $changes['detail'] = mb_substr($detail, 0, 300);
        }
        $c->events->patch($step, $changes);
    }

    /** @param  array<string, mixed>  $args */
    private function label(string $name, array $args): string
    {
        return match ($name) {
            'list_sources' => '看这个系统里有哪些表单和数据流',
            'get_fields' => '看'.$this->sourceName($args).'的字段',
            'sample_rows' => '看'.$this->sourceName($args).'的几行数据',
            'ask_user' => '问你一个问题',
            'propose_plan' => '给出方案，等你确认',
            'save_manifest' => '定下页面要读的数据',
            'write_page' => '写页面代码',
            'edit_page' => '改页面代码'.(is_array($args['edits'] ?? null) ? '（'.count($args['edits']).' 处）' : ''),
            'read_page' => '看一眼现在的页面代码',
            'build' => '检查并编译',
            'screenshot' => '看预览截图',
            'done' => '交付',
            default => $name,
        };
    }

    /** @param  array<string, mixed>  $args */
    private function sourceName(array $args): string
    {
        $id = (int) ($args['id'] ?? 0);

        return ($args['kind'] ?? '') === 'flow' ? "数据流 {$id} " : "表单（栏目 {$id}）";
    }

    /** @return array{ok: bool, text: string, detail?: string} */
    private static function ok(string $text, ?string $detail = null): array
    {
        return ['ok' => true, 'text' => $text, 'detail' => $detail];
    }

    /** @return array{ok: bool, text: string, detail?: string} */
    private static function fail(string $text, ?string $detail = null): array
    {
        return ['ok' => false, 'text' => $text, 'detail' => $detail ?? mb_substr($text, 0, 120)];
    }

    // ------------------------------------------------------------------ 看

    private function listSources(RunContext $c): array
    {
        $sys = $c->page->system_id;
        $columns = $this->company->columns($c->run->user_id, $sys);
        if ($columns === null) {
            return self::fail('现在读不到这个系统的栏目，过一会儿再调一次 list_sources。');
        }
        $names = ['form' => '表单', 'flow_form' => '流程表单'];
        $lines = ["系统 {$sys} 里能读的数据：", '', "表单（清单里写 {\"form\": [{$sys}, 栏目号]}，要已发布的才读得了）："];
        $forms = 0;
        foreach ($columns as $id => $col) {
            if (isset($names[$col['node_type']])) {
                $forms++;
                $lines[] = "- 栏目 {$id}「{$col['name']}」（{$names[$col['node_type']]}）";
            }
        }
        if ($forms === 0) {
            $lines[] = '（一张表单都没有）';
        }
        $lines[] = '';
        $lines[] = '数据流（清单里写 {"flow": 数据流号}；是数据工厂算好的统计结果，适合直接拿来画图、出数字）：';
        $flows = $this->flows->flows($sys);
        if ($flows === null) {
            $lines[] = '（现在读不到数据流的清单）';
        } elseif ($flows === []) {
            $lines[] = '（没有可用的数据流）';
        } else {
            foreach ($flows as $f) {
                $lines[] = "- 数据流 {$f['flow_id']}「{$f['name']}」，{$f['field_count']} 列".($f['updated_at'] ? "，结果更新于 {$f['updated_at']}" : '');
            }
        }
        $lines[] = '';
        $lines[] = '下一步：用 get_fields 看要用的那几个有哪些字段。';

        return self::ok(implode("\n", $lines), $forms.' 张表单、'.count($flows ?? []).' 个数据流');
    }

    /** @param  array<string, mixed>  $args */
    private function getFields(RunContext $c, array $args): array
    {
        $from = $this->from($c, $args);
        if ($from === null) {
            return self::fail('参数不对：kind 要是 form 或 flow，id 要是 list_sources 里给的栏目号 / 数据流号。');
        }
        $found = $this->validator->describe($from, $c->page->system_id, $c->run->user_id);
        if ($found['source'] === null) {
            return self::fail('看不了：'.($found['errors'][0]['message'] ?? '这个数据源用不了'));
        }
        $src = $found['source'];
        $options = $src['kind'] === 'form' ? $this->formOptions($c, (int) $args['id']) : [];
        $lines = [($src['kind'] === 'form' ? '表单' : '数据流')."「{$src['label']}」的字段（字段名｜中文名｜类型）："];
        foreach ($src['fields'] as $f) {
            $line = "- {$f['name']}｜{$f['label']}｜{$f['type']}";
            if (! empty($options[$f['name']])) {
                $line .= '｜选项：'.implode('、', $options[$f['name']]);
            }
            $lines[] = $line;
        }
        $lines[] = '';
        $lines[] = $src['kind'] === 'form'
            ? '说明：每条记录另外带 _id、_created_at、_updated_at（不用写进 fields）；只读得到已提交的记录；子表里的列这一期读不了。member / department 类型的值是 {id, name}（多选是数组），显示用 sdk.text()。'
            : '说明：数据流的字段名是按位置的 c_0、c_1……，看中文名知道是哪一列；数据流的结果是定时算出来的，不是实时的。';

        return self::ok(implode("\n", $lines), "「{$src['label']}」".count($src['fields']).' 个字段');
    }

    /** @param  array<string, mixed>  $args */
    private function sampleRows(RunContext $c, array $args): array
    {
        $from = $this->from($c, $args);
        if ($from === null) {
            return self::fail('参数不对：kind 要是 form 或 flow，id 要是 list_sources 里给的栏目号 / 数据流号。');
        }
        $provider = $this->gateway->specAt($c->run->model_index)?->provider;
        if (! $this->ai->dataAllowed($c->run->company_id, $c->run->user_id, $provider)) {
            return self::fail(
                '这家企业没有开「外部 AI 授权」，数据不能给你看。照 get_fields 给的字段结构和选项做就行；拿不准字段里装的是什么，用 ask_user 问用户。',
                '企业没开外部 AI 授权，不看数据'
            );
        }
        $found = $this->validator->describe($from, $c->page->system_id, $c->run->user_id);
        if ($found['source'] === null) {
            return self::fail('看不了：'.($found['errors'][0]['message'] ?? '这个数据源用不了'));
        }
        $all = array_column($found['source']['fields'], 'name');
        $want = array_values(array_filter((array) ($args['fields'] ?? []), 'is_string'));
        $fields = $want !== [] ? array_slice($want, 0, 30) : array_slice($all, 0, 16);
        $limit = max(1, min((int) ($args['limit'] ?? 3), (int) config('assistant.sample_rows')));

        $checked = $this->validator->validate(['sources' => [['key' => 'sample', 'from' => $from, 'fields' => $fields, 'page_size' => $limit]]], $c->page->system_id, $c->run->user_id);
        if ($checked['errors'] !== []) {
            return self::fail('看不了：'.implode('；', array_column($checked['errors'], 'message')));
        }
        // 不存库的临时版本，只是为了走和页面取数同一条路（同样的字段限制）。号是随机的负数，不会和真版本的缓存撞上
        $version = new PageVersion;
        $version->id = -random_int(1, PHP_INT_MAX - 1);
        // 按这个人的权限给：他在表单里看不到的记录、条数都不给模型
        $version->resolved = ['data_scope' => DataScope::VIEWER] + $checked['resolved'];
        $version->created_by = $c->run->user_id;
        try {
            $got = $this->runner->run($version, 'sample', [], $this->company->viewer($c->run->user_id));
        } catch (QueryRejected|PlatformUnavailable $e) {
            return self::fail('数据现在读不到：'.$e->getMessage());
        }
        $rows = array_map(fn (array $row): array => self::shorten($row, (int) config('assistant.sample_value_chars')), $got['items']);
        // 这一轮的对话里从此带着企业的数据：换备用型号时只能换到企业授权了的服务商（Runner 里拦）
        $c->put('data_shared', true);
        $text = "「{$found['source']['label']}」一共 {$got['total']} 条，下面是 ".count($rows)." 条：\n"
            .json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);

        return self::ok($text, "「{$found['source']['label']}」共 {$got['total']} 条，看了 ".count($rows).' 条');
    }

    // ------------------------------------------------------------------ 问

    /** @param  array<string, mixed>  $args */
    private function askUser(RunContext $c, array $args): array
    {
        $question = trim((string) ($args['question'] ?? ''));
        if ($question === '') {
            return self::fail('question 不能是空的。');
        }
        $asked = (int) $c->get('asked', 0);
        if ($asked >= (int) config('assistant.max_questions_per_run')) {
            return self::fail('这一轮问得太多了，不能再问。按现在知道的做，拿不准的地方在交付说明里写清楚。');
        }
        $c->put('asked', $asked + 1);
        if ($c->get('auto', false)) {
            // 自动模式（按需求书生成，契约 17 · A9）：没有人在线回答。留一条记录给后来看的人，不等
            $c->notice('自动生成：没有人在线回答「'.mb_substr($question, 0, 80).'」，按需求书自行决定。');

            return self::ok('（自动模式）这是按需求书自动生成的页面，没有人在线回答问题。按需求书和常识自己拿主意（拿不准时选最保守、只读的做法），把这个假设写进最后的交付说明，然后接着做。', '自动模式：按需求书自行决定');
        }
        $options = [];
        foreach (array_slice(array_values(array_filter((array) ($args['options'] ?? []), fn ($o): bool => is_string($o) && trim($o) !== '')), 0, 6) as $i => $label) {
            $options[] = ['id' => 'o'.($i + 1), 'label' => mb_substr(trim($label), 0, 60)];
        }
        $ref = $c->ref('q');
        $c->emit('question', [
            'id' => $ref,
            'text' => mb_substr($question, 0, 500),
            'options' => $options,
            // 没给选项就只能打字
            'allow_text' => $options === [] ? true : (bool) ($args['allow_text'] ?? true),
            'answered' => null,
        ], $ref);

        return ['wait' => 'ask', 'ref' => $ref, 'detail' => mb_substr($question, 0, 120)];
    }

    /** @param  array<string, mixed>  $args */
    private function proposePlan(RunContext $c, array $args): array
    {
        $title = trim((string) ($args['title'] ?? ''));
        $summary = trim((string) ($args['summary'] ?? ''));
        $blocksIn = is_array($args['blocks'] ?? null) ? array_values($args['blocks']) : [];
        $sourcesIn = is_array($args['sources'] ?? null) ? array_values($args['sources']) : [];
        if ($title === '' || $summary === '' || $blocksIn === []) {
            return self::fail('方案不完整：title、summary、blocks 都要有。');
        }
        foreach ((array) $c->get('calls', []) as $call) {
            if (($call['wait'] ?? null) === 'plan' && ($call['result'] ?? null) === null) {
                return self::fail('这一回已经交过一份方案了，等用户看完再说。');
            }
        }

        $sources = [];
        $problems = [];
        foreach ($sourcesIn as $i => $s) {
            if (! is_array($s)) {
                continue;
            }
            $key = (string) ($s['key'] ?? '');
            $from = $this->from($c, $s);
            $found = $from === null ? null : $this->validator->describe($from, $c->page->system_id, $c->run->user_id);
            if ($found === null || $found['source'] === null) {
                $problems[] = 'sources['.$i."]（{$key}）：".($found['errors'][0]['message'] ?? 'kind / id 不对，要是 list_sources 里有的表单或数据流');

                continue;
            }
            $labels = array_column($found['source']['fields'], 'label', 'name');
            $fields = [];
            foreach (array_values(array_filter((array) ($s['fields'] ?? []), 'is_string')) as $name) {
                if (! isset($labels[$name])) {
                    $problems[] = "sources[{$i}]（{$key}）：「{$found['source']['label']}」里没有字段 {$name}（先用 get_fields 看清楚）";

                    continue;
                }
                $fields[] = $labels[$name];
            }
            $sources[] = [
                'key' => $key,
                'from_label' => ($found['source']['kind'] === 'form' ? '表单' : '数据流')."「{$found['source']['label']}」",
                'fields' => $fields,
                'scope' => mb_substr(trim((string) ($s['scope'] ?? '')), 0, 200),
                'personal' => (bool) ($s['personal'] ?? false),
            ];
        }
        if ($problems !== []) {
            return self::fail("方案里的数据源有问题，改了再交：\n- ".implode("\n- ", $problems), '方案里的数据源对不上，退回去改');
        }

        $blocks = [];
        foreach (array_slice($blocksIn, 0, 20) as $b) {
            if (is_array($b) && trim((string) ($b['title'] ?? '')) !== '') {
                $blocks[] = [
                    'title' => mb_substr(trim((string) $b['title']), 0, 60),
                    'desc' => mb_substr(trim((string) ($b['desc'] ?? '')), 0, 300),
                    'sources' => array_values(array_filter((array) ($b['sources'] ?? []), 'is_string')),
                ];
            }
        }
        $ref = $c->ref('p');
        // 自动模式（按需求书生成，契约 17 · A9）：方案里的数据源已经过了上面同样的校验，直接记成「已确认」，不等人
        $auto = (bool) $c->get('auto', false);
        $c->emit('plan', [
            'id' => $ref,
            'title' => mb_substr($title, 0, 100),
            'summary' => mb_substr($summary, 0, 500),
            'blocks' => $blocks,
            'sources' => $sources,
            'notes' => array_map(fn (string $n): string => mb_substr($n, 0, 300), array_slice(array_values(array_filter((array) ($args['notes'] ?? []), 'is_string')), 0, 10)),
            'status' => $auto ? 'accepted' : 'pending',
            'feedback' => null,
        ] + ($auto ? ['auto' => true] : []), $ref);
        if ($auto) {
            $c->put('plan_accepted', true);

            return self::ok('（自动模式）方案已按需求书自动确认。照这个方案做：save_manifest → write_page → build → ……，做完调 done。', '自动模式：方案已自动确认');
        }

        return ['wait' => 'plan', 'ref' => $ref, 'detail' => mb_substr($title, 0, 120)];
    }

    // ------------------------------------------------------------------ 写

    /** @param  array<string, mixed>  $args */
    private function saveManifest(RunContext $c, array $args): array
    {
        $manifest = $args['manifest'] ?? null;
        if (is_string($manifest)) {
            $manifest = json_decode($manifest, true);
        }
        if (! is_array($manifest)) {
            return self::fail('manifest 要是一个对象，形如 {"sources": [...]}。');
        }
        if (strlen((string) json_encode($manifest)) > (int) config('page.max_manifest_bytes')) {
            return self::fail('清单太大了。');
        }
        // 读新的表单 / 数据流：要先有用户确认过的方案（只改界面、还是读原来那些表的不用）
        $new = array_values(array_diff(self::fromKeys($manifest), (array) $c->get('base_from', [])));
        if ($new !== [] && ! $c->get('plan_accepted', false)) {
            return self::fail('这份清单要读页面原来没读过的数据（'.implode('、', $new).'）。先用 propose_plan 把方案交给用户确认，确认了再存清单。', '要读新的数据，得先让你确认方案');
        }
        $checked = $this->validator->validate($manifest, $c->page->system_id, $c->run->user_id);
        if ($checked['errors'] !== []) {
            $lines = array_map(fn (array $e): string => "- {$e['path']}：{$e['message']}", array_slice($checked['errors'], 0, 30));

            return self::fail("清单有 ".count($checked['errors'])." 处不对，改了再存：\n".implode("\n", $lines), '清单有 '.count($checked['errors']).' 处不对');
        }
        $c->put('manifest', $manifest);
        $c->put('dirty', true);
        $c->put('changed', true);

        $lines = ['清单存好了（草稿）。页面里能用的数据源：'];
        foreach (Present::sources($checked['resolved']['sources']) as $s) {
            $params = array_keys((array) $s['params']);
            $lines[] = "- {$s['key']}（{$s['label']}）：字段 ".implode('、', array_column($s['fields'], 'name'))
                .'；能传的参数 '.($params === [] ? '无' : implode('、', $params))
                .($s['sortable'] !== [] ? '；能按 '.implode('、', $s['sortable']).' 排序' : '')
                ."；每页 {$s['page_size']} 条".($s['uses_me'] ? '；带当前访问者条件' : '');
        }

        return self::ok(implode("\n", $lines), count($checked['resolved']['sources']).' 个数据源');
    }

    /** @param  array<string, mixed>  $args */
    private function writePage(RunContext $c, array $args): array
    {
        $source = $args['source'] ?? null;
        if (! is_string($source) || trim($source) === '') {
            return self::fail('source 不能是空的。');
        }
        $max = (int) config('assistant.max_source_chars');
        if (mb_strlen($source) > $max) {
            return self::fail('源码太长了（'.number_format(mb_strlen($source))." 字，上限 ".number_format($max).' 字）。精简一下：去掉用不上的样式和重复的写法。');
        }
        if ($c->get('manifest') === null) {
            return self::fail('还没有数据清单。先 save_manifest，再写页面。');
        }
        // 整体重写同一个文件：第 3 次起提醒，第 5 次停下交给人（原地打转的信号）
        $rewrites = (int) $c->get('rewrites', 0) + 1;
        $c->put('rewrites', $rewrites);
        if ($rewrites >= (int) config('assistant.rewrite_stop_at')) {
            throw new RunStop('REWRITE_LOOP', "页面代码已经整体重写了 {$rewrites} 次还没弄好，我先停下来。你可以看看现在的版本，告诉我具体哪里不对，我再接着改。");
        }
        $c->put('source', $source);
        $c->put('dirty', true);
        $c->put('changed', true);
        $lines = substr_count($source, "\n") + 1;
        $text = "写好了（草稿，{$lines} 行）。接着调 build 检查。";
        if ($rewrites >= (int) config('assistant.rewrite_warn_at')) {
            $text .= "\n注意：这已经是第 {$rewrites} 次整体重写。小改请用 edit_page；到第 ".config('assistant.rewrite_stop_at').' 次会停下来交给人。';
        }

        return self::ok($text, "{$lines} 行");
    }

    /** @param  array<string, mixed>  $args */
    private function editPage(RunContext $c, array $args): array
    {
        $source = $c->get('source');
        if (! is_string($source) || $source === '') {
            return self::fail('还没有页面源码。先用 write_page 写。');
        }
        $edits = is_array($args['edits'] ?? null) ? array_values($args['edits']) : [];
        if ($edits === []) {
            return self::fail('edits 不能是空的。');
        }
        foreach ($edits as $i => $edit) {
            $n = $i + 1;
            $old = is_array($edit) ? ($edit['old'] ?? null) : null;
            $new = is_array($edit) ? ($edit['new'] ?? null) : null;
            if (! is_string($old) || $old === '' || ! is_string($new)) {
                return self::fail("第 {$n} 处：old 和 new 都要是字符串，old 不能是空的。一处都没改。");
            }
            $count = substr_count($source, $old);
            if ($count === 0) {
                return self::fail("第 {$n} 处：old 在源码里找不到（要和源码一模一样，含空格和换行）。一处都没改。可以先 read_page 看看现在的源码。", "第 {$n} 处对不上");
            }
            if ($count > 1) {
                return self::fail("第 {$n} 处：old 在源码里出现了 {$count} 次，不知道改哪一处。多带几行上下文让它唯一。一处都没改。", "第 {$n} 处不唯一");
            }
            $source = str_replace($old, $new, $source);
        }
        if (mb_strlen($source) > (int) config('assistant.max_source_chars')) {
            return self::fail('改完以后源码太长了，一处都没改。');
        }
        $c->put('source', $source);
        $c->put('dirty', true);
        $c->put('changed', true);

        return self::ok('改好了 '.count($edits).' 处（草稿，现在 '.(substr_count($source, "\n") + 1).' 行）。接着调 build 检查。', count($edits).' 处');
    }

    /** @param  array<string, mixed>  $args */
    private function readPage(RunContext $c, array $args): array
    {
        $source = $c->get('source');
        if (! is_string($source) || $source === '') {
            return self::ok('现在还没有页面源码。');
        }
        $lines = explode("\n", $source);
        $from = max(1, (int) ($args['from_line'] ?? 1));
        $to = min(count($lines), (int) ($args['to_line'] ?? count($lines)) ?: count($lines));
        $out = [];
        for ($i = $from; $i <= $to; $i++) {
            $out[] = sprintf('%4d| %s', $i, $lines[$i - 1]);
        }

        return self::ok('共 '.count($lines)." 行，第 {$from}～{$to} 行：\n".implode("\n", $out), "第 {$from}～{$to} 行");
    }

    private function build(RunContext $c): array
    {
        $manifest = $c->get('manifest');
        $source = $c->get('source');
        if (! is_array($manifest)) {
            return self::fail('还没有数据清单。先 save_manifest。');
        }
        if (! is_string($source) || trim($source) === '') {
            return self::fail('还没有页面源码。先 write_page。');
        }
        $c->beat(true);
        try {
            $checked = $this->builder->check($manifest, $source, $c->page->system_id, $c->run->user_id);
            $errors = [];
            foreach ($checked['manifest_errors'] as $e) {
                $errors[] = ['line' => null, 'column' => null, 'message' => "数据清单 {$e['path']}：{$e['message']}"];
            }
            foreach ($checked['build_errors'] as $e) {
                $errors[] = ['line' => $e['line'] ?? null, 'column' => $e['column'] ?? null, 'message' => (string) ($e['message'] ?? '')];
            }
            if ($errors !== []) {
                $c->emit('build', ['version_id' => null, 'ok' => false, 'errors' => array_slice($errors, 0, 30)]);
                $lines = array_map(
                    fn (array $e): string => '- '.($e['line'] !== null ? "第 {$e['line']} 行".($e['column'] !== null ? "第 {$e['column']} 列" : '').'：' : '').$e['message'],
                    array_slice($errors, 0, 30)
                );

                return self::fail('没通过，'.count($errors)." 处问题：\n".implode("\n", $lines)."\n改了再 build。", count($errors).' 处问题');
            }
            $c->beat(true);
            $saved = $this->builder->save($c->page, $manifest, $source, $c->run->user_id, 'AI：'.mb_substr((string) $c->get('ask', ''), 0, 60), 'ai', false);
        } catch (BuildUnavailable $e) {
            return self::fail('编译程序现在用不了（'.$e->getMessage().'），不是代码的问题。等一下再调一次 build。', '编译程序暂时用不了');
        } catch (\App\Support\Billing\BillingDenied $e) {
            // 套餐的编译次数 / 存储用完了：这一轮存不了新版本，交给人去升级
            return self::fail('套餐额度不够，存不了新版本（'.$e->getMessage().'）。把已经做到的告诉用户，请他升级套餐或购买资源包后再继续，然后交付（done）。', '套餐额度不够');
        }
        $version = $saved['version'];
        if ($version === null || $version->build_status !== PageVersion::OK) {
            // 检查过了、存的时候又不行：平台那边刚好变了
            $why = $version === null ? implode('；', array_column($saved['manifest_errors'], 'message')) : '编译结果和刚才检查的不一样';

            return self::fail("没存成：{$why}。再 build 一次。");
        }
        $c->put('dirty', false);
        $c->put('built_version_id', $version->id);
        $c->emit('build', ['version_id' => $version->id, 'ok' => true, 'errors' => []]);
        $c->emit('version', ['version_id' => $version->id, 'no' => $version->version_no, 'note' => (string) $version->note]);

        $next = $this->canShoot() && $c->run->screenshots < (int) config('assistant.max_screenshots')
            ? '接着用 screenshot 看一眼实际的样子。'
            : '可以交付了（done），或者接着改。';

        return self::ok("通过了，存成了第 {$version->version_no} 版（草稿，用户可以预览）。{$next}", "通过，第 {$version->version_no} 版");
    }

    private function screenshot(RunContext $c): array
    {
        if (! $this->canShoot()) {
            $c->put('shot_skip', true);

            return self::fail('截图现在用不了。不用看图了，仔细检查一遍代码就交付。', '截图现在用不了');
        }
        if ($c->run->screenshots >= (int) config('assistant.max_screenshots')) {
            return self::fail('这一轮的截图次数用完了（最多 '.config('assistant.max_screenshots').' 次）。照已经看到的改完就交付。', '截图次数用完了');
        }
        $versionId = (int) $c->get('built_version_id', 0);
        if ($c->get('dirty', false) || $versionId <= 0) {
            return self::fail('草稿改过还没编译通过。先 build，通过了再截图。');
        }
        $version = PageVersion::query()->where('page_id', $c->page->id)->find($versionId);
        if ($version === null) {
            return self::fail('那一版找不到了，再 build 一次。');
        }
        $spec = $this->gateway->specAt($c->run->model_index);
        $real = $this->ai->dataAllowed($c->run->company_id, $c->run->user_id, $spec?->provider);
        $c->beat(true);
        try {
            // 截图按张计（screenshots，契约 §3）：先预留，拍成了提交、没拍成释放；billing 不可用时放行（小操作）
            $taken = $this->billing->metered(
                (int) $c->run->company_id, 'screenshots', 1.0, 'shot:'.$c->run->id.':'.((int) $c->run->screenshots + 1).':'.bin2hex(random_bytes(4)),
                fn (): array => $this->shots->take($c->page, $version, $c->run->id, $c->run->user_id, $real),
                false, (int) $c->run->user_id, ['ref_type' => 'pg_assist_run', 'ref_id' => $c->run->id],
            );
        } catch (\App\Support\Billing\BillingDenied $e) {
            $c->put('shot_skip', true);

            return self::fail('套餐的截图额度用完了，这一轮不能再看图。仔细检查一遍代码就交付。', '截图额度用完了');
        } catch (ShotFailed $e) {
            $c->put('shot_skip', true);

            return self::fail('截图没拍成（'.$e->getMessage().'），不是页面的问题。不用再试，仔细检查一遍代码就交付。', '截图没拍成');
        }
        $c->run->screenshots++;
        $c->put('shot_seen', $versionId);
        if ($real) {
            // 图上是真数据（见 sampleRows 里同一个记号）
            $c->put('data_shared', true);
        }
        $shot = $taken['shot'];
        $c->emit('screenshot', [
            'id' => $shot->id,
            'url' => "/api/v1/pages/{$c->page->id}/assistant/shots/{$shot->id}",
            'width' => $shot->width,
            'height' => $shot->height,
            'findings' => $taken['findings'],
            'data_mode' => $shot->data_mode,
        ]);

        $text = "第 {$version->version_no} 版的预览图拍好了（{$shot->width}×{$shot->height}，".($real ? '用的真数据' : '用的假数据').'）。';
        $text .= $taken['findings'] === [] ? "\n程序检查没发现问题。" : "\n程序检查发现：\n- ".implode("\n- ", $taken['findings']);
        if ($spec !== null && $spec->vision) {
            // 图跟在工具结果后面，作为一条用户消息发给模型（存的是截图号，发的时候才把图读进来）
            $after = (array) $c->get('after', []);
            $after[] = ['role' => 'user', 'content' => [
                ['type' => 'text', 'text' => '这是刚才那张预览图。对着图检查：布局有没有乱、有没有挤在一起或者空一大块、数字和图表对不对、文字有没有被截断。有问题就改（edit_page → build），没问题就交付。'],
                ['type' => 'shot', 'shot_id' => $shot->id],
            ]];
            $c->put('after', $after);
            $text .= "\n图在下一条消息里。";
        } else {
            $text .= "\n（现在用的模型看不了图，只能照程序检查的结果改。）";
        }

        return self::ok($text, $taken['findings'] === [] ? '程序检查没发现问题' : '程序检查发现 '.count($taken['findings']).' 处');
    }

    /** @param  array<string, mixed>  $args */
    private function done(RunContext $c, array $args): array
    {
        $summary = trim((string) ($args['summary'] ?? ''));
        if ($summary === '') {
            return self::fail('summary 不能是空的：用两三句话告诉用户做了什么。');
        }
        if ($c->get('dirty', false)) {
            return self::fail('草稿改过还没编译通过，不能交。先 build。', '还没编译通过，不能交');
        }
        $versionId = (int) $c->get('built_version_id', 0);
        $changed = (bool) $c->get('changed', false);
        if ($changed && $versionId <= 0) {
            return self::fail('这一轮改过草稿但没有编译通过的版本，不能交。先 build。', '还没编译通过，不能交');
        }
        // 改过页面的，交之前至少看一眼图（截图用得了、次数还有的时候）
        if ($changed && $this->canShoot() && ! $c->get('shot_skip', false)
            && (int) $c->get('shot_seen', 0) !== $versionId && $c->run->screenshots < (int) config('assistant.max_screenshots')) {
            return self::fail('这一版还没看过预览图。先 screenshot 看一眼实际的样子，没问题再交。', '交之前先看一眼图');
        }
        $c->emit('done', ['summary' => mb_substr($summary, 0, 1000), 'version_id' => $versionId > 0 ? $versionId : ($c->page->current_version_id ?: null)]);

        return ['ok' => true, 'text' => '已交付。', 'detail' => null, 'done' => true];
    }

    // ------------------------------------------------------------------

    /**
     * 工具参数里的 kind + id → 清单里 from 的写法。只能是这个页面所在的系统。
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>|null
     */
    private function from(RunContext $c, array $args): ?array
    {
        $id = $args['id'] ?? null;
        if (! (is_int($id) || (is_string($id) && ctype_digit($id))) || (int) $id <= 0) {
            return null;
        }

        return match ($args['kind'] ?? null) {
            'form' => ['form' => [$c->page->system_id, (int) $id]],
            'flow' => ['flow' => (int) $id],
            default => null,
        };
    }

    /**
     * 清单读了哪些表：["form:4:185", "flow:25"]。
     *
     * @return list<string>
     */
    public static function fromKeys(mixed $manifest): array
    {
        $keys = [];
        foreach ((is_array($manifest) && is_array($manifest['sources'] ?? null)) ? $manifest['sources'] : [] as $s) {
            $from = is_array($s) ? ($s['from'] ?? null) : null;
            if (! is_array($from)) {
                continue;
            }
            if (isset($from['form']) && is_array($from['form'])) {
                $keys[] = 'form:'.implode(':', array_map('intval', array_slice(array_values($from['form']), 0, 2)));
            } elseif (isset($from['flow'])) {
                $flow = is_array($from['flow']) ? (array_values($from['flow'])[1] ?? 0) : $from['flow'];
                $keys[] = 'flow:'.(int) $flow;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * 下拉、单选这类字段的选项（设计器存的 fieldSchema 里各种写法都试一下，取不到就不给）。
     *
     * @return array<string, list<string>>  字段名（id 和存储标识都记）=> 选项
     */
    private function formOptions(RunContext $c, int $columnId): array
    {
        $sys = $c->page->system_id;
        $definitionId = $this->company->publishedDefinitionId($c->run->user_id, $sys, $columnId);
        $schema = $definitionId !== null ? $this->forms->fieldSchema($sys, $definitionId) : null;
        $out = [];
        foreach ($schema ?? [] as $f) {
            $raw = null;
            foreach ([$f['options'] ?? null, $f['props']['options'] ?? null, $f['config']['options'] ?? null, $f['setting']['options'] ?? null, $f['optionList'] ?? null] as $candidate) {
                if (is_array($candidate) && $candidate !== []) {
                    $raw = $candidate;
                    break;
                }
            }
            if ($raw === null || ! isset($f['id'])) {
                continue;
            }
            $labels = [];
            foreach (array_slice(array_values($raw), 0, 30) as $o) {
                $label = is_array($o) ? ($o['label'] ?? $o['value'] ?? $o['name'] ?? $o['text'] ?? null) : $o;
                if (is_scalar($label) && trim((string) $label) !== '') {
                    $labels[] = mb_substr(trim((string) $label), 0, 30);
                }
            }
            if ($labels === []) {
                continue;
            }
            $out[(string) $f['id']] = $labels;
            $code = trim((string) ($f['code'] ?? ''));
            if ($code !== '') {
                $out[$code] ??= $labels;
            }
        }

        return $out;
    }

    /** 把一行数据里太长的值截短（照片、长文字），给模型看个样子就够了 */
    private static function shorten(mixed $value, int $max, int $depth = 0): mixed
    {
        if (is_string($value)) {
            return mb_strlen($value) > $max ? mb_substr($value, 0, $max).'…' : $value;
        }
        if (is_array($value)) {
            if ($depth >= 3) {
                return '…';
            }
            $out = [];
            foreach (array_slice($value, 0, 20, true) as $k => $v) {
                $out[$k] = self::shorten($v, $max, $depth + 1);
            }

            return $out;
        }

        return $value;
    }
}
