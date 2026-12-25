<?php

namespace App\Domain\Generation\Publishing;

use App\Domain\Generation\Publishing\PublishFacts as F;

/**
 * 回复出门前的最后一道：AI 不能说它来发布、已经发布了，也不能把发布状态说反。
 *
 * 逐句看，只动说错的那一句：去掉，换成按真实记录说的一句。其余原样。
 */
final class PublishClaims
{
    private const ACT = '(?:发布|上线|同步(?!骤))';

    /** 让用户去点、说条件、说做不到：都不是在声称 */
    private const HARMLESS = '/点(?:一?下|击)?[^，。；]{0,8}(?:发布|同步)|(?<![帮给为替])您(?:自己)?(?:再|来|去)?(?:发布|同步)|如果|要是|万一|假如|不能(?:替|帮)|没法|无法|不会|需要您|由您|等您/u';

    /**
     * @return array{text: string, changed: bool}
     */
    public static function fix(string $reply, ?array $facts): array
    {
        if ($facts === null || preg_match('/发布|上线|同步/u', $reply) !== 1) {
            return ['text' => $reply, 'changed' => false];
        }

        $offered = false;
        $changed = false;
        $kept = [];
        foreach (preg_split('/(?<=[。！？!?；;\n])/u', $reply, -1, PREG_SPLIT_NO_EMPTY) ?: [$reply] as $sentence) {
            $why = self::offence($sentence, $facts);
            if ($why === null) {
                $kept[] = $sentence;

                continue;
            }
            $changed = true;
            $offered = $offered || $why === 'offer';
        }
        if (! $changed) {
            return ['text' => $reply, 'changed' => false];
        }

        $text = rtrim(implode('', $kept));
        $truth = $facts['headline'].($offered ? '发布和同步要您自己点按钮，我不能替您做。' : '');

        return ['text' => trim($text."\n".$truth), 'changed' => true];
    }

    private static function offence(string $s, array $facts): ?string
    {
        $act = self::ACT;
        if (preg_match('/'.$act.'/u', $s) !== 1) {
            return null;
        }
        $state = $facts['state'];
        $inUse = in_array($state, F::IN_USE, true);

        if (preg_match(self::HARMLESS, $s) !== 1) {
            // 「我这就帮您发布」「我来同步，可以吗」
            if (preg_match('/我(?:们)?(?:这就|马上|现在|来|去|直接|先|再|可以|会|能|就|接着|继续|帮您|帮你|给您|给你|替您|替你)+[^，。；「]{0,12}'.$act.'/u', $s) === 1
                || preg_match('/(?:要|需要)我(?:现在|直接|帮您|帮你|来)*[^，。；]{0,8}'.$act.'/u', $s) === 1) {
                return 'offer';
            }
            // 「已经帮您发布好了」
            if (preg_match('/(?:我|已经?|刚刚?|刚才)(?:帮您|帮你|给您|为您|替您|替你)[^，。；]{0,12}'.$act.'/u', $s) === 1) {
                return 'offer';
            }
        }

        $negated = preg_match('/没有?|未|尚未|不|之前|才能|后/u', $s) === 1;
        // 「已经发布」「发布成功」，可记录上不是
        if (! $negated && ! $inUse && preg_match('/已经?(?:正式)?(?:发布|上线)|(?:发布|上线)(?:成功|完成|好了|完了|上去了)/u', $s) === 1) {
            return 'state';
        }
        if (! $negated && $facts['unpublished'] && preg_match('/已经?同步|同步(?:成功|完成|好了|完了|过去了)/u', $s) === 1) {
            return 'state';
        }
        // 「系统还没发布」，可已经建了一部分或在用了
        if (($inUse || $state === F::HALF) && preg_match('/(?:还没有?|尚未|并未|没有?)(?:正式)?(?:发布|上线)(?!完|成功|好)/u', $s) === 1) {
            return 'state';
        }
        if ($inUse && preg_match('/(?:等|待)[^，。；]{0,6}(?:发布|上线)(?:以|之)?后|(?:发布|上线)(?:以|之)?后(?:才|就)/u', $s) === 1) {
            return 'state';
        }
        // 自检没过却说可以直接发布
        if ($facts['errors'] > 0 && ! $inUse && preg_match('/(?:可以|能)(?:直接)?(?:点「?)?(?:发布|上线)|直接点「?发布/u', $s) === 1 && preg_match('/才|改好|修好|不能|不可以|先/u', $s) !== 1) {
            return 'state';
        }

        return null;
    }
}
