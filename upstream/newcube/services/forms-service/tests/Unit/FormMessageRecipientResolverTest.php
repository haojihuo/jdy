<?php

namespace Tests\Unit;

use App\Domain\Forms\MessagePush\CompanyMemberClient;
use App\Domain\Forms\MessagePush\FormMessageFieldHelper;
use App\Domain\Forms\MessagePush\FormMessageRecipientResolver;
use PHPUnit\Framework\TestCase;

class FormMessageRecipientResolverTest extends TestCase
{
    private FormMessageRecipientResolver $resolver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolver = new FormMessageRecipientResolver(
            new FormMessageFieldHelper,
            $this->createStub(CompanyMemberClient::class)
        );
    }

    public function test_parse_plain_and_structured_sendmanids(): void
    {
        $plain = $this->resolver->parseStructuredSendmanids('11,22,33');
        $this->assertSame(['11', '22', '33'], $plain['memberIds']);

        $structured = $this->resolver->parseStructuredSendmanids('m:11,22;d:7,8;f:fld_owner,fld_cc');
        $this->assertSame(['11', '22'], $structured['memberIds']);
        $this->assertSame(['7', '8'], $structured['deptIds']);
        $this->assertSame(['fld_owner', 'fld_cc'], $structured['fieldKeys']);
    }

    public function test_extract_form_member_ids_from_object_and_list(): void
    {
        $ids = $this->resolver->extractFormMemberIds(
            [
                'fld_owner' => ['user_id' => 9, 'name' => '王五', 'account' => 'ww'],
                'fld_cc' => [['id' => 10], ['user_id' => 11, 'username' => 'ls']],
            ],
            ['fld_owner', 'fld_cc']
        );
        // 同一成员对象不得再把 account/username 拆成第二个 adminid
        $this->assertSame(['9', '10', '11'], $ids);
    }

    public function test_extract_form_member_prefers_user_id_over_account(): void
    {
        $ids = $this->resolver->extractFormMemberIds(
            [
                'fld_teacher' => [
                    'user_id' => 216,
                    'id' => 'sy',
                    'name' => 'sy',
                    'account' => 'sy',
                ],
            ],
            ['fld_teacher']
        );
        $this->assertSame(['216'], $ids);
    }

    public function test_form_member_field_keys_ignore_enum_sendman(): void
    {
        $keys = $this->resolver->formMemberFieldKeys([
            'sendman' => 'all_staff',
            'sendmanids' => 'f:fld_owner',
        ]);
        $this->assertSame(['fld_owner'], $keys);
    }

    public function test_sanitize_admin_ids_drops_invalid(): void
    {
        $this->assertSame(
            ['12', 'ab_1'],
            $this->resolver->sanitizeAdminIds(['12', 'ab_1', 'x y', '', 'm:1'])
        );
    }

    /**
     * 配置侧 m: 已是 user_id → preferPlatform；表单字段多为 iam → 必须 iam 优先。
     * 撞号时：张一凡 iam = 董梓涵 user_id，若统一 preferPlatform 会把「判卷老师=张一凡」错发给董梓涵。
     */
    public function test_resolve_form_field_ids_use_iam_first_remap(): void
    {
        $members = $this->createMock(CompanyMemberClient::class);
        $members->expects($this->exactly(2))
            ->method('remapIdsToPlatformUserIds')
            ->willReturnCallback(function (array $ids, int $companyId, string $auth, bool $preferPlatform = true) {
                $this->assertSame(12, $companyId);
                $this->assertSame('Bearer x', $auth);
                if ($preferPlatform) {
                    // 配置指定人：已是 user_id，原样
                    $this->assertSame(['99'], $ids);

                    return ['99'];
                }
                // 表单字段：iam「100」撞上别人的 user_id，须换成张一凡真实 user_id 216
                $this->assertSame(['100'], $ids);

                return ['216'];
            });

        $resolver = new FormMessageRecipientResolver(new FormMessageFieldHelper, $members);
        $ids = $resolver->resolve(
            [
                'sendmantype' => 'form',
                'sendmanids' => 'm:99;f:fld_teacher',
            ],
            [
                'fld_teacher' => ['id' => '100', 'name' => '张一凡'],
            ],
            12,
            'Bearer x',
            []
        );
        $this->assertSame(['99', '216'], $ids);
    }

    /**
     * 对象同时带 iam id 与 user_id 时仍只按 iam 抽取，避免 216(张一凡.user_id=董梓涵.iam) 被二次映射错人。
     */
    public function test_resolve_form_field_prefers_iam_id_when_user_id_also_present(): void
    {
        $members = $this->createMock(CompanyMemberClient::class);
        $members->expects($this->exactly(2))
            ->method('remapIdsToPlatformUserIds')
            ->willReturnCallback(function (array $ids, int $companyId, string $auth, bool $preferPlatform = true) {
                if ($preferPlatform) {
                    return [];
                }
                $this->assertSame(['100'], $ids);

                return ['216'];
            });

        $resolver = new FormMessageRecipientResolver(new FormMessageFieldHelper, $members);
        $ids = $resolver->resolve(
            [
                'sendmantype' => 'form',
                'sendmanids' => 'f:fld_owner',
            ],
            [
                // id=iam(张一凡)，user_id=216 恰好等于董梓涵的 iam
                'fld_owner' => ['id' => '100', 'user_id' => '216', 'name' => '张一凡'],
            ],
            12,
            'Bearer x',
            []
        );
        $this->assertSame(['216'], $ids);
    }

    public function test_rewrite_member_fields_for_scenario_b_uses_iam_first_map(): void
    {
        $members = $this->createMock(CompanyMemberClient::class);
        $members->expects($this->once())
            ->method('remapIdsToPlatformUserIdsMap')
            ->with(['100'], 12, 'Bearer x', false)
            ->willReturn(['100' => '216']);

        $resolver = new FormMessageRecipientResolver(new FormMessageFieldHelper, $members);
        $fields = $resolver->rewriteMemberFieldsToPlatformUserIds(
            [
                'fld_teacher' => ['id' => '100', 'name' => '张一凡'],
                'other' => 'keep',
            ],
            ['fld_teacher'],
            12,
            'Bearer x'
        );
        $this->assertSame('216', $fields['fld_teacher']['id']);
        $this->assertSame('216', $fields['fld_teacher']['user_id']);
        $this->assertSame('keep', $fields['other']);
    }
}
