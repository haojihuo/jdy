<?php

namespace App\Modules\Coop\Ports;

interface ScorePort
{
    /**
     * @return array{total:float, tier:?string, tags:list<string>, stars:?float, review_count:int, in_protection:bool}
     *  E 的 ScoreQuery 不存在或返回 null 时按「新入驻保护」处理（总分 70、在保护期）。
     */
    public function scoreOf(int $subjectId): array;
}
