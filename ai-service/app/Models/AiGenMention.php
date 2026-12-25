<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 一个工作台会话里艾特过的一位同事（见迁移 create_ai_gen_mentions_tables） */
class AiGenMention extends Model
{
    protected $table = 'ai_gen_mentions';

    protected $fillable = ['company_id', 'session_id', 'token', 'user_id', 'iam_user_id', 'name', 'label', 'aliases'];

    protected $casts = ['company_id' => 'integer', 'session_id' => 'integer', 'user_id' => 'integer', 'iam_user_id' => 'integer', 'aliases' => 'array'];

    /** @return list<string> 话里可能出现的全部写法 */
    public function spellings(): array
    {
        return array_values(array_unique([$this->label, ...array_filter((array) $this->aliases, 'is_string')]));
    }

    /** 审批流设计器认的成员格式（approval-flow-designer 的 MemberRef），一个键都不能少 */
    public function memberRef(): array
    {
        return ['id' => (string) $this->user_id, 'name' => $this->name, 'user_id' => $this->user_id, 'iam_user_id' => $this->iam_user_id];
    }
}
