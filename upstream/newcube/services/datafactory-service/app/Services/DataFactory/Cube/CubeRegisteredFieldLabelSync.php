<?php

namespace App\Services\DataFactory\Cube;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use Throwable;

/**
 * Keep registered cube_menu field_name in sync with the live CUBE designer label.
 * File / mysql sources are not touched.
 */
final class CubeRegisteredFieldLabelSync
{
    public function __construct(private readonly CubeDataSourceAdapter $adapter) {}

    /**
     * @param  list<array{field_code: string, field_name: string}>  $registered
     * @param  list<array<string, mixed>>|null  $liveFields  fields already fetched for this request; null fetches again
     * @return list<array{field_code: string, field_name: string}>
     */
    public function overlay(DfDataSource $source, ?int $companyId, array $registered, ?array $liveFields = null): array
    {
        if ((string) $source->source_type !== 'cube_menu' || $registered === []) {
            return $registered;
        }
        $liveByCode = $liveFields !== null
            ? $this->namesFromFields($liveFields)
            : $this->liveNamesByCode($source, $companyId);
        if ($liveByCode === []) {
            return $registered;
        }

        $out = [];
        /** @var array<string, string> $changed */
        $changed = [];
        foreach ($registered as $pair) {
            $code = (string) ($pair['field_code'] ?? '');
            $name = (string) ($pair['field_name'] ?? '');
            $live = $code !== '' ? trim((string) ($liveByCode[$code] ?? '')) : '';
            if ($live !== '' && $live !== $name) {
                $name = $live;
                $changed[$code] = $live;
            }
            $pair['field_name'] = $name;
            $out[] = $pair;
        }

        if ($changed !== []) {
            $this->persist($source, $changed);
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private function liveNamesByCode(DfDataSource $source, ?int $companyId): array
    {
        $config = is_array($source->config_json) ? $source->config_json : [];
        $systemId = (int) ($config['system_id'] ?? 0);
        $columnId = (int) ($config['column_id'] ?? 0);
        $cid = $companyId ?? (int) ($source->company_id ?? 0);
        if ($systemId <= 0 || $columnId <= 0 || $cid <= 0) {
            return [];
        }
        try {
            $meta = $this->adapter->getFields($cid, $systemId, $columnId);
        } catch (Throwable) {
            return [];
        }
        return $this->namesFromFields(is_array($meta['fields'] ?? null) ? $meta['fields'] : []);
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, string>
     */
    private function namesFromFields(array $fields): array
    {
        $map = [];
        foreach ($fields as $f) {
            if (! is_array($f)) {
                continue;
            }
            $code = trim((string) ($f['field_code'] ?? ''));
            $name = trim((string) ($f['field_name'] ?? ''));
            if ($code !== '' && $name !== '') {
                $map[$code] = $name;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, string>  $changed
     */
    private function persist(DfDataSource $source, array $changed): void
    {
        foreach ($changed as $code => $name) {
            DfDataSourceField::query()
                ->where('data_source_id', $source->id)
                ->where('field_code', $code)
                ->update(['field_name' => $name]);
        }

        $config = is_array($source->config_json) ? $source->config_json : [];
        $layout = is_array($config['preview_layout'] ?? null) ? $config['preview_layout'] : [];
        $display = is_array($layout['column_display_names'] ?? null) ? $layout['column_display_names'] : [];
        foreach ($changed as $code => $name) {
            $display[$code] = $name;
        }
        $layout['column_display_names'] = $display;
        $keys = is_array($layout['column_keys'] ?? null) ? $layout['column_keys'] : [];
        if ($keys !== [] && isset($layout['header_rows'][0]) && is_array($layout['header_rows'][0])) {
            $headers = $layout['header_rows'][0];
            foreach ($keys as $i => $key) {
                $k = (string) $key;
                if (isset($changed[$k])) {
                    $headers[$i] = $changed[$k];
                }
            }
            $layout['header_rows'][0] = $headers;
        }
        $config['preview_layout'] = $layout;
        $source->config_json = $config;
        $source->save();
    }
}
