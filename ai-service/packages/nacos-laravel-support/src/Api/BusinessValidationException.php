<?php

declare(strict_types=1);

namespace Newcube\Nacos\Api;

use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class BusinessValidationException extends ValidationException
{
    public function __construct(
        Validator $validator,
        public readonly string $errorCode = 'VALIDATION_FAILED',
        $response = null,
        string $errorBag = 'default',
    ) {
        parent::__construct($validator, $response, $errorBag);
    }

    /**
     * @param  array<string, list<string>>  $messages
     */
    public static function withCode(string $code, array $messages): self
    {
        $inner = ValidationException::withMessages($messages);

        $e = new self($inner->validator, $code, $inner->response, $inner->errorBag);
        $e->status = $inner->status;

        return $e;
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    public static function field(string $code, string $field, string $langKey, array $replace = []): self
    {
        return self::withCode($code, [
            $field => [__($langKey, $replace)],
        ]);
    }
}
