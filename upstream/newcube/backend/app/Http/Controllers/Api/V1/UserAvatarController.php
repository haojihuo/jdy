<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class UserAvatarController extends Controller
{
    use ForwardsServiceAuthorization;

    /**
     * POST /api/v1/user/avatar
     *
     * 1. oss-service: upload file -> file_id + access_url
     * 2. company-service: PATCH iam_user.avatar_file_id
     * 3. return { file_id, url }
     */
    public function store(Request $request): JsonResponse
    {
        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json(['message' => "\u{7f3a}\u{5c11}\u{767b}\u{5f55}\u{4fe1}\u{606f}"], 401);
        }

        $request->validate([
            'file' => 'required|file|mimes:jpeg,jpg,png|max:5120',
        ]);

        $file = $request->file('file');

        $ossResponse = Http::timeout(30)
            ->attach('file', file_get_contents($file->getRealPath()), $file->getClientOriginalName())
            ->post(config('atomic.oss_url').'/api/v1/oss/files', [
                'enterprise_id' => $context['company_id'],
                'operator_id' => $context['user_id'],
                'biz_domain' => 'user-avatar',
                'visibility' => 'public',
            ]);

        if (! $ossResponse->successful()) {
            return response()->json([
                'message' => "\u{6587}\u{4ef6}\u{4e0a}\u{4f20}\u{5931}\u{8d25}",
            ], $ossResponse->status() >= 400 ? $ossResponse->status() : 500);
        }

        $ossData = $ossResponse->json();
        $fileId = $ossData['id'] ?? null;
        if ($fileId === null) {
            return response()->json(['message' => "\u{6587}\u{4ef6}\u{670d}\u{52a1}\u{672a}\u{8fd4}\u{56de}\u{6587}\u{4ef6}\u{7f16}\u{53f7}"], 500);
        }

        $companyResponse = Http::timeout(15)
            ->acceptJson()
            ->withHeaders([
                'X-Company-Id' => (string) $context['company_id'],
            ])
            ->patch(config('atomic.company_url').'/api/v1/internal/org/avatar', [
                'user_id' => $context['user_id'],
                'avatar_file_id' => (int) $fileId,
            ]);

        if (! $companyResponse->successful()) {
            return response()->json([
                'message' => "\u{5934}\u{50cf}\u{5173}\u{8054}\u{5931}\u{8d25}",
            ], $companyResponse->status() >= 400 ? $companyResponse->status() : 500);
        }

        $accessUrl = $ossData['access_url'] ?? null;
        if ($accessUrl === null) {
            $detailResponse = Http::timeout(15)
                ->acceptJson()
                ->get(config('atomic.oss_url').'/api/v1/oss/files/'.$fileId);

            if ($detailResponse->successful()) {
                $accessUrl = $detailResponse->json('access_url');
            }
        }

        return response()->json([
            'data' => [
                'file_id' => (int) $fileId,
                'url' => $accessUrl,
            ],
        ]);
    }
}
