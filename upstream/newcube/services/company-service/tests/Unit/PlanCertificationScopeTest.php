<?php

namespace Tests\Unit;

use App\Domain\Companies\PlanCertificationScope;
use App\Domain\CompanyCert\CompanyCertStatusResolver;
use PHPUnit\Framework\TestCase;

class PlanCertificationScopeTest extends TestCase
{
    public function test_unlimited_and_empty_scope_allow_every_status(): void
    {
        foreach ([null, '', "\u{4e0d}\u{9650}"] as $scope) {
            $this->assertNull(PlanCertificationScope::rejectionMessage(
                $scope,
                CompanyCertStatusResolver::CERT_UNCERTIFIED,
            ));
        }
    }

    public function test_certified_scope_allows_only_certified_companies(): void
    {
        $scope = "\u{5df2}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}";

        $this->assertNull(PlanCertificationScope::rejectionMessage(
            $scope,
            CompanyCertStatusResolver::CERT_CERTIFIED,
        ));

        foreach ([
            CompanyCertStatusResolver::CERT_UNCERTIFIED,
            CompanyCertStatusResolver::CERT_PENDING,
            CompanyCertStatusResolver::CERT_CHANGE_PENDING,
            CompanyCertStatusResolver::CERT_REJECTED,
        ] as $status) {
            $this->assertSame(
                "\u{8be5}\u{5957}\u{9910}\u{4ec5}\u{9002}\u{7528}\u{4e8e}\u{5df2}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}",
                PlanCertificationScope::rejectionMessage($scope, $status),
            );
        }
    }

    public function test_uncertified_scope_allows_only_uncertified_companies(): void
    {
        $scope = "\u{672a}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}";

        $this->assertNull(PlanCertificationScope::rejectionMessage(
            $scope,
            CompanyCertStatusResolver::CERT_UNCERTIFIED,
        ));
        $this->assertSame(
            "\u{8be5}\u{5957}\u{9910}\u{4ec5}\u{9002}\u{7528}\u{4e8e}\u{672a}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}",
            PlanCertificationScope::rejectionMessage($scope, CompanyCertStatusResolver::CERT_CERTIFIED),
        );
    }
}
