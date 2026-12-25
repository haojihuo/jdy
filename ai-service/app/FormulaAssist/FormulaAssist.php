<?php

namespace App\FormulaAssist;

/**
 * 「用一句话设置」的入口：句子 → 公式 + 大白话解释 + 用到的字段 + 样例要试的值。
 * 只给建议，不保存；算样例的是前端那份公式引擎。
 */
final class FormulaAssist
{
    public function __construct(private readonly ModelWriter $model) {}

    /** 固定规则。null = 没认出来 @return array<string, mixed>|null @throws Clarify @throws AssistException */
    public function byRules(FieldBook $book, string $sentence): ?array
    {
        $this->assertTarget($book);
        $r = (new SentenceParser($book))->parse($sentence);
        if ($r === null) {
            return null;
        }
        $out = $this->describe($book, $r['formula']) + ['by' => 'rule', 'blank' => null];
        // 数字运算：没填的当 0 算还是空着，两种都给，用户切换时不用再问一次
        if ($r['zero'] !== null && $r['empty'] !== null && $r['zero'] !== $r['empty']) {
            $out['blank'] = [
                'current' => $r['formula'] === $r['empty'] ? 'empty' : 'zero',
                'zero' => $this->describe($book, $r['zero']),
                'empty' => $this->describe($book, $r['empty']),
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> @throws Clarify @throws AssistException */
    public function byModel(FieldBook $book, string $sentence): array
    {
        $this->assertTarget($book);

        return $this->describe($book, $this->model->write($book, $sentence)) + ['by' => 'model', 'blank' => null];
    }

    private function assertTarget(FieldBook $book): void
    {
        if ($book->target['label'] === '') {
            throw new AssistException('请先给这个字段起个名字');
        }
        if ($book->target['kind'] === '') {
            throw new AssistException("「{$book->target['label']}」这种字段不支持自动计算");
        }
    }

    /** @return array{formula: string, explanation: string, notes: list<string>, refs: list<array<string, mixed>>} */
    private function describe(FieldBook $book, string $formula): array
    {
        $checker = new FormulaChecker($book);
        $checked = $checker->check($formula);
        // 整条公式就是一个字段时，引擎会拿它做加减，日期、文字都变成 0；包一层 IF 就原样取过来
        if ($checked['ast']['k'] === 'ref' && $checked['type'] !== 'num') {
            $checked = $checker->check("IF(ISEMPTY([{$checked['ast']['v']}]),\"\",[{$checked['ast']['v']}])");
        }
        $formula = Ast::render($checked['ast']);
        $said = (new Explainer($book))->explain($checked['ast']);
        $hints = $this->hints($checked['ast']);
        $refs = [];
        foreach ($checked['refs'] as $f) {
            $refs[$f['ref']] ??= [
                'ref' => $f['ref'], 'label' => $f['label'], 'group' => $f['group'], 'kind' => $f['kind'],
                'unit' => $hints[$f['ref']]['unit'] ?? '',
                'tries' => array_values(array_unique($hints[$f['ref']]['tries'] ?? [])),
            ];
        }

        return ['formula' => $formula, 'explanation' => $said['text'], 'notes' => array_values($said['notes']), 'refs' => array_values($refs)];
    }

    /**
     * 样例该填什么值：这个数是当月数、年数还是天数用；拿它和几比（取刚好、差一点、多一点）。
     *
     * @return array<string, array{unit?: string, tries?: list<string>}>
     */
    private function hints(array $ast): array
    {
        $out = [];
        $templates = new Templates;
        Ast::walk($ast, static function (array $n) use (&$out, $templates): void {
            if ($n['k'] === 'cmp') {
                foreach ([[$n['l'], $n['r']], [$n['r'], $n['l']]] as [$a, $b]) {
                    if ($a['k'] === 'ref' && $b['k'] === 'num') {
                        $v = (float) $b['v'];
                        if ($n['o'] === '=' && $v === 0.0) {
                            $out[$a['v']]['tries'] = [...($out[$a['v']]['tries'] ?? []), '10', '0', '4']; // 多半是防除以 0，先看正常的

                            continue;
                        }
                        foreach ([$v, $v + 1, $v - 1] as $x) {
                            $out[$a['v']]['tries'][] = rtrim(rtrim(number_format($x, 6, '.', ''), '0'), '.') ?: '0';
                        }
                    } elseif ($a['k'] === 'ref' && $b['k'] === 'str') {
                        $out[$a['v']]['tries'][] = $b['v'];
                    }
                }
            }
            if ($n['k'] !== 'call' || ($hit = $templates->recognize($n)) === null || ! isset($hit[1]['n'])) {
                return;
            }
            $unit = ['add_months' => 'months', 'add_days' => 'days', 'add_workdays' => 'days'][$hit[0]] ?? '';
            if ($unit === '') {
                return;
            }
            Ast::walk($hit[1]['n'], static function (array $x) use (&$out, $unit): void {
                if ($x['k'] === 'bin' && $x['o'] === '*' && $x['l']['k'] === 'num' && $x['r']['k'] === 'ref') {
                    $m = abs((int) $x['l']['v']);
                    $out[$x['r']['v']]['unit'] = $unit === 'months' ? ([12 => 'years', 3 => 'quarters'][$m] ?? 'months') : ($m === 7 ? 'weeks' : 'days');
                } elseif ($x['k'] === 'ref') {
                    $out[$x['v']]['unit'] ??= $unit;
                }
            });
        });

        return $out;
    }
}
