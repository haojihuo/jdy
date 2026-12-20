<?php

namespace Tests\Unit;

use App\Domain\Org\OrgDeptService;
use App\Domain\Org\OrgMemberConflictException;
use App\Domain\Org\OrgMemberImportExportService;
use App\Domain\Org\OrgMemberService;
use App\Domain\Org\UsersServiceClient;
use App\Models\Tenant\IamUser;
use PHPUnit\Framework\TestCase;

class OrgMemberImportBatchLimitTest extends TestCase
{
    public function test_301_rows_are_rejected_before_any_remote_or_write(): void
    {
        $service = $this->service($this->membersNever(), $this->deptsNever(), $this->usersNever());

        $this->expectException(OrgMemberConflictException::class);
        $this->expectExceptionMessage(
            "\u{5BFC}\u{5165}\u{884C}\u{6570}\u{8D85}\u{51FA}\u{4E0A}\u{9650}\u{FF08}\u{6700}\u{591A}300\u{884C}\u{FF09}"
        );

        $service->importRows(1, 1, array_fill(0, 301, $this->validRow('13800138000')));
    }

    public function test_500_rows_are_rejected_before_any_remote_or_write(): void
    {
        $service = $this->service($this->membersNever(), $this->deptsNever(), $this->usersNever());

        $this->expectException(OrgMemberConflictException::class);

        $service->importRows(1, 1, array_fill(0, 500, $this->validRow('13800138000')));
    }

    public function test_300_invalid_rows_do_not_call_users_service(): void
    {
        $service = $this->service($this->membersNever(), $this->deptsNever(), $this->usersNever());
        $result = $service->importRows(1, 1, array_fill(0, 300, [
            "\u{624B}\u{673A}\u{53F7}" => '13800138000',
            "\u{90E8}\u{95E8}" => "\u{751F}\u{4EA7}\u{90E8}",
        ]));

        $this->assertSame(300, $result['total']);
        $this->assertSame(0, $result['success']);
        $this->assertSame(300, $result['failed']);
        $this->assertSame("\u{59D3}\u{540D}\u{4E0D}\u{80FD}\u{4E3A}\u{7A7A}", $result['errors'][0]['message']);
    }

    public function test_new_mobile_is_provisioned_once_and_does_not_use_single_create(): void
    {
        $members = $this->createMock(OrgMemberService::class);
        $depts = $this->createMock(OrgDeptService::class);
        $users = $this->createMock(UsersServiceClient::class);

        $depts->expects($this->once())
            ->method('resolveImportDepartmentId')
            ->with(18, "\u{751F}\u{4EA7}\u{90E8}")
            ->willReturn(7);
        $users->expects($this->once())
            ->method('lookupByMobiles')
            ->with(['13800138000'], 18)
            ->willReturn([]);
        $users->expects($this->once())
            ->method('provisionByMobiles')
            ->willReturn([
                '13800138000' => [
                    'ok' => true,
                    'profile' => $this->profile(5, '13800138000'),
                    'message' => null,
                ],
            ]);
        $users->expects($this->never())->method('ensureCompanyMemberships');
        $members->expects($this->never())->method('create');
        $members->expects($this->never())->method('prepareMemberWrite');
        $members->expects($this->never())->method('persistImportedMember');
        $members->expects($this->once())
            ->method('screenImportRows')
            ->willReturnCallback(fn (int $companyId, array $rows): array => ['accepted' => $rows, 'errors' => []]);
        $members->expects($this->once())
            ->method('persistImportedMembers')
            ->with(18, 9, $this->callback(function (array $rows): bool {
                if (count($rows) !== 1) {
                    return false;
                }
                $payload = $rows[0]['payload'];

                return $rows[0]['user_id'] === 5
                    && $payload['mobile'] === '13800138000'
                    && $payload['display_name'] === "\u{5F20}\u{4E09}"
                    && $payload['dept_id'] === 7
                    && $payload['permission_level'] === IamUser::PERMISSION_EMPLOYEE
                    && $payload['is_dept_head'] === false;
            }))
            ->willReturn(['saved' => 1, 'errors' => []]);

        $service = $this->service($members, $depts, $users);
        $result = $service->importRows(18, 9, [$this->validRow('13800138000')]);

        $this->assertSame(1, $result['success']);
        $this->assertSame(0, $result['failed']);
    }

    public function test_existing_member_is_not_provisioned_or_ensured(): void
    {
        $members = $this->createMock(OrgMemberService::class);
        $depts = $this->createMock(OrgDeptService::class);
        $users = $this->createMock(UsersServiceClient::class);

        $depts->method('resolveImportDepartmentId')->willReturn(7);
        $users->expects($this->once())
            ->method('lookupByMobiles')
            ->willReturn([
                '13800138000' => $this->profile(9, '13800138000'),
            ]);
        $users->expects($this->never())->method('provisionByMobiles');
        $users->expects($this->never())->method('ensureCompanyMemberships');
        $members->expects($this->never())->method('create');
        $members->expects($this->never())->method('prepareMemberWrite');
        $members->expects($this->never())->method('persistImportedMember');
        $members->expects($this->never())->method('persistImportedMembers');
        $members->expects($this->once())
            ->method('screenImportRows')
            ->willReturn([
                'accepted' => [],
                'errors' => [[
                    'row' => 1,
                    'mobile' => '13800138000',
                    'message' => "\u{8BE5}\u{7528}\u{6237}\u{5DF2}\u{662F}\u{672C}\u{4F01}\u{4E1A}\u{6210}\u{5458}",
                ]],
            ]);

        $service = $this->service($members, $depts, $users);
        $result = $service->importRows(18, 9, [$this->validRow('13800138000')]);

        $this->assertSame(0, $result['success']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame("\u{8BE5}\u{7528}\u{6237}\u{5DF2}\u{662F}\u{672C}\u{4F01}\u{4E1A}\u{6210}\u{5458}", $result['errors'][0]['message']);
    }

    public function test_many_rows_share_one_lookup_provision_and_ensure(): void
    {
        $members = $this->createMock(OrgMemberService::class);
        $depts = $this->createMock(OrgDeptService::class);
        $users = $this->createMock(UsersServiceClient::class);

        $depts->expects($this->once())->method('resolveImportDepartmentId')->willReturn(7);
        $users->expects($this->once())
            ->method('lookupByMobiles')
            ->with(['13800138001', '13800138002'], 18)
            ->willReturn([
                '13800138002' => $this->profile(9, '13800138002'),
            ]);
        $users->expects($this->once())
            ->method('provisionByMobiles')
            ->with(18, $this->callback(function (array $items): bool {
                return count($items) === 1 && $items[0]['mobile'] === '13800138001';
            }), 4)
            ->willReturn([
                '13800138001' => [
                    'ok' => true,
                    'profile' => $this->profile(5, '13800138001'),
                    'message' => null,
                ],
            ]);
        $users->expects($this->once())
            ->method('ensureCompanyMemberships')
            ->with(18, $this->callback(function (array $items): bool {
                return count($items) === 1 && $items[0]['user_id'] === 9;
            }))
            ->willReturn([
                9 => ['ok' => true, 'message' => null],
            ]);
        $members->expects($this->never())->method('create');
        $members->expects($this->never())->method('prepareMemberWrite');
        $members->expects($this->never())->method('persistImportedMember');
        $members->expects($this->once())
            ->method('screenImportRows')
            ->with(18, $this->callback(fn (array $rows): bool => count($rows) === 2))
            ->willReturnCallback(fn (int $companyId, array $rows): array => ['accepted' => $rows, 'errors' => []]);
        $members->expects($this->once())
            ->method('persistImportedMembers')
            ->with(18, 4, $this->callback(fn (array $rows): bool => count($rows) === 2))
            ->willReturn(['saved' => 2, 'errors' => []]);

        $rows = [
            $this->validRow('13800138001'),
            $this->validRow('13800138002'),
            $this->validRow('13800138001'),
        ];
        $service = $this->service($members, $depts, $users);
        $result = $service->importRows(18, 4, $rows);

        $this->assertSame(3, $result['total']);
        $this->assertSame(2, $result['success']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(3, $result['errors'][0]['row']);
        $this->assertSame("\u{8BE5}\u{7528}\u{6237}\u{5DF2}\u{662F}\u{672C}\u{4F01}\u{4E1A}\u{6210}\u{5458}", $result['errors'][0]['message']);
    }

    private function service(
        OrgMemberService $members,
        OrgDeptService $depts,
        UsersServiceClient $users
    ): OrgMemberImportExportService {
        return new OrgMemberImportExportService($members, $depts, $users);
    }

    private function membersNever(): OrgMemberService
    {
        $members = $this->createMock(OrgMemberService::class);
        $members->expects($this->never())->method('create');
        $members->expects($this->never())->method('prepareMemberWrite');
        $members->expects($this->never())->method('persistImportedMember');
        $members->expects($this->never())->method('screenImportRows');
        $members->expects($this->never())->method('persistImportedMembers');

        return $members;
    }

    private function deptsNever(): OrgDeptService
    {
        $depts = $this->createMock(OrgDeptService::class);
        $depts->expects($this->never())->method('resolveImportDepartmentId');

        return $depts;
    }

    private function usersNever(): UsersServiceClient
    {
        $users = $this->createMock(UsersServiceClient::class);
        $users->expects($this->never())->method('lookupByMobiles');
        $users->expects($this->never())->method('provisionByMobiles');
        $users->expects($this->never())->method('ensureCompanyMemberships');

        return $users;
    }

    /**
     * @return array{id: int, mobile: string, wechat_bound: bool, member_status: null}
     */
    private function profile(int $id, string $mobile): array
    {
        return [
            'id' => $id,
            'mobile' => $mobile,
            'wechat_bound' => false,
            'member_status' => null,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function validRow(string $mobile): array
    {
        return [
            "\u{59D3}\u{540D}" => "\u{5F20}\u{4E09}",
            "\u{624B}\u{673A}\u{53F7}" => $mobile,
            "\u{90E8}\u{95E8}" => "\u{751F}\u{4EA7}\u{90E8}",
            "\u{89D2}\u{8272}\u{6743}\u{9650}" => "\u{5458}\u{5DE5}",
        ];
    }
}
