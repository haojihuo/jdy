#!/usr/bin/env python3
"""R3 对话上下文：对已有文件的最小增量。用法 patch_r3.py <ai-service 根目录>。每处替换必须恰好命中一次。"""
import re, sys
root = sys.argv[1].rstrip('/')

def edit(rel, fn):
    p = f'{root}/{rel}'
    s = open(p, encoding='utf-8').read()
    n = fn(s)
    if n == s:
        sys.exit(f'NO CHANGE {rel}')
    open(p, 'w', encoding='utf-8').write(n)
    print('patched', rel)

def once(s, old, new, rel=''):
    c = s.count(old)
    if c != 1:
        sys.exit(f'expected 1 match, got {c}: {rel}: {old[:80]!r}')
    return s.replace(old, new)

# 1. ModifyService::historyText → ConversationContext::studioHistory
def modify(s):
    pat = re.compile(r'(    private function historyText\(AiGenSession \$session\): string\n    \{\n)(.*?)(\n        return implode\("\\n", \$lines\);\n    \}\n)', re.S)
    m = list(pat.finditer(s))
    if len(m) != 1:
        sys.exit(f'ModifyService historyText matches={len(m)}')
    m = m[0]
    body = ("        // R3 对话上下文：较早的对话整理成要点放在最前面，最近的原话照旧（格式不变，见 ConversationContext::studioHistory）\n"
            "        return app(\\App\\Domain\\Context\\Conversation\\ConversationContext::class)->studioHistory($session);\n    }\n")
    return s[:m.start()] + m.group(1) + body + s[m.end():]
edit('app/Domain/Generation/Modify/ModifyService.php', modify)

# 2. InsightService::history → ConversationContext::insightHistory
def insight(s):
    pat = re.compile(r'(    private function history\(AiInsightSession \$session\): array\n    \{\n)(.*?)(\n        return \$messages;\n    \}\n)', re.S)
    m = list(pat.finditer(s))
    if len(m) != 1:
        sys.exit(f'InsightService history matches={len(m)}')
    m = m[0]
    if 'limit(6)' not in m.group(2):
        sys.exit('InsightService history body unexpected')
    body = ("        // R3 对话上下文：较早的轮次整理成要点放在最前面，最近几轮原样带上（见 ConversationContext::insightHistory）\n"
            "        return app(\\App\\Domain\\Context\\Conversation\\ConversationContext::class)->insightHistory($session);\n    }\n")
    return s[:m.start()] + m.group(1) + body + s[m.end():]
edit('app/Insight/InsightService.php', insight)

# 3. GuideService：最近几轮 + 要点拼在这一问后面
def guide(s):
    s = once(s, "        $history = $session->turn_count > 0 ? $this->history($session) : [];\n",
             "        // R3 对话上下文：较早的问答整理成要点（$memo 拼在这一问后面），最近几轮原样带上\n"
             "        ['history' => $history, 'memo' => $memo] = $session->turn_count > 0\n"
             "            ? app(\\App\\Domain\\Context\\Conversation\\ConversationContext::class)->guideHistory($session) : ['history' => [], 'memo' => ''];\n", 'GuideService')
    s = once(s, "$this->agent->run($question, $history, $emit, static fn (): bool => Cache::has($cancelKey), $mode, $reader->prompt(), $configure);",
             "$this->agent->run($question, $history, $emit, static fn (): bool => Cache::has($cancelKey), $mode, $reader->prompt().$memo, $configure);", 'GuideService')
    return s
edit('app/Domain/Guide/GuideService.php', guide)

# 4. PlanGate：整理调模型（COSTLY），清空不调（FREE）
def plangate(s):
    s = once(s, "        ['#^sessions/\\*/capability-fit/generate$#', UsageContext::SCENE_GENERATE, null],\n",
             "        ['#^sessions/\\*/capability-fit/generate$#', UsageContext::SCENE_GENERATE, null],\n"
             "        // R3：手动整理对话记忆（便宜模型把较早的对话并成要点）\n"
             "        ['#^sessions/\\*/conversation/compress$#', UsageContext::SCENE_CHAT, null],\n"
             "        ['#^insight/sessions/\\*/conversation/compress$#', UsageContext::SCENE_INSIGHT, null],\n", 'PlanGate')
    s = once(s, "        '#^sessions/\\*/attachments/\\*$#',\n        '#^context/settings$#',\n",
             "        '#^sessions/\\*/attachments/\\*$#',\n        '#^context/settings$#',\n"
             "        // R3：清空对话记忆 / 新开话题，不调模型\n"
             "        '#^sessions/\\*/conversation/clear$#',\n"
             "        '#^insight/sessions/\\*/conversation/clear$#',\n", 'PlanGate')
    return s
edit('app/Http/Middleware/PlanGate.php', plangate)

# 5. 路由
def ctx_routes(s):
    s = once(s, "use App\\Domain\\Context\\Http\\ContextController;\n",
             "use App\\Domain\\Context\\Http\\ContextController;\nuse App\\Domain\\Context\\Http\\ConversationController;\n", 'ai_context')
    s = once(s, "    Route::post('/sessions/{session}/research', [ContextController::class, 'research'])->whereNumber('session');\n",
             "    Route::post('/sessions/{session}/research', [ContextController::class, 'research'])->whereNumber('session');\n\n"
             "    // R3 对话上下文：AI 记得什么、手动整理、清空 / 新开话题（工作台会话 + AI 问数会话）\n"
             "    Route::get('/sessions/{session}/conversation', [ConversationController::class, 'studio'])->whereNumber('session');\n"
             "    Route::post('/sessions/{session}/conversation/compress', [ConversationController::class, 'studioCompress'])->whereNumber('session');\n"
             "    Route::post('/sessions/{session}/conversation/clear', [ConversationController::class, 'studioClear'])->whereNumber('session');\n"
             "    Route::get('/insight/sessions/{session}/conversation', [ConversationController::class, 'insight'])->whereNumber('session');\n"
             "    Route::post('/insight/sessions/{session}/conversation/compress', [ConversationController::class, 'insightCompress'])->whereNumber('session');\n"
             "    Route::post('/insight/sessions/{session}/conversation/clear', [ConversationController::class, 'insightClear'])->whereNumber('session');\n", 'ai_context')
    return s
edit('routes/ai_context.php', ctx_routes)

def guide_routes(s):
    s = once(s, "use App\\Domain\\Guide\\Http\\GuideConfigController as Config;\n",
             "use App\\Domain\\Guide\\Http\\GuideConfigController as Config;\nuse App\\Domain\\Guide\\Http\\GuideConversationController as Conversation;\n", 'guide')
    s = once(s, "    Route::get('/images/{name}', [Chat::class, 'image'])->where('name', '[a-z0-9][a-z0-9._-]{0,118}');\n",
             "    Route::get('/images/{name}', [Chat::class, 'image'])->where('name', '[a-z0-9][a-z0-9._-]{0,118}');\n\n"
             "    // R3 对话上下文：AI 记得什么、手动整理、清空 / 新开话题\n"
             "    Route::get('/sessions/{session}/conversation', [Conversation::class, 'show'])->whereNumber('session');\n"
             "    Route::post('/sessions/{session}/conversation/compress', [Conversation::class, 'compress'])->whereNumber('session');\n"
             "    Route::post('/sessions/{session}/conversation/clear', [Conversation::class, 'clear'])->whereNumber('session');\n", 'guide')
    return s
edit('routes/guide.php', guide_routes)
