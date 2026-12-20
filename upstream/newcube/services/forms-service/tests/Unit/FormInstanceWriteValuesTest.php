<?php

namespace Tests\Unit;

use App\Domain\Forms\FormInstanceService;
use App\Domain\Forms\FormNumberValueNormalizer;
use App\Domain\Forms\FormReadonlyValueGuard;
use App\Domain\Forms\FormSerialNumberGenerator;
use App\Domain\Forms\FormSubmittedValueChecker;
use App\Domain\Forms\FormUploadValueSanitizer;
use App\Domain\Forms\MessagePush\FormMessagePushService;
use App\Domain\Forms\WorkflowRuntimeClient;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use PHPUnit\Framework\TestCase;

/**
 * 表单实例写入前的统一预处理：只读剔除 + 数字字段转数值。
 */
class FormInstanceWriteValuesTest extends TestCase
{
    private const SCHEMA = [
        ['id' => 'f1', 'code' => 'qty', 'type' => 'number'],
        ['id' => 'f2', 'code' => 'locked', 'type' => 'number', 'readonly' => true],
        ['id' => 'f3', 'code' => 'status', 'type' => 'number', 'readonly' => true,
            'specialSettings' => ['defaultMode' => 'custom', 'defaultValue' => '10']],
        ['id' => 'sf1', 'code' => 'lines', 'type' => 'subform'],
        ['id' => 'c1', 'code' => 'price', 'type' => 'number', 'parentId' => 'sf1'],
    ];

    public function test_create_strips_readonly_and_converts_numbers(): void
    {
        [$root, $subforms] = $this->prepare(['qty' => '12.5', 'locked' => '9', 'status' => '10'], ['sf1' => [['price' => '3']]], 'create');

        $this->assertSame(['qty' => 12.5, 'status' => 10], $root);
        $this->assertSame(['sf1' => [['price' => 3]]], $subforms);
    }

    public function test_update_strips_every_readonly_field_and_converts_numbers(): void
    {
        [$root] = $this->prepare(['qty' => '7', 'locked' => '9', 'status' => '10'], null, 'update');

        $this->assertSame(['qty' => 7], $root);
    }

    public function test_none_keeps_readonly_fields_but_still_converts_numbers(): void
    {
        [$root, $subforms] = $this->prepare(['qty' => '7', 'locked' => '9'], ['sf1' => [['price' => '0.5']]], 'none');

        $this->assertSame(['qty' => 7, 'locked' => 9], $root);
        $this->assertSame(['sf1' => [['price' => 0.5]]], $subforms);
    }

    public function test_prepare_rejects_overlong_text_and_non_numeric_numbers_before_write(): void
    {
        $schema = [
            ['id' => 'field_1', 'code' => 'name', 'type' => 'input_text', 'label' => '客户名称', 'specialSettings' => ['maxLength' => 50]],
            ['id' => 'field_2', 'code' => 'amount', 'type' => 'number', 'label' => '合同金额'],
        ];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('客户名称');
        $this->prepare(['field_1' => str_repeat('A', 51), 'field_2' => 100], null, 'update', $schema);
    }

    public function test_prepare_rejects_unparseable_number_but_keeps_long_numeric_text(): void
    {
        $schema = [
            ['id' => 'field_2', 'code' => 'amount', 'type' => 'number', 'label' => '合同金额'],
        ];

        try {
            $this->prepare(['field_2' => 'QA-C-not-a-number'], null, 'update', $schema);
            $this->fail('非数字文本应当被拒绝');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('合同金额', $e->getMessage());
        }

        [$root] = $this->prepare(['field_2' => '1234567890123456'], null, 'update', $schema);
        $this->assertSame(['field_2' => '1234567890123456'], $root);
    }

    /**
     * 新增写入方法时必须走统一预处理，否则数字字段会以字符串落库。
     */
    public function test_every_public_method_writing_form_values_uses_the_shared_preprocessing(): void
    {
        $class = new \ReflectionClass(FormInstanceService::class);
        $lines = file((string) $class->getFileName());
        $this->assertNotFalse($lines);

        $checked = [];
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== FormInstanceService::class) {
                continue;
            }
            $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
            $writes = preg_match('/insertDocument\(|updateById\(|replaceSubformValuesForInstance\(/', $body) === 1;
            $carriesValues = preg_match("/'root_values'|'values' =>|replaceSubformValuesForInstance\\(/", $body) === 1;
            if (! $writes || ! $carriesValues) {
                continue;
            }
            $checked[] = $method->getName();
            $this->assertMatchesRegularExpression(
                '/prepareWriteValues\(|prepareSubformLineValues\(/',
                $body,
                $method->getName().' 写入表单值前未经过 prepareWriteValues / prepareSubformLineValues'
            );
        }

        $this->assertEqualsCanonicalizing(['store', 'updateInstance', 'addSubformLine', 'updateSubformLine'], $checked);
    }

    /**
     * @param  array<string, mixed>|null  $root
     * @param  array<string|int, mixed>|null  $subforms
     * @param  array<int, array<string, mixed>>|null  $schema
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null}
     */
    private function prepare(?array $root, ?array $subforms, string $mode, ?array $schema = null): array
    {
        $service = new FormInstanceService(
            $this->createMock(TenantConnectionManager::class),
            $this->createMock(TenantMongoWriter::class),
            $this->createMock(AppObjectNames::class),
            $this->createMock(FormSerialNumberGenerator::class),
            $this->createMock(WorkflowRuntimeClient::class),
            $this->createMock(FormMessagePushService::class),
            $this->createMock(FormUploadValueSanitizer::class),
            new FormReadonlyValueGuard,
            new FormNumberValueNormalizer,
            new FormSubmittedValueChecker,
        );

        $method = new \ReflectionMethod($service, 'prepareWriteValues');

        return $method->invoke($service, $schema ?? self::SCHEMA, $root, $subforms, $mode);
    }
}
