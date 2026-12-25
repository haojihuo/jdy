<?php

namespace App\Docgen\Rules;

use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\PlatformUnavailable;

/**
 * 字段取值「固定的人」「固定的部门」：source = {kind: member, members: [组织成员号]} / {kind: dept, depts: [部门号]}。
 * 存在规则里的只有号；是不是本企业的、在不在职、部门还在不在，保存、启用、每次生成时都现查，名称也现取。
 * 问不到平台抛 PlatformUnavailable（稍后再试），不会当成离职，也不会不查就用。
 */
final class FixedTargets
{
    public const MAX = 20;

    private const TARGETS = [
        'member' => ['one' => 'member_picker', 'many' => 'member_multi', 'key' => 'members', 'what' => '人'],
        'dept' => ['one' => 'department_picker', 'many' => 'department_multi', 'key' => 'depts', 'what' => '部门'],
    ];

    public function __construct(private readonly CompanyClient $company) {}

    public static function handles(string $kind): bool
    {
        return isset(self::TARGETS[$kind]);
    }

    /**
     * 只查写法（不问平台）。
     *
     * @param  array<string, mixed>  $source
     * @param  array{type: string, label: string}  $target
     * @return array{0: array<string, mixed>|null, 1: string|null}  [整理过的 source, 错误]
     */
    public static function shape(array $source, array $target): array
    {
        $is = self::TARGETS[$source['kind']];
        if (! in_array($target['type'], [$is['one'], $is['many']], true)) {
            return [null, "「{$target['label']}」不是".($is['key'] === 'members' ? '成员' : '部门')."字段，不能填「固定的{$is['what']}」"];
        }
        $raw = is_array($source[$is['key']] ?? null) ? array_values($source[$is['key']]) : [];
        $ids = [];
        foreach ($raw as $id) {
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id)) || (int) $id <= 0) {
                return [null, "「{$target['label']}」固定的{$is['what']}选得不对，请重新选"];
            }
            $ids[(int) $id] = true;
        }
        $max = $target['type'] === $is['one'] ? 1 : self::MAX;
        if ($ids === [] || count($ids) > $max) {
            return [null, "「{$target['label']}」固定的{$is['what']}要选 ".($max === 1 ? '1 个' : "1 到 {$max} 个")];
        }

        return [['kind' => $source['kind'], $is['key'] => array_keys($ids)], null];
    }

    /**
     * 去平台核实。
     *
     * @param  array<string, mixed>  $source  shape() 整理过的
     * @param  array{type: string, label: string}  $target
     * @return array{value: mixed, names: list<string>, problem: string|null}  value 是成员、部门字段存的样子
     */
    public function resolve(array $source, array $target, int $asUserId): array
    {
        [$clean, $problem] = self::shape($source, $target);
        if ($clean === null) {
            return ['value' => null, 'names' => [], 'problem' => $problem];
        }
        $is = self::TARGETS[$clean['kind']];
        $people = $clean['kind'] === 'member';
        $values = [];
        $gone = [];
        $known = array_combine($clean[$is['key']], array_pad(array_map('strval', array_slice(is_array($source['names'] ?? null) ? array_values(array_filter($source['names'], 'is_scalar')) : [], 0, count($clean[$is['key']]))), count($clean[$is['key']]), ''));
        foreach ($clean[$is['key']] as $id) {
            [$name, $ok] = $people ? $this->member($asUserId, $id) : $this->dept($asUserId, $id);
            if ($ok) {
                $values[] = ['id' => (string) $id, 'name' => $name];
            } else {
                $gone[] = $name !== '' ? $name : ($known[$id] !== '' ? $known[$id] : '有'.($people ? '人' : '部门'));
            }
        }
        if ($gone !== []) {
            return ['value' => null, 'names' => [], 'problem' => "「{$target['label']}」固定的{$is['what']}里，".implode('、', array_unique($gone))
                .($people ? '已经离职、被冻结或不是本企业的成员' : '已经停用、删除或不是本企业的部门')."，请管理员在规则里换{$is['what']}"];
        }

        return ['value' => $target['type'] === $is['many'] ? $values : $values[0], 'names' => array_column($values, 'name'), 'problem' => null];
    }

    /** @return array{0: string, 1: bool}  [姓名, 是不是在职] */
    private function member(int $asUserId, int $id): array
    {
        $member = $this->company->strictly(fn (): ?array => $this->company->orgMember($asUserId, $id));
        if ($member !== null && $member['status'] === '') {
            throw new PlatformUnavailable('member status unknown');   // 成员在，但没问到他在不在职
        }

        return [$member['name'] ?? '', $member !== null && $member['status'] === 'active'];
    }

    /** @return array{0: string, 1: bool} */
    private function dept(int $asUserId, int $id): array
    {
        $depts = $this->company->strictly(fn (): array => $this->company->departments($asUserId));

        return [$depts[$id]['name'] ?? '', $depts[$id]['enabled'] ?? false];
    }
}
