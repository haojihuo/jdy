<?php

namespace App\Services\Flow;

/**
 * Field-reference checks for clean-node and multi-join formulas.
 *
 * A missing key is an error. A key that exists with null, "", 0, or a non-numeric
 * string is not an error; CleanFormulaEvaluator::toFloatish keeps that meaning.
 * Bracket rules match vueweb previewColumnTokens.persistFormulaBracketInner:
 * exact key, or a display label that maps to exactly one key. Duplicate labels do not match.
 */
final class CleanFormulaReferenceValidator
{
    /**
     * @param  list<string>  $keys
     * @param  array<string, string>  $labels  key => display label
     * @return array{ok: true, key: string}|array{ok: false, reason: 'missing'|'ambiguous'}
     */
    public function classify(string $inner, array $keys, array $labels = []): array
    {
        $token = trim($inner);
        $keySet = $this->keySet($keys);
        if ($token !== '' && isset($keySet[$token])) {
            return ['ok' => true, 'key' => $token];
        }
        $hits = [];
        foreach ($labels as $key => $label) {
            $key = trim((string) $key);
            if ($key === '' || ! isset($keySet[$key])) {
                continue;
            }
            if (trim((string) $label) === $token) {
                $hits[$key] = true;
            }
        }
        $hitKeys = array_keys($hits);
        if (count($hitKeys) === 1) {
            return ['ok' => true, 'key' => (string) $hitKeys[0]];
        }
        if (count($hitKeys) > 1) {
            return ['ok' => false, 'reason' => 'ambiguous'];
        }

        return ['ok' => false, 'reason' => 'missing'];
    }

    /**
     * @return list<string>
     */
    public function extractBracketInners(string $expression): array
    {
        if (preg_match_all('/\[[^\]]+\]/u', $expression, $matches) === false) {
            return [];
        }
        $inners = [];
        foreach ($matches[0] as $token) {
            $inner = trim(substr((string) $token, 1, -1));
            if ($inner !== '') {
                $inners[] = $inner;
            }
        }

        return $inners;
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, string>  $labels
     */
    public function rewriteExpression(string $expression, array $keys, array $labels = []): string
    {
        $rewritten = preg_replace_callback('/\[[^\]]+\]/u', function (array $m) use ($keys, $labels): string {
            $inner = trim(substr((string) $m[0], 1, -1));
            $classified = $this->classify($inner, $keys, $labels);
            if ($classified['ok'] === true) {
                return '['.$classified['key'].']';
            }

            return (string) $m[0];
        }, $expression);

        return is_string($rewritten) ? $rewritten : $expression;
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, string>  $labels
     * @return list<array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}>
     */
    public function issuesForExpression(
        string $expression,
        array $keys,
        array $labels,
        string $nodeName,
        string $nodeId,
        string $formulaField,
    ): array {
        $errors = [];
        foreach ($this->extractBracketInners($expression) as $inner) {
            $classified = $this->classify($inner, $keys, $labels);
            if ($classified['ok'] === true) {
                continue;
            }
            $errors[] = $this->issue($nodeName, $nodeId, $formulaField, $inner, $classified['reason']);
        }
        // jdy2-g6: 后端算不了的函数不再静默按 0 算，保存时提示、发布拒绝、运行报错
        foreach (CleanFormulaEvaluator::unsupportedFunctions($expression) as $fn) {
            $errors[] = $this->functionIssue($nodeName, $nodeId, $formulaField, $fn);
        }

        if (CleanFormulaEvaluator::usesAmpersand($expression)) {
            $errors[] = [
                'node_id' => $nodeId,
                'node_name' => $nodeName,
                'formula_field' => $formulaField,
                'invalid_field' => '&',
                'message' => '节点「'.$nodeName.'」的公式字段「'.$formulaField.'」：公式里不支持用 & 连接文字，请改用 CONCAT。',
            ];
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $rawConfig
     * @param  list<string>  $upstreamKeys
     * @param  array<string, string>  $labels
     * @return list<array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}>
     */
    public function collectForCleanConfig(
        array $rawConfig,
        array $upstreamKeys,
        array $labels,
        string $nodeName,
        string $nodeId,
    ): array {
        $norm = (new CleanNodeConfigNormalizer)->normalize($rawConfig);
        $items = (new CleanNodeConfigNormalizer)->orderedOutputItems($norm);
        $available = [];
        foreach ($upstreamKeys as $key) {
            $key = trim((string) $key);
            if ($key !== '') {
                $available[] = $key;
            }
        }
        $rankKeys = $available;
        foreach ($items as $item) {
            $field = is_array($item['field'] ?? null) ? $item['field'] : [];
            $name = trim((string) ($field['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            if (($item['kind'] ?? '') === 'source') {
                $rankKeys[] = $name;

                continue;
            }
            $kind = strtolower(trim((string) ($field['calc_kind'] ?? 'formula')));
            if ($kind !== 'rank' && $kind !== 'cumulative') {
                $rankKeys[] = $name;
            }
        }

        $errors = [];
        foreach ($items as $item) {
            if (($item['kind'] ?? '') === 'source') {
                $name = trim((string) ($item['field']['name'] ?? ''));
                if ($name !== '') {
                    $available[] = $name;
                }

                continue;
            }
            $field = is_array($item['field'] ?? null) ? $item['field'] : [];
            $formulaName = trim((string) ($field['name'] ?? ''));
            $kind = strtolower(trim((string) ($field['calc_kind'] ?? 'formula')));
            $before = count($errors);
            if ($kind === 'rank' || $kind === 'cumulative') {
                $src = trim((string) ($field['source_field'] ?? $field['expression'] ?? ''));
                if ($src !== '') {
                    $errors = array_merge($errors, $this->issuesForToken($src, $rankKeys, $labels, $nodeName, $nodeId, $formulaName));
                }
            } else {
                $errors = array_merge(
                    $errors,
                    $this->issuesForExpression((string) ($field['expression'] ?? ''), $available, $labels, $nodeName, $nodeId, $formulaName),
                );
            }
            if ($formulaName !== '' && count($errors) === $before) {
                $available[] = $formulaName;
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $cfg
     * @param  list<list<string>>  $branchColumns
     * @return list<array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}>
     */
    public function collectForMultiJoinConfig(
        array $cfg,
        array $branchColumns,
        string $nodeName,
        string $nodeId,
    ): array {
        $branchCount = max(count($branchColumns), 2);
        $normalizer = new MultiJoinNodeConfigNormalizer;
        $norm = $normalizer->normalize($cfg, $branchCount);
        $sourceNames = is_array($norm['source_labels'] ?? null) ? $norm['source_labels'] : [];
        $compiled = $normalizer->compileMeasures($norm['measures'], $sourceNames);
        $dimKeys = [];
        foreach ($norm['dimensions'] as $dimension) {
            $code = trim((string) ($dimension['dimension_code'] !== '' ? $dimension['dimension_code'] : $dimension['dimension_name']));
            if ($code !== '' && ! in_array($code, $dimKeys, true)) {
                $dimKeys[] = $code;
            }
        }

        $errors = [];
        foreach ($norm['measures'] as $measure) {
            if (! is_array($measure)) {
                continue;
            }
            $kind = strtolower(trim((string) ($measure['kind'] ?? 'source')));
            if ($kind !== 'formula') {
                continue;
            }
            $formulaName = trim((string) ($measure['output_field'] ?? ''));
            $expression = (string) ($measure['expression'] ?? '');
            foreach (MultiJoinNodeConfigNormalizer::extractAggRefs($expression) as $ref) {
                $bi = MultiJoinNodeConfigNormalizer::resolveSourceIndex((string) $ref['table'], $sourceNames);
                $invalid = (string) $ref['table'].'.'.(string) $ref['field'];
                if ($bi < 0) {
                    $errors[] = $this->issue($nodeName, $nodeId, $formulaName, $invalid, 'missing');

                    continue;
                }
                $columns = $branchColumns[$bi] ?? [];
                if ($this->classify((string) $ref['field'], $columns, [])['ok'] !== true) {
                    $errors[] = $this->issue($nodeName, $nodeId, $formulaName, (string) $ref['field'], 'missing');
                }
            }
        }

        $available = $dimKeys;
        foreach ($compiled['sources'] as $source) {
            $key = trim((string) ($source['key'] ?? ''));
            if ($key !== '') {
                $available[] = $key;
            }
        }
        foreach ($compiled['users'] as $user) {
            $output = trim((string) ($user['output'] ?? ''));
            if (($user['kind'] ?? '') === 'formula') {
                $before = count($errors);
                $errors = array_merge(
                    $errors,
                    $this->issuesForExpression((string) ($user['evalExpr'] ?? ''), $available, [], $nodeName, $nodeId, $output),
                );
                if ($output !== '' && count($errors) === $before) {
                    $available[] = $output;
                }

                continue;
            }
            if ($output !== '') {
                $available[] = $output;
            }
        }

        return $errors;
    }

    /**
     * @param  list<array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}>  $errors
     */
    public function firstMessage(array $errors): string
    {
        return (string) ($errors[0]['message'] ?? '');
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, string>  $labels
     * @return list<array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}>
     */
    private function issuesForToken(
        string $token,
        array $keys,
        array $labels,
        string $nodeName,
        string $nodeId,
        string $formulaField,
    ): array {
        $brackets = $this->extractBracketInners($token);
        if ($brackets !== []) {
            return $this->issuesForExpression($token, $keys, $labels, $nodeName, $nodeId, $formulaField);
        }
        $classified = $this->classify($token, $keys, $labels);
        if ($classified['ok'] === true) {
            return [];
        }

        return [$this->issue($nodeName, $nodeId, $formulaField, trim($token), $classified['reason'])];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, true>
     */
    private function keySet(array $keys): array
    {
        $set = [];
        foreach ($keys as $key) {
            $key = trim((string) $key);
            if ($key !== '') {
                $set[$key] = true;
            }
        }

        return $set;
    }

    /**
     * @return array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}
     */
    private function functionIssue(string $nodeName, string $nodeId, string $formulaField, string $fn): array
    {
        $message = "数据工厂公式用了算不了的函数：\n\n"
            .'节点：'.$nodeName."\n"
            .'公式字段：'.$formulaField."\n"
            .'函数：'.$fn."\n\n"
            .'数据工厂暂不支持这个函数，算出来会不对。请改用函数面板里列出的函数。';

        return [
            'node_id' => $nodeId,
            'node_name' => $nodeName,
            'formula_field' => $formulaField,
            'invalid_field' => $fn.'()',
            'message' => $message,
        ];
    }

    /**
     * @return array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}
     */
    private function issue(string $nodeName, string $nodeId, string $formulaField, string $invalidField, string $reason): array
    {
        $why = $reason === 'ambiguous'
            ? "\u{8BE5}\u{540D}\u{79F0}\u{5728}\u{5F53}\u{524D}\u{8282}\u{70B9}\u{5339}\u{914D}\u{5230}\u{591A}\u{4E2A}\u{5B57}\u{6BB5}\u{FF0C}\u{4E0D}\u{80FD}\u{6309}\u{540D}\u{79F0}\u{5F15}\u{7528}\u{3002}"
            : "\u{8BE5}\u{5B57}\u{6BB5}\u{4E0D}\u{5B58}\u{5728}\u{4E8E}\u{5F53}\u{524D}\u{8282}\u{70B9}\u{53EF}\u{8BBF}\u{95EE}\u{7684}\u{4E0A}\u{6E38}\u{5B57}\u{6BB5}\u{96C6}\u{5408}\u{4E2D}\u{3002}\u{8BF7}\u{68C0}\u{67E5}\u{5B57}\u{6BB5}\u{662F}\u{5426}\u{5DF2}\u{5220}\u{9664}\u{3001}\u{91CD}\u{547D}\u{540D}\u{6216}\u{672A}\u{88AB}\u{9009}\u{62E9}\u{3002}";
        $message = "\u{6570}\u{636E}\u{5DE5}\u{5382}\u{516C}\u{5F0F}\u{5F15}\u{7528}\u{9519}\u{8BEF}\u{FF1A}\n\n"
            ."\u{8282}\u{70B9}\u{FF1A}".$nodeName."\n"
            ."\u{516C}\u{5F0F}\u{5B57}\u{6BB5}\u{FF1A}".$formulaField."\n"
            ."\u{65E0}\u{6548}\u{5B57}\u{6BB5}\u{FF1A}".$invalidField."\n\n"
            .$why;

        return [
            'node_id' => $nodeId,
            'node_name' => $nodeName,
            'formula_field' => $formulaField,
            'invalid_field' => $invalidField,
            'message' => $message,
        ];
    }
}

final class FormulaReferenceException extends \RuntimeException
{
    /**
     * @param  list<array{node_id: string, node_name: string, formula_field: string, invalid_field: string, message: string}>  $errors
     */
    public function __construct(string $message, public readonly array $errors = [])
    {
        parent::__construct($message);
    }
}
