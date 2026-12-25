<?php

namespace App\Extensions\Build;

use App\Extensions\ExtException;
use App\Extensions\PhotoGuard;
use App\Extensions\SecretScanner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** 对话接口收到的内容：先收拾干净、拦下密钥，后面只用收拾过的 */
final class BuildInput
{
    private const ASK_KEYS = ['target', 'method', 'reuse', 'fields'];

    /** @return array{text: string, answers: array<string, string>, target: array<string, mixed>|null, images: list<string>} */
    public static function message(Request $r, ?BuildSession $s = null): array
    {
        $text = self::str($r->input('text'), 2000, '一次最多说 2000 个字，请说短一点');
        $answers = [];
        foreach (is_array($r->input('answers')) ? $r->input('answers') : [] as $k => $v) {
            if (in_array($k, self::ASK_KEYS, true)) {
                $answers[$k] = self::str($v, 500, '回答太长了，请说短一点');
            }
        }
        $in = [
            'text' => $text, 'answers' => array_filter($answers, static fn (string $v): bool => $v !== ''),
            'target' => self::target($r->input('target')), 'images' => self::images($r->input('sample_images')),
        ];
        $names = array_column($in['target']['fields'] ?? [], 'label');
        $words = [$text, ...array_values($answers), $in['target']['form_name'] ?? '', ...$names];
        if (SecretScanner::hitAny($words) || array_filter($words, SecretScanner::inWords(...)) !== []) {
            throw ExtException::secret();
        }
        // 分两句说：上一句提到密钥，这一句只有一串字母数字。点选项的不算
        $options = array_merge([], ...array_map(static fn (array $a): array => array_column((array) ($a['options'] ?? []), 'value'), array_values((array) ($s?->pending_asks))));
        $bare = array_filter([$text, ...array_values(array_diff($answers, $options))], SecretScanner::bare(...));
        if ($s !== null && $bare !== [] && self::saidSecret($s)) {
            throw ExtException::secret();
        }

        return $in;
    }

    /**
     * 上一句有没有提到密钥。没做成的那句不会存进对话，所以另记一个标记：只记提没提，不记说了什么。
     */
    private static function saidSecret(BuildSession $s): bool
    {
        return (bool) (Cache::get('ext:said-secret:'.$s->id)
            ?? SecretScanner::mentions((string) BuildTurn::query()->where('session_id', $s->id)->where('role', 'user')->orderByDesc('seq')->value('text')));
    }

    public static function remember(BuildSession $s, bool $said): void
    {
        Cache::put('ext:said-secret:'.$s->id, $said, now()->addDay());
    }

    /** @return array{origin: string, studio_session_id: int|null, target: array<string, mixed>|null, template_key: string, client_token: string} */
    public static function open(Request $r): array
    {
        $origin = $r->input('origin', 'center');
        if (! in_array($origin, ['center', 'studio'], true)) {
            throw ExtException::invalid('来源不对，请从页面重新进来');
        }
        $template = $r->input('template_key');
        if ($template !== null && $template !== '' && (! is_string($template) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $template) !== 1)) {
            throw ExtException::invalid('没有这个模板');
        }
        $studio = $r->input('studio_session_id');

        return [
            'origin' => $origin, 'studio_session_id' => is_numeric($studio) && (int) $studio > 0 ? (int) $studio : null,
            'target' => self::target($r->input('target')), 'template_key' => (string) $template, 'client_token' => self::token($r),
        ];
    }

    /** 试跑的输入：照片只收地址 @return array<string, mixed> */
    public static function trial(Request $r): array
    {
        $inputs = $r->input('inputs');
        if (! is_array($inputs) || $inputs === [] || count($inputs) > 20) {
            throw ExtException::invalid('请先放一张照片，或者填上要试的内容');
        }
        array_walk_recursive($inputs, static function (mixed $v): void {
            if (is_string($v) && preg_match('#^\s*(data|file|blob):#i', $v) === 1) {
                throw ExtException::invalid('照片要先上传，再来试');
            }
        });
        // 照片地址也查：平台自己的照片可以带签名，别处的地址带账号、令牌的不收
        if (PhotoGuard::anyIn($inputs) || SecretScanner::hitAny($inputs, true)) {
            throw ExtException::secret();
        }

        return $inputs;
    }

    public static function rev(Request $r): int
    {
        $rev = $r->input('rev');
        if (! is_numeric($rev) || (int) $rev < 1) {
            throw ExtException::invalid('页面不是最新的，请刷新再试');
        }

        return (int) $rev;
    }

    public static function token(Request $r): string
    {
        $t = $r->input('client_token');
        if (! is_string($t) || preg_match('/^[A-Za-z0-9_\-]{16,64}$/', $t) !== 1 || SecretScanner::known($t)) {
            throw ExtException::invalid('页面不是最新的，请刷新再试');
        }

        return $t;
    }

    /** @return array{system_id: string, column_id: string, field_id: string} */
    public static function bound(Request $r): array
    {
        $out = ['system_id' => self::id($r->input('system_id')), 'column_id' => self::id($r->input('column_id')), 'field_id' => self::id($r->input('field_id'))];
        if (in_array('', $out, true)) {
            throw ExtException::invalid('缺少挂在哪张表的信息');
        }

        return $out;
    }

    /** @return array{system_id: string|int, column_id: string|int, form_name: string, fields: list<array{id: string|int, label: string, type: string}>}|null */
    private static function target(mixed $raw): ?array
    {
        if ($raw === null || $raw === []) {
            return null;
        }
        // 编号、类型也查：不存、不带回去
        foreach (is_array($raw) ? [$raw['system_id'] ?? '', $raw['column_id'] ?? '', ...array_values(array_filter((array) ($raw['fields'] ?? []), 'is_array'))] : [] as $v) {
            foreach (is_array($v) ? [$v['id'] ?? '', $v['type'] ?? ''] : [$v] as $id) {
                if (is_string($id) && SecretScanner::known($id)) {
                    throw ExtException::secret();
                }
            }
        }
        if (! is_array($raw) || self::id($raw['system_id'] ?? null) === '' || self::id($raw['column_id'] ?? null) === '') {
            throw ExtException::invalid('选的表不对，请重新选');
        }
        $fields = [];
        foreach (array_slice(is_array($raw['fields'] ?? null) ? $raw['fields'] : [], 0, 300) as $f) {
            if (is_array($f) && self::id($f['id'] ?? null) !== '' && is_string($f['label'] ?? null) && trim($f['label']) !== '') {
                $fields[] = ['id' => $f['id'], 'label' => mb_substr(trim($f['label']), 0, 100), 'type' => is_string($f['type'] ?? null) && preg_match('/^[a-z][a-z0-9_\-]{0,39}$/i', $f['type']) === 1 && ! SecretScanner::hit($f['type']) ? $f['type'] : ''];
            }
        }

        return [
            'system_id' => $raw['system_id'], 'column_id' => $raw['column_id'],
            'form_name' => mb_substr(is_string($raw['form_name'] ?? null) ? trim($raw['form_name']) : '', 0, 100), 'fields' => $fields,
        ];
    }

    private static function id(mixed $v): string
    {
        return (is_int($v) || is_string($v)) && preg_match('/^[\w.:\-]{1,128}$/', (string) $v) === 1 && ! SecretScanner::known((string) $v) ? (string) $v : '';
    }

    /** @return list<string> */
    private static function images(mixed $raw): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (! is_array($raw) || count($raw) > 3) {
            throw ExtException::invalid('一次最多放 3 张照片');
        }
        foreach ($raw as $u) {
            if (! is_string($u) || mb_strlen($u) > 2048 || preg_match('#^(https?://|/)\S+$#', $u) !== 1) {
                throw ExtException::invalid('照片要先上传，再发过来');
            }
            if (PhotoGuard::badUrl($u)) {
                throw ExtException::secret();
            }
        }

        return array_values(array_unique($raw));
    }

    private static function str(mixed $v, int $max, string $tooLong): string
    {
        $v = is_scalar($v) ? trim((string) $v) : '';
        if (mb_strlen($v) > $max) {
            throw ExtException::invalid($tooLong);
        }

        return $v;
    }
}
