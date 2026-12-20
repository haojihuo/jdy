<?php

namespace Tests\Unit;

use App\Domain\Forms\FormUploadValueSanitizer;
use PHPUnit\Framework\TestCase;

class FormUploadValueSanitizerTest extends TestCase
{
    private FormUploadValueSanitizer $sanitizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sanitizer = new FormUploadValueSanitizer;
    }

    public function test_strips_uploading_items_and_keeps_finished_ones(): void
    {
        $done = ['uid' => 'u1', 'id' => 9, 'url' => 'https://x/a.zip', 'status' => 'success'];
        $uploading = ['uid' => 'u2', 'name' => 'b.zip', 'status' => 'uploading'];

        $result = $this->sanitizer->stripUploadingFiles([
            'attachment' => [$uploading, $done],
            'images' => [$uploading],
        ]);

        $this->assertSame([$done], $result['attachment']);
        $this->assertSame([], $result['images']);
    }

    public function test_leaves_other_values_untouched(): void
    {
        $values = [
            'text' => 'abc',
            'members' => [['id' => 1, 'name' => '张三']],
            'tags' => ['a', 'b'],
            'meta' => ['status' => 'uploading'],
            'legacy_file' => [['name' => 'old.zip', 'url' => 'https://x/old.zip']],
        ];

        $this->assertSame($values, $this->sanitizer->stripUploadingFiles($values));
    }

    public function test_strips_uploading_items_inside_subform_rows(): void
    {
        $uploading = ['uid' => 'u2', 'status' => 'uploading'];
        $done = ['uid' => 'u1', 'id' => 9, 'status' => 'success'];

        $result = $this->sanitizer->stripUploadingFilesInSubforms([
            'sf_1' => [
                ['proof' => [$done, $uploading], 'qty' => 2],
                ['proof' => [$uploading]],
            ],
            'sf_bad' => 'not-rows',
        ]);

        $this->assertSame([$done], $result['sf_1'][0]['proof']);
        $this->assertSame(2, $result['sf_1'][0]['qty']);
        $this->assertSame([], $result['sf_1'][1]['proof']);
        $this->assertSame('not-rows', $result['sf_bad']);
    }
}
