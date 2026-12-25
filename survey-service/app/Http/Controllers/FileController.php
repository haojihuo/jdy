<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsSurveys;
use App\Models\Survey;
use App\Models\SurveyFile;
use App\Survey\Io\FileLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class FileController extends Controller
{
    use FindsSurveys;

    /** 管理端下载答卷附件（鉴权：本企业 + 能管理该问卷） */
    public function download(Request $request, string $fileId): StreamedResponse
    {
        $file = SurveyFile::query()->where('file_id', $fileId)->where('company_id', $this->companyId($request))->first();
        if ($file === null) {
            throw new NotFoundHttpException('文件不存在');
        }
        $survey = Survey::query()->where('company_id', $file->company_id)->find($file->survey_id);
        if ($survey === null || ! $this->canManage($request, $survey)) {
            throw new NotFoundHttpException('文件不存在');
        }
        // 从导出的 Excel 点进来的带有效期和签名；权限上面已经查过，这里只管过没过期
        if ($request->has('exp') || $request->has('sig')) {
            FileLink::check($file, $request->query('exp'), $request->query('sig'));
        }
        $disk = Storage::disk(config('survey.disk'));
        if (! $disk->exists($file->path)) {
            throw new NotFoundHttpException('文件已丢失');
        }
        // 审计 Z-159：内联预览只给位图。mime 是上传时按内容嗅探出来的，SVG 会是 image/svg+xml，
        // 同源内联返回就能执行脚本；其余类型一律按附件下载，并且不让浏览器自己猜类型
        $mime = strtolower((string) $file->mime);
        $inline = $request->boolean('inline') && in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true);

        return $disk->response($file->path, $file->name, [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ], $inline ? 'inline' : 'attachment');
    }
}
