<?php

namespace App\Site\Config;

/**
 * 区块 schema.json 的 JSON Schema 子集校验（S1-接口 §3.1）：type properties required additionalProperties(恒为 false) items
 * minItems maxItems minLength maxLength minimum maximum enum pattern format。不支持 $ref / oneOf / anyOf（遇到当成不认识的 schema 拒绝）。
 *
 * 返回清洗过的值（去控制字符、richtext 过白名单）；错误追加进 $errors（{path, code, message}）。
 */
final class SchemaValidator
{
    public const DEFAULT_MAX_STRING = 500;

    public const DEFAULT_MAX_RICHTEXT = 20000;

    public const DEFAULT_MAX_ITEMS = 50;

    private const MAX_DEPTH = 8;

    /** @var (callable(string, string): ?string)|null 额外的格式检查（例如 asset:<id> 必须是本站素材），返回错误说明或 null */
    private $extraCheck;

    /** @var (callable(string): bool)|null 平台素材 lib:<id> 是否真实存在；没给 = 一律不认 lib:（服务商主题包就是这样） */
    private $libraryCheck;

    /**
     * @param  (callable(string, string): ?string)|null  $extraCheck
     * @param  (callable(string): bool)|null  $libraryCheck
     */
    public function __construct(?callable $extraCheck = null, ?callable $libraryCheck = null)
    {
        $this->extraCheck = $extraCheck;
        $this->libraryCheck = $libraryCheck;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<array{path: string, code: string, message: string}>  $errors
     */
    public function validate(array $schema, mixed $value, string $path, array &$errors, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            $errors[] = self::err($path, 'too_deep', '层级太深');

            return null;
        }
        foreach (['$ref', 'oneOf', 'anyOf', 'allOf', 'not', 'if'] as $unsupported) {
            if (array_key_exists($unsupported, $schema)) {
                $errors[] = self::err($path, 'schema_unsupported', '区块参数定义用了不支持的写法：'.$unsupported);

                return null;
            }
        }
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $type = $type[0] ?? null;
        }
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            if (! in_array($value, $schema['enum'], true)) {
                $errors[] = self::err($path, 'not_in_enum', '只能从给定的选项里选');

                return null;
            }

            return $value;
        }

        return match ($type) {
            'object' => $this->object($schema, $value, $path, $errors, $depth),
            'array' => $this->array($schema, $value, $path, $errors, $depth),
            'string' => $this->string($schema, $value, $path, $errors),
            'integer' => $this->number($schema, $value, $path, $errors, true),
            'number' => $this->number($schema, $value, $path, $errors, false),
            'boolean' => is_bool($value) ? $value : $this->fail($errors, $path, 'not_boolean', '应为是 / 否'),
            default => $this->fail($errors, $path, 'schema_unsupported', '区块参数定义缺少 type'),
        };
    }

    /** @param  list<array{path: string, code: string, message: string}>  $errors */
    private function object(array $schema, mixed $value, string $path, array &$errors, int $depth): ?array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $errors[] = self::err($path, 'not_object', '应为对象');

            return null;
        }
        $props = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $out = [];
        foreach ($value as $k => $v) {
            $sub = $path === '' ? (string) $k : $path.'.'.$k;
            if (! is_string($k) || ! isset($props[$k]) || ! is_array($props[$k])) {
                // additionalProperties 一律按 false（H7：未知参数一律拒）
                $errors[] = self::err($sub, 'unknown_key', '不认识的参数');

                continue;
            }
            if ($v === null) {
                continue;   // null = 没填，按缺省处理
            }
            $clean = $this->validate($props[$k], $v, $sub, $errors, $depth + 1);
            if ($clean !== null) {
                $out[$k] = $clean;
            }
        }
        foreach ((array) ($schema['required'] ?? []) as $req) {
            if (is_string($req) && (! array_key_exists($req, $value) || $value[$req] === null || $value[$req] === '' || $value[$req] === [])) {
                $errors[] = self::err($path === '' ? $req : $path.'.'.$req, 'required', '必填');
            }
        }

        return $out;
    }

    /** @param  list<array{path: string, code: string, message: string}>  $errors */
    private function array(array $schema, mixed $value, string $path, array &$errors, int $depth): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $errors[] = self::err($path, 'not_array', '应为列表');

            return null;
        }
        $max = isset($schema['maxItems']) ? (int) $schema['maxItems'] : self::DEFAULT_MAX_ITEMS;
        $min = (int) ($schema['minItems'] ?? 0);
        if (count($value) > $max) {
            $errors[] = self::err($path, 'too_many', "最多 {$max} 项");

            return null;
        }
        if (count($value) < $min) {
            $errors[] = self::err($path, 'too_few', "至少 {$min} 项");
        }
        $items = is_array($schema['items'] ?? null) ? $schema['items'] : null;
        if ($items === null) {
            $errors[] = self::err($path, 'schema_unsupported', '区块参数定义缺少 items');

            return null;
        }
        $out = [];
        foreach ($value as $i => $v) {
            $clean = $this->validate($items, $v, $path.'['.$i.']', $errors, $depth + 1);
            if ($clean !== null) {
                $out[] = $clean;
            }
        }

        return $out;
    }

    /** @param  list<array{path: string, code: string, message: string}>  $errors */
    private function string(array $schema, mixed $value, string $path, array &$errors): ?string
    {
        if (! is_string($value)) {
            if (is_int($value) || is_float($value)) {
                $value = (string) $value;
            } else {
                $errors[] = self::err($path, 'not_string', '应为文字');

                return null;
            }
        }
        $format = (string) ($schema['format'] ?? '');
        $multiline = in_array($format, ['richtext', 'textarea'], true);
        $value = Formats::stripControl($value, $multiline);
        if ($format !== 'richtext' && $format !== 'textarea') {
            $value = trim($value);
        }
        $max = isset($schema['maxLength']) ? (int) $schema['maxLength'] : ($format === 'richtext' ? self::DEFAULT_MAX_RICHTEXT : self::DEFAULT_MAX_STRING);
        $max = min($max, $format === 'richtext' ? 100000 : 20000);
        if (mb_strlen($value) > $max) {
            $errors[] = self::err($path, 'too_long', "最多 {$max} 个字");

            return null;
        }
        if (isset($schema['minLength']) && mb_strlen($value) < (int) $schema['minLength']) {
            $errors[] = self::err($path, 'too_short', '至少 '.(int) $schema['minLength'].' 个字');

            return null;
        }
        if ($value === '') {
            return '';
        }
        if ($format === 'richtext') {
            return HtmlSanitizer::clean($value);
        }
        if ($format === 'image' && $this->libraryCheck !== null && str_starts_with($value, 'lib:')) {
            if (! Formats::library($value) || ! ($this->libraryCheck)($value)) {
                $errors[] = self::err($path, 'bad_image', '平台素材不存在');

                return null;
            }

            return $value;
        }
        if ($format !== '' && ! Formats::check($format, $value)) {
            $errors[] = self::err($path, 'bad_'.$format, match ($format) {
                'link' => '链接只能是站内页面、http(s) 网址、电话或邮箱',
                'image' => '图片只能是上传的素材或 https 图片地址',
                'color' => '颜色格式应为 #RRGGBB',
                default => '格式不对',
            });

            return null;
        }
        if (isset($schema['pattern']) && is_string($schema['pattern'])) {
            $re = '/'.str_replace('/', '\/', $schema['pattern']).'/u';
            if (@preg_match($re, $value) !== 1) {
                $errors[] = self::err($path, 'pattern', '格式不对');

                return null;
            }
        }
        if ($this->extraCheck !== null && $format !== '') {
            $problem = ($this->extraCheck)($format, $value);
            if ($problem !== null) {
                $errors[] = self::err($path, 'bad_'.$format, $problem);

                return null;
            }
        }

        return $value;
    }

    /** @param  list<array{path: string, code: string, message: string}>  $errors */
    private function number(array $schema, mixed $value, string $path, array &$errors, bool $integer): int|float|null
    {
        if (is_string($value) && is_numeric($value)) {
            $value = $integer && ctype_digit(ltrim($value, '-')) ? (int) $value : (float) $value;
        }
        if ($integer && is_float($value) && floor($value) === $value) {
            $value = (int) $value;
        }
        if ($integer ? ! is_int($value) : ! (is_int($value) || is_float($value))) {
            $errors[] = self::err($path, 'not_number', $integer ? '应为整数' : '应为数字');

            return null;
        }
        if (isset($schema['minimum']) && $value < $schema['minimum']) {
            $errors[] = self::err($path, 'too_small', '不能小于 '.$schema['minimum']);

            return null;
        }
        if (isset($schema['maximum']) && $value > $schema['maximum']) {
            $errors[] = self::err($path, 'too_large', '不能大于 '.$schema['maximum']);

            return null;
        }

        return $value;
    }

    /** @param  list<array{path: string, code: string, message: string}>  $errors */
    private function fail(array &$errors, string $path, string $code, string $message): mixed
    {
        $errors[] = self::err($path, $code, $message);

        return null;
    }

    /** @return array{path: string, code: string, message: string} */
    public static function err(string $path, string $code, string $message): array
    {
        return ['path' => $path, 'code' => $code, 'message' => $message];
    }

    /** 按 schema 补 default（渲染前用；只补对象一层层的 default，不造数组元素） */
    public static function applyDefaults(array $schema, mixed $value): mixed
    {
        $type = $schema['type'] ?? null;
        if ($type === 'object') {
            $value = is_array($value) ? $value : [];
            foreach ((array) ($schema['properties'] ?? []) as $k => $sub) {
                if (! is_array($sub)) {
                    continue;
                }
                if (! array_key_exists($k, $value) || $value[$k] === null) {
                    if (array_key_exists('default', $sub)) {
                        $value[$k] = $sub['default'];
                    } elseif (($sub['type'] ?? null) === 'object') {
                        $value[$k] = self::applyDefaults($sub, []);
                    } else {
                        continue;
                    }
                }
                $value[$k] = self::applyDefaults($sub, $value[$k]);
            }

            return $value;
        }
        if ($type === 'array' && is_array($value) && is_array($schema['items'] ?? null)) {
            return array_map(fn ($v) => self::applyDefaults($schema['items'], $v), $value);
        }

        return $value;
    }
}
