<?php

namespace App\Tools\Runtime;

use App\Tools\Definition\ToolDefinition;
use Throwable;

/** 用一次大约几点（按钮旁、建议卡、说明卡共用）。估不出来就说按用量，不编数字 */
final class ToolPrice
{
    /** @return array{points: float|null, text: string} */
    public static function of(ToolDefinition $def): array
    {
        try {
            $points = (float) (app(ToolRunner::class)->estimate($def, [])['points'] ?? 0);
        } catch (Throwable) {
            $points = 0.0;
        }

        return $points > 0
            ? ['points' => $points, 'text' => '每次约 '.rtrim(rtrim(sprintf('%.2F', $points), '0'), '.').' 点']
            : ['points' => null, 'text' => '按用量扣点'];
    }
}
