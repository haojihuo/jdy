<?php

namespace App\Extensions;

use App\Tools\Runtime\CreditCode;

/** 话里像不像带了密钥、口令。宁可多拦：拦下的不存、不发模型、不写日志 */
final class SecretScanner
{
    private const KNOWN = [
        '/\bsk-[A-Za-z0-9_\-]{16,}/',
        '/\bAKID[A-Za-z0-9]{13,}/',
        '/\bAKIA[0-9A-Z]{12,}/',
        '/\bLTAI[A-Za-z0-9]{10,}/',
        '/\bAIza[0-9A-Za-z_\-]{30,}/',
        '/\b(gh[pousr]_|github_pat_|glpat-|xox[abprs]-)[A-Za-z0-9_\-]{10,}/',
        '/\beyJ[A-Za-z0-9_\-]{8,}\.[A-Za-z0-9_\-]{8,}/',
        '/-----BEGIN [A-Z ]*PRIVATE KEY/',
        '/\bBearer\s+[A-Za-z0-9._~+\/=\-]{12,}/i',
        // 地址里带账号口令：https://user:pass@host
        '#//[^\s/:@]+:[^\s/@]+@#',
    ];

    /** 「密钥是 xxx」「password=xxx」：后面跟着一串字母数字 */
    private const NAMED = '/(?:密钥|秘钥|密匙|口令|密码|令牌|凭证|secret|token|api[\s_\-]?key|access[\s_\-]?key|app[\s_\-]?key|app[\s_\-]?secret|password|passwd|pwd|authorization)["\']?\s*(?:是|为|:|=|就是|填|用)+\s*["\'“「]?[\x21-\x7e]{6,}/iu';

    /** 字母数字都有的 8 位以上；开头那个引号不算 */
    private const VALUE = '["\'“「]?(?=[\x21-\x7e]*[a-z])(?=[\x21-\x7e]*\d)[\x21-\x7e]{8,}';

    /** 不含「凭证」：记账凭证 PZ-2024-0001 是正常单据号 */
    private const WORDS = '密钥|秘钥|密匙|口令|密码|令牌|(?:secret(?:[\s_\-]?(?:key|id))?|token|(?:api|access|app|private)[\s_\-]?(?:key|secret)|password|passwd|pwd|authorization)(?![a-z0-9])';

    private const LOOSE = [
        // 没写「是」和冒号：密码 Abc12345678、SecretKey "Gu5t…"
        '/(?:'.self::WORDS.')["\']?\s*'.self::VALUE.'/iu',
        // 中间隔着几个字：密钥在这：xxx。说的是密码锁、密码柜的型号编号，不算
        '/(?:'.self::WORDS.')(?!(?:[^\x21-\x7e]|[()]){0,8}(?:锁|柜|箱|器|型号|编号))(?:[^\x21-\x7e]|[()]){0,8}[:=]\s*'.self::VALUE.'/iu',
        // 单独一个 key，要有冒号或等号
        '/(?<![a-z0-9])key["\']?\s*[:=]\s*'.self::VALUE.'/iu',
        '/(?<![a-z0-9])(?:ak|sk)["\']?\s*[:=]\s*'.self::VALUE.'/iu',
        // 纯数字的密码
        '/(?:密码|口令|password|passwd|pwd)\s*\d{6,}/iu',
        // 英文说法：password is xxx、the api key for login is xxx。后面得是字母数字都有的，「password is required」不算
        // 隔着的词是 label、field 这些的，说的是界面上的东西，不算
        '/(?:'.self::WORDS.')["\']?(?:\s+(?!(?:labels?|fields?|columns?|tables?|forms?|names?|models?|types?|numbers?|locks?|box|pages?|formats?|lengths?)\b)[a-z]{1,12}){0,4}?\s+(?:is|was|equals?)\s*[:=]?\s*'.self::VALUE.'/iu',
        '/(?:password|passwd|pwd)["\']?\s+(?:is|was)\s*[:=]?\s*["\']?\d{6,}/iu',
        // set the password to xxx。只有「改密码」这种说法才看 to 后面；link the token to form2024 是正常话
        '/(?<![a-z])(?:set|reset|change|update)\s+(?:[a-z]{1,12}\s+){0,3}?(?:password|passwd|pwd)\s+to\s*[:=]?\s*(?:'.self::VALUE.'|["\']?\d{6,})/iu',
        // 别的说法里 to 后面得是一串字母数字来回夹着的，12 位以上
        '/(?:'.self::WORDS.')["\']?(?:\s+[a-z]{1,12}){0,4}?\s+to\s*[:=]?\s*["\']?(?=[\w\-]*[a-z]\d)(?=[\w\-]*\d[a-z])[\w\-]{12,}/iu',
    ];

    /**
     * 正常的邮箱：@ 前面是名字加尾数（zhangsan2024）或者一串数字，后面是普通域名。
     * 紧挨在 / 或 : 后面的不算 —— https://zhangsan@host、//user:pass@host 里那是账号口令。
     */
    private const MAIL = '#(?<![\w\-.+=/:@%])(?:[a-z]{1,20}(?:[._\-][a-z]{1,20}){0,3}[._\-]?\d{0,11}|\d{5,11})@(?:(?:[a-z\-]{1,30}|\d{1,6}|[a-z]{1,20}\d{1,4})\.){1,3}[a-z]{2,10}(?![\w@:\-])#i';

    /** 写明了是什么号的长数字：发票号码 20 位、银行卡号 16～19 位。没写是什么号的仍然拦 */
    private const LONG_NUMBER = '#((?:号码|编号|单号|票号|卡号|账号|帐号|批号|订单号|流水号|序列号|条形?码)(?:是|为)?[\s:：]{0,4})\d{16,20}(?![\w\-.+=/])#u';

    /** 域名，后面不是路径，直接连着话或标点 */
    private const HOST_THEN = '//[A-Za-z0-9._\-]+(?::\d{1,5}(?![A-Za-z0-9]))?(?:[^\x00-\x7f]|[,;:!()"\'<>])';

    /** 地址参数里像凭据的名字（去掉 _ - . 再比） */
    private const URL_CREDENTIAL = '/(?:key|secret|token|password|passwd|pwd|credential|signature|jwt)$|^(?:ak|sk|pass|auth|authorization|sign|sig|sid|session|sessionid|ticket)$|^(?:accesskey|secretkey|secretid|ossaccesskey|qak|qsign)/i';

    /** 平台存照片的地方自己签的名，限时有效，不是密钥 */
    private const URL_SIGNED = '/^(?:ossaccesskeyid|signature|expires|securitytoken|xamz\w*|xoss\w*|xcos\w*|xtos\w*|qsign\w*|qak|qkeytime|qheaderlist|qurlparamlist|qsignature|authkey|token|sign|sig)$/i';

    /** 提到了密钥、口令这类词（密码锁、密码柜不算） */
    public static function mentions(string $text): bool
    {
        $text = (string) preg_replace('/(?:密码|密匙|口令)(?:锁|柜|箱|器)/u', '', self::fold($text));

        return preg_match('/(?:'.self::WORDS.'|凭证)/iu', $text) === 1;
    }

    /** 整句只有一串 8 位以上的字母数字 */
    public static function bare(string $text): bool
    {
        $text = \App\Support\Text::trim(self::fold($text), " \t\r\n\"'“”「」。，,.;；!！、");

        return preg_match('#^(?!https?://)(?=[\x21-\x7e]*[A-Za-z0-9])[\x21-\x7e]{8,}$#i', $text) === 1;
    }

    /**
     * 域名后面直接连着话，话里又有一串字母数字：https://pic.example.com的Zt7q…。照片和打字都在这里判断。
     * $photo = 这一栏本来只该是照片地址，8 位以上带数字就算；打字时只有大写和数字的多半是信用代码、型号，带 .png 这类的是文件名，都不算。
     */
    public static function afterHost(string $text, bool $photo = false): bool
    {
        return preg_match($photo
            ? '#^\s*(?:https?:)?'.self::HOST_THEN.'[^/?\#]*?(?=[A-Za-z]*\d)[A-Za-z0-9]{8,}#iu'
            : '#'.self::HOST_THEN.'[^/?\#\r\n]{0,20}?(?<![A-Za-z0-9_\-])(?=[A-Za-z0-9_\-]*[a-z])(?=[A-Za-z0-9_\-]*\d)[A-Za-z0-9_\-]{8,}+(?!\.(?:jpe?g|png|webp|gif|bmp|pdf|docx?|xlsx?)(?![A-Za-z0-9_]))#u', self::fold($text)) === 1;
    }

    public static function hit(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        $text = self::withoutMail(self::fold($text));
        if (self::afterHost($text)) {
            return true;
        }
        if (preg_match('#^\s*https?://\S+\s*$#iu', $text) === 1) {
            return self::hitUrl($text, false);
        }
        // {{变量}}、{{节点.变量}} 是引用，不是内容
        $text = (string) preg_replace('/\{\{\s*[a-z][a-z0-9_]{0,31}(?:\.[a-z][a-z0-9_]{0,31})?\s*\}\}/', ' ', $text);
        // 夹在话里的地址单独查：文件名常常是很长一串，不能按密钥算
        $bad = false;
        $text = (string) preg_replace_callback('#https?://[\x21-\x7e]+#i', static function (array $m) use (&$bad): string {
            $bad = $bad || self::hitUrl(rtrim($m[0], '"\'<>),.;'), false);

            return ' ';
        }, $text);

        return $bad || self::match([...self::KNOWN, self::NAMED, ...self::LOOSE], $text) || self::longRun($text);
    }

    /** 试跑、样例图这类输入：整段是地址就按地址查，否则按文字查 */
    public static function hitInput(string $value): bool
    {
        return preg_match('#^\s*(?:https?:/)?/\S+\s*$#iu', $value) === 1 ? self::hitUrl($value) : self::hit($value);
    }

    /**
     * 打的字（名字、说明、任务说明、一句话、对话）里有没有密钥。网址后面直接连着话的，照样按照片地址那么严查，
     * 只是先摘掉正常会写的几样：15 位以内只有大写和数字的（型号、编号），校验位算得对的信用代码，文件名，带区号的座机号，
     * 「字母-数字」的单号（HT-20240101001：1～6 个大写字母，横线后全是数字，数字一共 15 位以内），邮箱，写明了是什么号的长数字。
     * 拿不准的仍然拦；话里提到密码、密钥、AK 这些字样，或者有已知密钥开头的，一样都不摘。
     */
    public static function inWords(string $text): bool
    {
        $text = self::withoutMail($text);
        if (self::hitInput($text) || self::afterHost($text)) {
            return true;
        }
        if (! PhotoGuard::badUrl($text)) {
            return false;
        }
        if (self::mentions($text) || preg_match('/(?<![a-z0-9])(?:ak|sk|key)["\']?\s*[:：=]/iu', $text) === 1
            || preg_match('/(?<![A-Za-z])(?:AKIA|AKID|LTAI|AIza|sk-|gh[pousr]_|github_pat_|glpat-|xox[abprs]-|eyJ)/', $text) === 1) {
            return true;
        }
        $rest = preg_replace_callback('#(?<![\w\-.+=/])[A-Z0-9]{8,18}(?![\w\-.+=/])#',
            static fn (array $m): string => strlen($m[0]) <= 15 || CreditCode::valid($m[0]) ? ' ' : $m[0], $text) ?? $text;
        $rest = preg_replace(self::LONG_NUMBER, '$1', $rest) ?? $rest;
        // 座机只认「0 开头的区号 3～4 位、横线、7～8 位」，前后不能再连着别的
        $rest = preg_replace(['#(?<![\w\-.+=/])[A-Za-z0-9_\-]{1,20}\.(?:jpe?g|png|webp|gif|bmp|pdf|docx?|xlsx?)(?![A-Za-z0-9_.])#i', '#(?<![\w\-.+=/])0\d{2,3}-\d{7,8}(?![\w\-.+=/])#'], ' ', $rest) ?? $text;

        // 单号。话里单独写着 AK、SK、KEY 这些字样的不摘（AK-12345678 自己也算）
        if (preg_match('/(?<![A-Za-z])(?:AK|SK|KEY|PASS|AUTH)(?![A-Za-z])/i', $text) !== 1) {
            $rest = preg_replace_callback('#(?<![\w\-.+=/])[A-Z]{1,6}((?:-\d+)+)(?![\w\-.+=/])#',
                static fn (array $m): string => strlen(str_replace('-', '', $m[1])) <= 15 ? ' ' : $m[0], $rest) ?? $text;
        }

        return self::hitUrl($text) || self::afterHost($rest, true);
    }

    /**
     * 地址里有没有带账号、口令、令牌。$photo = 这里是照片地址：平台自己存的照片可以带限时签名，别处的带凭据一律算。
     */
    public static function hitUrl(string $url, bool $photo = true): bool
    {
        $url = trim(self::fold($url));
        $p = parse_url($url);
        if (! is_array($p) || preg_match('/[^\x21-\x7e]/', (string) ($p['host'] ?? '')) === 1) {
            // 不成样子，或者地址后面直接连着话（中间没空格）：整段按文字查
            return self::match([...self::KNOWN, self::NAMED, ...self::LOOSE], self::decode($url)) || self::afterHost(self::decode($url));
        }
        if (isset($p['user']) || isset($p['pass'])) {
            return true;
        }
        $own = $photo && self::ownHost(strtolower(trim((string) ($p['host'] ?? ''), '[]')));
        $path = self::decode((string) ($p['path'] ?? ''));
        if (self::match([...self::KNOWN, self::NAMED], $path) || (preg_match('/密钥|秘钥|密匙|口令|密码|令牌/u', $path) === 1 && self::match(self::LOOSE, $path))) {
            return true;
        }
        foreach (preg_split('/[&;?]/', ($p['query'] ?? '').'&'.($p['fragment'] ?? '')) ?: [] as $pair) {
            [$name, $value] = array_map(self::decode(...), explode('=', $pair, 2) + [1 => '']);
            $plain = (string) preg_replace('/[_\-.\[\]]/', '', $name);
            if ($own && preg_match(self::URL_SIGNED, $plain) === 1) {
                continue;
            }
            if ((mb_strlen($value) >= 4 && preg_match(self::URL_CREDENTIAL, $plain) === 1)
                || self::match([...self::KNOWN, self::NAMED, ...self::LOOSE], $name.'='.$value) || (! $own && self::longRun($value))) {
                return true;
            }
        }

        return false;
    }

    /** 记进运行记录、日志的文字：像密钥的整段不记 */
    public static function mask(string $text): string
    {
        return self::hitInput($text) ? '（像密钥的内容，没有记录）' : $text;
    }

    /** 去掉正常的邮箱再查：「网址，邮箱 zhangsan@example.com」整段会被当成「账号@域名」。话里提到密码、AK 这些的一个字都不去 */
    private static function withoutMail(string $text): string
    {
        if (! str_contains($text, '@') || self::mentions($text) || preg_match('/(?<![a-z0-9])(?:ak|sk|key|pass|auth)(?![a-z])/iu', $text) === 1) {
            return $text;
        }

        return preg_replace(self::MAIL, ' ', $text) ?? $text;
    }

    private static function fold(string $text): string
    {
        // 夹在中间的零宽字符、全角字符先还原，免得换个写法就漏过去
        $text = preg_replace('/[\x{200B}-\x{200F}\x{2060}\x{FEFF}\x{00AD}]/u', '', mb_scrub($text)) ?? $text;

        return mb_convert_kana($text, 'as');
    }

    /** 编过几层的都还原 */
    private static function decode(string $s): string
    {
        for ($i = 0; $i < 3 && ($next = rawurldecode($s)) !== $s; $i++) {
            $s = $next;
        }

        return mb_scrub(str_replace('+', ' ', $s));
    }

    /** 相对地址、本站、存照片的地方（和 SafeHttpFetcher 的白名单同一份配置） */
    private static function ownHost(string $host): bool
    {
        if ($host === '') {
            return true;
        }
        $own = [parse_url((string) config('tools.image.public_base', ''), PHP_URL_HOST), parse_url((string) config('tools.image.oss_public_url', ''), PHP_URL_HOST)];
        foreach ([...$own, ...(array) config('tools.image.allow_hosts', [])] as $h) {
            $h = is_string($h) ? strtolower((string) preg_replace('/:\d+$/', '', trim($h))) : '';
            if ($h !== '' && ($host === $h || str_ends_with($host, '.'.$h))) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $patterns */
    private static function match(array $patterns, string $text): bool
    {
        foreach ($patterns as $p) {
            if (preg_match($p, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** 很长的一串字母数字混排，不像正常说话。编号（UUID）和图片路径不算 */
    private static function longRun(string $text): bool
    {
        $text = (string) preg_replace(['/\b[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\b/i', '#/(?:[\w\-]+/)+[\w\-]+\.(?:jpe?g|png|webp|gif|bmp|pdf)\b#i'], ' ', $text);
        preg_match_all('/[A-Za-z0-9+\/_\-]{32,}/', $text, $m);
        foreach ($m[0] as $run) {
            if (preg_match('/[A-Za-z]/', $run) === 1 && preg_match('/\d/', $run) === 1) {
                return true;
            }
        }

        return false;
    }

    /** 编号这类短标识：只认一看就是密钥的几种写法 */
    public static function known(string $id): bool
    {
        return self::match(self::KNOWN, self::fold($id));
    }

    /** 数组里所有文字（含键名）逐个查。$input = 里面可能是照片地址 */
    public static function hitAny(mixed $value, bool $input = false): bool
    {
        if (is_string($value)) {
            return $input ? self::hitInput($value) : self::hit($value);
        }
        foreach (is_array($value) ? $value : [] as $k => $v) {
            if ((is_string($k) && self::hit($k)) || self::hitAny($v, $input)) {
                return true;
            }
        }

        return false;
    }
}
