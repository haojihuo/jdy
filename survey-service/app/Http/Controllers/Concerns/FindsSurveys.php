<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Survey;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

trait FindsSurveys
{
    protected function companyId(Request $request): int
    {
        return (int) $request->attributes->get('company_id', 0);
    }

    protected function userId(Request $request): int
    {
        return (int) $request->attributes->get('user_id', 0);
    }

    protected function isAdmin(Request $request): bool
    {
        return (bool) $request->attributes->get('is_admin', false);
    }

    protected function canManage(Request $request, Survey $survey): bool
    {
        return $this->isAdmin($request) || $survey->owner_id === $this->userId($request);
    }

    /** 本企业的问卷，且我有权管理（管理员全部 / 成员只能自己建的） */
    protected function findManageable(Request $request, int $id): Survey
    {
        $survey = Survey::query()->where('company_id', $this->companyId($request))->find($id);
        if ($survey === null) {
            throw new NotFoundHttpException('问卷不存在');
        }
        if (! $this->canManage($request, $survey)) {
            throw new HttpException(403, '只能管理自己创建的问卷');
        }

        return $survey;
    }

    /** 在事务里拿行锁重新读一遍：前面读到的可能已经被别人改了 */
    protected function lockSurvey(Survey $survey): Survey
    {
        return Survey::query()->where('company_id', $survey->company_id)->lockForUpdate()->find($survey->id)
            ?? throw new NotFoundHttpException('问卷不存在');
    }
}
