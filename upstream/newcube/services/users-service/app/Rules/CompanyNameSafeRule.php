<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Reject unsafe company names. Do not sanitize and continue.
 */
class CompanyNameSafeRule implements ValidationRule
{
    public const MESSAGE = "\u{4f01}\u{4e1a}\u{540d}\u{79f0}\u{683c}\u{5f0f}\u{4e0d}\u{6b63}\u{786e}\u{ff0c}\u{8bf7}\u{8f93}\u{5165}\u{5408}\u{6cd5}\u{7684}\u{4f01}\u{4e1a}\u{540d}\u{79f0}";

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        foreach ($this->candidates($value) as $candidate) {
            if ($this->isUnsafe($candidate)) {
                $fail(self::MESSAGE);

                return;
            }
        }
    }

    /**
     * Original text, up to 3 HTML-entity decodes, and one URL decode of each form.
     *
     * @return list<string>
     */
    private function candidates(string $value): array
    {
        $seeds = [$value];
        $urlDecoded = rawurldecode($value);
        if ($urlDecoded !== $value) {
            $seeds[] = $urlDecoded;
        }

        $candidates = [];
        foreach ($seeds as $seed) {
            $current = $seed;
            $candidates[] = $current;
            for ($i = 0; $i < 3; $i++) {
                $decoded = html_entity_decode($current, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($decoded === $current) {
                    break;
                }
                $candidates[] = $decoded;
                $current = $decoded;
            }
        }

        $unique = [];
        foreach ($candidates as $candidate) {
            if (! in_array($candidate, $unique, true)) {
                $unique[] = $candidate;
            }
        }

        return $unique;
    }

    private function isUnsafe(string $value): bool
    {
        if ($this->matches('/[\p{Cc}\p{Cf}]/u', $value)) {
            return true;
        }

        if ($this->matches('/<\s*\/?\s*script\b/iu', $value)) {
            return true;
        }

        if ($this->matches('/<\s*\/?\s*[a-zA-Z!][^>]*>/u', $value)) {
            return true;
        }

        if ($this->matches('/javascript\s*:/iu', $value)) {
            return true;
        }

        if ($this->matches('/data\s*:\s*text\/html/iu', $value)) {
            return true;
        }

        return $this->matches('/\bon[a-z]+\s*=/iu', $value);
    }

    private function matches(string $pattern, string $value): bool
    {
        $result = preg_match($pattern, $value);

        return $result === false || $result === 1;
    }
}
