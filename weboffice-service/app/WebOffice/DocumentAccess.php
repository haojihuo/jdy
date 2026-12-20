<?php

namespace App\WebOffice;

use App\Models\WebOfficeFile;
use App\Models\WebOfficeGrant;
use App\Models\WebOfficeToken;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * 在线文档谁能看、谁能改（S06-3）。
 *
 *   看：创建人、企业超管、被授权的人；
 *   改：创建人、企业超管、被授权可编辑的人；
 *   授权两种来路：创建人 / 超管分享；或者这个人拿得出同一份源文件（同一个标识、同一个内容指纹）——
 *   说明他在原来的单据那边本来就看得到，给他只读，不用创建人再点一次。
 *
 * WEBOFFICE_ACCESS_MODE：enforce（默认）按上面判；log 只记日志，沿用以前「同企业都能看能改」的行为，只在应急时用。
 */
final class DocumentAccess
{
    public function enforced(): bool
    {
        return config('weboffice.access_mode') !== 'log';
    }

    /** @return 'edit'|'view'|null */
    public function level(WebOfficeFile $file, int $userId, bool $superAdmin): ?string
    {
        if ($superAdmin || $file->creator_id === $userId) {
            return 'edit';
        }
        $grant = WebOfficeGrant::query()->where('file_id', $file->file_id)->where('user_id', $userId)->first();

        return $grant === null ? null : ($grant->can_edit ? 'edit' : 'view');
    }

    /** 列表只查自己看得到的，不先取回来再筛（否则排在前 200 条以外的会丢） */
    public function scope(Builder $query, int $userId, bool $superAdmin): Builder
    {
        return $superAdmin || ! $this->enforced() ? $query : $query->where(fn (Builder $q) => $q
            ->where('creator_id', $userId)
            ->orWhereIn('file_id', WebOfficeGrant::query()->where('user_id', $userId)->select('file_id')));
    }

    public function grant(WebOfficeFile $file, int $userId, bool $canEdit, int $by, string $basis = 'shared', string $name = ''): void
    {
        WebOfficeGrant::query()->updateOrCreate(['file_id' => $file->file_id, 'user_id' => $userId], ['can_edit' => $canEdit, 'basis' => $basis, 'granted_by' => $by] + ($name === '' ? [] : ['user_name' => mb_substr($name, 0, 60)]));
        if (! $canEdit) {
            $this->dropTokens($file, $userId); // 从可编辑改成只读时，已经发出去的编辑凭证不能继续用
        }
    }

    public function revoke(WebOfficeFile $file, int $userId): void
    {
        WebOfficeGrant::query()->where('file_id', $file->file_id)->where('user_id', $userId)->delete();
        $this->dropTokens($file, $userId);
    }

    public function forget(WebOfficeFile $file): void
    {
        WebOfficeGrant::query()->where('file_id', $file->file_id)->delete();
    }

    public function denied(WebOfficeFile $file, int $userId, string $what): void
    {
        Log::warning('weboffice.access.denied', ['company_id' => $file->company_id, 'user_id' => $userId, 'file_id' => $file->file_id, 'what' => $what, 'enforced' => $this->enforced()]);
    }

    private function dropTokens(WebOfficeFile $file, int $userId): void
    {
        WebOfficeToken::query()->where('file_id', $file->file_id)->where('user_id', $userId)->delete();
    }
}
