<?php

declare(strict_types=1);

namespace Newcube\Nacos\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

final class ApiError
{
    /**
     * @param  array<string, mixed>  $replace
     */
    public static function field(string $code, string $field, string $langKey, array $replace = []): never
    {
        throw BusinessValidationException::field($code, $field, $langKey, $replace);
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    public static function json(string $code, string $langKey, int $status = 400, array $replace = []): JsonResponse
    {
        return response()->json([
            'code' => $code,
            'message' => __($langKey, $replace),
        ], $status);
    }

    public static function validationResponse(ValidationException $e): JsonResponse
    {
        $code = $e instanceof BusinessValidationException
            ? $e->errorCode
            : 'VALIDATION_FAILED';

        return response()->json([
            'code' => $code,
            'message' => __('api.invalid_data'),
            'errors' => $e->errors(),
        ], $e->status);
    }
}
