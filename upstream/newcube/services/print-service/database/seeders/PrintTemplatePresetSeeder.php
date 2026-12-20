<?php

namespace Database\Seeders;

use App\Models\PrintTemplatePreset;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * 从 database/data/presets 的 12 个源 JSON 幂等导入平台预置模板。
 *
 * 所有资源先完成校验，再在一个事务中写入；任一文件异常不会留下部分数据。
 */
class PrintTemplatePresetSeeder extends Seeder
{
    private const EXPECTED_PRESET_COUNT = 12;

    public function run(): void
    {
        $presets = $this->loadPresets();

        DB::transaction(function () use ($presets): void {
            foreach ($presets as $preset) {
                PrintTemplatePreset::query()->updateOrCreate(
                    ['code' => $preset['code']],
                    [
                        'name' => $preset['name'],
                        'category' => $preset['category'],
                        'description' => $preset['description'],
                        'cover_color' => $preset['cover_color'],
                        'data' => $preset['data'],
                        'is_active' => true,
                        'sort_order' => $preset['sort_order'],
                    ]
                );
            }
        });

        $this->command?->info('print_template_presets seeded: '.count($presets));
    }

    /**
     * @return list<array{code: string, name: string, category: string, description: ?string, cover_color: string, sort_order: int, data: array<string, mixed>}>
     */
    private function loadPresets(): array
    {
        $directory = database_path('data/presets');
        $indexPath = $directory.DIRECTORY_SEPARATOR.'index.json';
        if (! is_dir($directory) || ! is_file($indexPath)) {
            throw new \RuntimeException('preset source directory or index.json is missing');
        }

        $index = $this->decodeJsonFile($indexPath);
        if (! array_is_list($index) || count($index) !== self::EXPECTED_PRESET_COUNT) {
            throw new \RuntimeException('preset index must contain exactly '.self::EXPECTED_PRESET_COUNT.' entries');
        }

        $files = [];
        $codes = [];
        $presets = [];

        foreach ($index as $position => $metadata) {
            if (! is_array($metadata)) {
                throw new \RuntimeException("preset index entry {$position} must be an object");
            }

            $file = $this->requiredString($metadata, 'file', 64);
            if (basename($file) !== $file || ! preg_match('/^preset_(?:[1-9]|1[0-2])\\.json$/', $file)) {
                throw new \RuntimeException("invalid preset file name: {$file}");
            }
            if (isset($files[$file])) {
                throw new \RuntimeException("duplicate preset file in index: {$file}");
            }
            $files[$file] = true;

            $payload = $this->decodeJsonFile($directory.DIRECTORY_SEPARATOR.$file);
            $code = $this->requiredString($payload, 'code', 64);
            if (! preg_match('/^[a-z0-9][a-z0-9_-]*$/', $code)) {
                throw new \RuntimeException("invalid preset code in {$file}: {$code}");
            }
            if (isset($codes[$code])) {
                throw new \RuntimeException("duplicate preset code: {$code}");
            }
            $codes[$code] = true;

            $this->assertMetadataMatches($metadata, $payload, $file, 'code');
            $this->assertMetadataMatches($metadata, $payload, $file, 'name');
            $this->assertMetadataMatches($metadata, $payload, $file, 'category');
            $this->assertMetadataMatches($metadata, $payload, $file, 'cover_color');
            $this->assertMetadataMatches($metadata, $payload, $file, 'sort_order');

            $name = $this->requiredString($payload, 'name', 128);
            $category = $this->requiredString($payload, 'category', 32);
            $coverColor = $this->requiredString($payload, 'cover_color', 16);
            $description = $payload['description'] ?? null;
            if ($description !== null && (! is_string($description) || mb_strlen($description) > 512)) {
                throw new \RuntimeException("invalid preset description in {$file}");
            }
            $sortOrder = $payload['sort_order'] ?? null;
            if (! is_int($sortOrder) || $sortOrder < 0) {
                throw new \RuntimeException("invalid preset sort_order in {$file}");
            }
            $data = $payload['data'] ?? null;
            if (! is_array($data) || $data === [] || ! isset($data['cells']) || ! is_array($data['cells'])) {
                throw new \RuntimeException("invalid preset data in {$file}");
            }

            $presets[] = [
                'code' => $code,
                'name' => $name,
                'category' => $category,
                'description' => $description,
                'cover_color' => $coverColor,
                'sort_order' => $sortOrder,
                'data' => $data,
            ];
        }

        $actualFiles = array_map(
            static fn (string $path): string => basename($path),
            glob($directory.DIRECTORY_SEPARATOR.'preset_*.json') ?: []
        );
        sort($actualFiles);
        $indexedFiles = array_keys($files);
        sort($indexedFiles);
        if ($actualFiles !== $indexedFiles) {
            throw new \RuntimeException('preset JSON files do not exactly match index.json');
        }

        return $presets;
    }

    /**
     * @return array<string, mixed>|list<mixed>
     */
    private function decodeJsonFile(string $path): array
    {
        if (! is_file($path)) {
            throw new \RuntimeException('preset source file is missing: '.basename($path));
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('invalid preset JSON: '.basename($path), previous: $e);
        }

        if (! is_array($decoded)) {
            throw new \RuntimeException('preset JSON root must be an object or array: '.basename($path));
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function requiredString(array $values, string $key, int $maxLength): string
    {
        $value = $values[$key] ?? null;
        if (! is_string($value) || $value === '' || mb_strlen($value) > $maxLength) {
            throw new \RuntimeException("invalid preset {$key}");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $payload
     */
    private function assertMetadataMatches(array $metadata, array $payload, string $file, string $key): void
    {
        if (! array_key_exists($key, $metadata) || ! array_key_exists($key, $payload)
            || $metadata[$key] !== $payload[$key]) {
            throw new \RuntimeException("preset metadata does not match payload: {$file}.{$key}");
        }
    }
}
