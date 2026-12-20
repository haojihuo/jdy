<?php

namespace Tests\Feature;

use App\Domain\Forms\MessagePush\CompanyMemberClient;
use App\Domain\Forms\MessagePush\CrontabMessageClient;
use App\Domain\Forms\MessagePush\FormMessageFieldHelper;
use App\Domain\Forms\MessagePush\FormMessagePushService;
use App\Domain\Forms\MessagePush\FormMessageRecipientResolver;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

class FormMessagePushFixedFilterTest extends TestCase
{
    public function test_submitter_id_mapping_does_not_fall_back_to_iam_id_when_company_service_is_unavailable(): void
    {
        $oldUrl = config('services.company.url');
        config()->set('services.company.url', '');
        try {
            $this->assertSame([], (new CompanyMemberClient)->remapIdsToPlatformUserIdsMap(
                ['1'], 2, 'Bearer token', false, false
            ));
        } finally {
            config()->set('services.company.url', $oldUrl);
        }
    }

    public function test_fixed_submitter_filter_maps_iam_id_without_changing_other_conditions(): void
    {
        $fields = $this->getMockBuilder(FormMessageFieldHelper::class)
            ->onlyMethods(['conditionsMatched'])
            ->getMock();
        $fields->expects($this->once())
            ->method('conditionsMatched')
            ->with(
                $this->callback(function (array $task): bool {
                    $conditions = $task['condition']['conditions'] ?? [];
                    $this->assertSame(['216'], $conditions[0]['memberIds']);
                    $this->assertSame('', $conditions[0]['value']);
                    $this->assertSame('2026-11-07', $conditions[1]['value']);

                    return true;
                }),
                $this->callback(fn (array $values): bool => $values['__fixed:created_by'] === 216),
                $this->isType('array')
            )
            ->willReturn(false);

        $members = $this->createMock(CompanyMemberClient::class);
        $members->expects($this->once())->method('remapIdsToPlatformUserIdsMap')
            ->with(['1'], 2, 'Bearer token', false, false)
            ->willReturn(['1' => '216']);
        $crontab = $this->createMock(CrontabMessageClient::class);
        $crontab->method('listCompanyMessages')->willReturn([[
            'id' => 39,
            'status' => '启用',
            'systemid' => '8',
            'projectid' => '2',
            'types' => 'data',
            'conditiontype' => 'condition',
            'condition' => [
                'conditions' => [
                    ['fieldKey' => '__fixed:created_by', 'operator' => 'eq', 'memberIds' => ['1'], 'value' => ''],
                    ['fieldKey' => '__fixed:updated_at', 'operator' => 'eq', 'value' => '2026-11-07'],
                ],
            ],
        ]]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info');
        Log::shouldReceive('channel')->once()->with('form_message_push')->andReturn($logger);

        $service = new FormMessagePushService(
            $fields,
            $this->createMock(FormMessageRecipientResolver::class),
            $crontab,
            $members,
            $this->createMock(TenantConnectionManager::class),
            $this->createMock(AppObjectNames::class)
        );
        $service->handleSaved([
            'company_id' => 2,
            'system_id' => 8,
            'column_id' => 2,
            'instance_id' => 'instance-1',
            'authorization' => 'Bearer token',
            'root_values' => [],
            'created_by' => 216,
            'updated_at' => '2026-11-07 15:00:00',
        ]);
    }

    public function test_unmapped_fixed_submitter_does_not_match_same_numbered_platform_user(): void
    {
        $fields = $this->getMockBuilder(FormMessageFieldHelper::class)
            ->onlyMethods(['conditionsMatched'])
            ->getMock();
        $fields->expects($this->never())->method('conditionsMatched');
        $members = $this->createMock(CompanyMemberClient::class);
        $members->method('remapIdsToPlatformUserIdsMap')->willReturn([]);
        $crontab = $this->createMock(CrontabMessageClient::class);
        $crontab->method('listCompanyMessages')->willReturn([[
            'id' => 40,
            'status' => '启用',
            'systemid' => '8',
            'projectid' => '2',
            'types' => 'data',
            'conditiontype' => 'condition',
            'condition' => ['conditions' => [
                ['fieldKey' => '__fixed:created_by', 'operator' => 'eq', 'memberIds' => ['1']],
            ]],
        ]]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('form_message_push.submitter_id_unmapped', $this->isType('array'));
        Log::shouldReceive('channel')->once()->with('form_message_push')->andReturn($logger);

        $service = new FormMessagePushService(
            $fields,
            $this->createMock(FormMessageRecipientResolver::class),
            $crontab,
            $members,
            $this->createMock(TenantConnectionManager::class),
            $this->createMock(AppObjectNames::class)
        );
        $service->handleSaved([
            'company_id' => 2,
            'system_id' => 8,
            'column_id' => 2,
            'instance_id' => 'instance-1',
            'authorization' => 'Bearer token',
            'root_values' => [],
            'created_by' => 1,
        ]);
    }

    public function test_saved_instance_metadata_reaches_filter_without_replacing_form_values(): void
    {
        $fields = $this->getMockBuilder(FormMessageFieldHelper::class)
            ->onlyMethods(['conditionsMatched'])
            ->getMock();
        $fields->expects($this->once())
            ->method('conditionsMatched')
            ->with(
                $this->isType('array'),
                $this->callback(function (array $values): bool {
                    $this->assertSame('表单原值', $values['created_at']);
                    $this->assertSame('2026-10-26 14:32:08', $values['__fixed:created_at']);
                    $this->assertSame(42, $values['__fixed:created_by']);

                    return true;
                }),
                $this->isType('array')
            )
            ->willReturn(false);

        $crontab = $this->createMock(CrontabMessageClient::class);
        $crontab->method('listCompanyMessages')->willReturn([
            ['id' => 39, 'status' => '启用', 'systemid' => '8', 'projectid' => '2', 'types' => 'data'],
        ]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info');
        Log::shouldReceive('channel')->once()->with('form_message_push')->andReturn($logger);

        $service = new FormMessagePushService(
            $fields,
            $this->createMock(FormMessageRecipientResolver::class),
            $crontab,
            $this->createMock(CompanyMemberClient::class),
            $this->createMock(TenantConnectionManager::class),
            $this->createMock(AppObjectNames::class)
        );
        $service->handleSaved([
            'company_id' => 1,
            'system_id' => 8,
            'column_id' => 2,
            'instance_id' => 'instance-1',
            'authorization' => 'Bearer token',
            'root_values' => ['created_at' => '表单原值'],
            'created_by' => 42,
            'created_at' => '2026-10-26 14:32:08',
            'updated_at' => '2026-10-26 14:32:08',
        ]);
    }
}
