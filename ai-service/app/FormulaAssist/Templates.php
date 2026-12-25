<?php

namespace App\FormulaAssist;

/** config/formula_assist.php 里的写法模板：填空、反过来认 */
final class Templates
{
    /** @var array<string, array<string, mixed>> */
    private array $asts = [];

    /** @param array<string, string> $values */
    public static function fill(string $key, array $values): string
    {
        $tpl = (string) config("formula_assist.templates.{$key}", '');
        if ($tpl === '') {
            throw new AssistException('这种算法还没有开放');
        }

        return strtr($tpl, array_combine(array_map(static fn (string $k): string => '{'.$k.'}', array_keys($values)), $values));
    }

    /** @return array{0: string, 1: array<string, array<string, mixed>>}|null 对上了哪个模板、各个空是什么 */
    public function recognize(array $node): ?array
    {
        if ($this->asts === []) {
            // 长的先认：月末里面套着往后推
            $all = (array) config('formula_assist.templates', []);
            uasort($all, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            foreach ($all as $key => $tpl) {
                $this->asts[$key] = Ast::parse((string) $tpl);
            }
        }
        foreach ($this->asts as $key => $tpl) {
            if (($bind = Ast::match($tpl, $node)) !== null) {
                return [$key, $bind];
            }
        }

        return null;
    }
}
