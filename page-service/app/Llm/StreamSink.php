<?php

namespace App\Llm;

/** 流式请求边收边往外递：正文、思考、工具调用的进度；顺带问一句「还要不要等」。 */
interface StreamSink
{
    /** 来了一段正文 */
    public function content(string $delta): void;

    /** 来了一段思考（界面上只显示「思考中」，不显示原文） */
    public function reasoning(string $delta): void;

    /** 第 index 个工具调用：函数名（第一片就有）、参数到现在收了多少字 */
    public function toolCall(int $index, string $name, int $argumentChars): void;

    /** 每隔一会儿叫一次（没有数据的时候也叫）。回 false = 别等了（用户点了停止） */
    public function alive(): bool;

    /** 这一次请求作废、要重来：前面递过来的内容都不要了 */
    public function discard(): void;
}
