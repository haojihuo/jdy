<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyFollowUpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Platform customer follow-up APIs (portrait + follower snapshots).
 */
class PlatformCustomerFollowUpController extends Controller
{
    public function __construct(
        private readonly CompanyFollowUpService $followUps,
    ) {}

    /**
     * GET /api/v1/platform/customers/{companyId}/follow-up
     */
    public function show(int $companyId): JsonResponse
    {
        try {
            return response()->json($this->followUps->get($companyId));
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
            $status = str_contains($message, 'not found') ? 404 : 422;

            return response()->json(['message' => $message], $status);
        }
    }

    /**
     * PUT /api/v1/platform/customers/{companyId}/follow-up
     */
    public function update(int $companyId, Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_portrait' => 'sometimes|nullable|string|max:2000',
            'followers' => 'sometimes|nullable|array|max:100',
            'followers.*.id' => 'required_with:followers|string|max:64',
            'followers.*.name' => 'required_with:followers|string|max:64',
            'updated_by_user_id' => 'sometimes|nullable|integer|min:1',
        ], [
            'followers.max' => "\u{8ddf}\u{8fdb}\u{4eba}\u{6700}\u{591a}\u{9009}\u{62e9} 100 \u{4eba}",
        ]);

        try {
            $result = $this->followUps->save($companyId, $data);
        } catch (InvalidArgumentException $e) {
            $message = $e->getMessage();
            $status = str_contains($message, 'not found') ? 404 : 422;

            return response()->json(['message' => $message], $status);
        }

        return response()->json($result);
    }
}
