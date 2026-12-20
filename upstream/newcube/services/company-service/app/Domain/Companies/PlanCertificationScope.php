<?php

namespace App\Domain\Companies;

use App\Domain\CompanyCert\CompanyCertStatusResolver;

/**
 * Plan extra_json.certification_scope checked when a customer changes plan.
 */
final class PlanCertificationScope
{
    public static function rejectionMessage(?string $scope, string $certificationStatus): ?string
    {
        $scope = trim((string) $scope);
        if ($scope === '' || $scope === "\u{4e0d}\u{9650}") {
            return null;
        }

        if ($scope === "\u{5df2}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}") {
            return $certificationStatus === CompanyCertStatusResolver::CERT_CERTIFIED
                ? null
                : "\u{8be5}\u{5957}\u{9910}\u{4ec5}\u{9002}\u{7528}\u{4e8e}\u{5df2}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}";
        }

        if ($scope === "\u{672a}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}") {
            return $certificationStatus === CompanyCertStatusResolver::CERT_UNCERTIFIED
                ? null
                : "\u{8be5}\u{5957}\u{9910}\u{4ec5}\u{9002}\u{7528}\u{4e8e}\u{672a}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}";
        }

        return null;
    }
}
