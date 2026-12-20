<?php

namespace App\Llm;

/** 把一份请求发给一个型号，流式收完，回整条消息。自动测试里换成照剧本回答的假模型。 */
interface ChatTransport
{
    /**
     * @param  array<string, mixed>  $payload  PayloadShaper 拼好的
     *
     * @throws LlmException
     */
    public function send(ModelSpec $spec, array $payload, StreamSink $sink): ChatResult;
}
