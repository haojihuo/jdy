#!/usr/bin/env python3
"""R3 复测 L5：删会话时一起删对话记忆。用法 patch_r3b_delete.py <ai-service 根>"""
import sys
root = sys.argv[1].rstrip('/')
C = '\\App\\Domain\\Context\\Conversation\\ConversationContext'
def edit(rel, a, b):
    p = f'{root}/{rel}'; s = open(p, encoding='utf-8').read()
    if s.count(a) != 1: sys.exit(f'{rel}: expected 1 got {s.count(a)}')
    open(p, 'w', encoding='utf-8').write(s.replace(a, b)); print('patched', rel)
edit('app/Http/Controllers/SessionController.php', """        $model->delete();
        // 绑定了 AI 鼠标搭建的会话""", f"""        $model->delete();
        {C}::forget({C}::KIND_STUDIO, (int) $model->company_id, (int) $model->id);
        // 绑定了 AI 鼠标搭建的会话""")
edit('app/Insight/InsightService.php', """        $session->turns()->delete();
        $session->delete();""", f"""        $session->turns()->delete();
        $session->delete();
        {C}::forget({C}::KIND_INSIGHT, (int) $session->company_id, (int) $session->id);""")
edit('app/Domain/Guide/Http/GuideChatController.php', """            GuideTurn::query()->where('session_id', $s->id)->delete();
            $s->delete();""", f"""            GuideTurn::query()->where('session_id', $s->id)->delete();
            $s->delete();
            {C}::forget({C}::KIND_GUIDE, (int) $s->company_id, (int) $s->id);""")
