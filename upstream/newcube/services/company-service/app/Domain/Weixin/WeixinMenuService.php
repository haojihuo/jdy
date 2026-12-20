<?php

namespace App\Domain\Weixin;

use App\Models\Tenant\WeixinMenu;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * WeChat OA custom menu draft (tenant weixin_menu) + publish to WeChat.
 *
 * Frontend types: none | link | click  (API maps link <-> view in DB/WeChat).
 */
class WeixinMenuService
{
    private const MAX_LEVEL1 = 3;

    private const MAX_LEVEL2 = 5;

    private const MAX_NAME = 16;

    private const MAX_URL = 255;

    private const MAX_KEY = 128;

    public function __construct(
        private readonly WeixinOfficialAccountClient $wechatClient,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function getTree(): array
    {
        $roots = WeixinMenu::query()
            ->whereNull('parent_id')
            ->orderBy('sort_no')
            ->orderBy('id')
            ->with(['children' => function ($q) {
                $q->orderBy('sort_no')->orderBy('id');
            }])
            ->get();

        $items = [];
        foreach ($roots as $root) {
            $items[] = $this->toFrontendNode($root);
        }

        return $items;
    }

    /**
     * Replace-all draft tree.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public function saveTree(array $items): array
    {
        $this->validateFrontendTree($items, forPublish: false);

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use ($items) {
            WeixinMenu::query()->delete();
            $this->insertTree($items, null);
        });

        return $this->getTree();
    }

    /**
     * Persist draft then push to WeChat menu/create.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{items: list<array<string, mixed>>, published_at: string}
     *
     * @throws ValidationException
     */
    public function publishTree(int $companyId, array $items): array
    {
        $this->validateFrontendTree($items, forPublish: true);
        $wechatBody = $this->toWechatMenuBody($items);
        if ($wechatBody['button'] === []) {
            throw ValidationException::withMessages([
                'items' => ["\u{8bf7}\u{81f3}\u{5c11}\u{542f}\u{7528}\u{4e00}\u{4e2a}\u{53ef}\u{53d1}\u{5e03}\u{7684}\u{83dc}\u{5355}"],
            ]);
        }

        $this->saveTree($items);
        $this->wechatClient->createMenu($companyId, $wechatBody);

        $now = Carbon::now();
        WeixinMenu::query()->update(['synced_at' => $now]);

        return [
            'items' => $this->getTree(),
            'published_at' => $now->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     *
     * @throws ValidationException
     */
    private function validateFrontendTree(array $items, bool $forPublish): void
    {
        if (count($items) > self::MAX_LEVEL1) {
            throw ValidationException::withMessages([
                'items' => ["\u{4e00}\u{7ea7}\u{83dc}\u{5355}\u{6700}\u{591a} ".self::MAX_LEVEL1." \u{4e2a}"],
            ]);
        }

        foreach ($items as $i => $level1) {
            if (! is_array($level1)) {
                throw ValidationException::withMessages([
                    "items.{$i}" => ["\u{65e0}\u{6548}\u{7684}\u{83dc}\u{5355}\u{8282}\u{70b9}"],
                ]);
            }
            $this->validateNode($level1, "items.{$i}", isLevel2: false, forPublish: $forPublish);

            $children = $level1['children'] ?? [];
            if (! is_array($children)) {
                throw ValidationException::withMessages([
                    "items.{$i}.children" => ["\u{65e0}\u{6548}\u{7684}\u{5b50}\u{83dc}\u{5355}"],
                ]);
            }
            if (count($children) > self::MAX_LEVEL2) {
                throw ValidationException::withMessages([
                    "items.{$i}.children" => ["\u{4e8c}\u{7ea7}\u{83dc}\u{5355}\u{6700}\u{591a} ".self::MAX_LEVEL2." \u{4e2a}"],
                ]);
            }

            foreach ($children as $j => $level2) {
                if (! is_array($level2)) {
                    throw ValidationException::withMessages([
                        "items.{$i}.children.{$j}" => ["\u{65e0}\u{6548}\u{7684}\u{83dc}\u{5355}\u{8282}\u{70b9}"],
                    ]);
                }
                if (! empty($level2['children'])) {
                    throw ValidationException::withMessages([
                        "items.{$i}.children.{$j}" => ["\u{4e0d}\u{5141}\u{8bb8}\u{4e09}\u{7ea7}\u{83dc}\u{5355}"],
                    ]);
                }
                $this->validateNode($level2, "items.{$i}.children.{$j}", isLevel2: true, forPublish: $forPublish);
            }

            if ($forPublish && $this->isEnabled($level1)) {
                $enabledChildren = array_values(array_filter(
                    $children,
                    fn ($c) => is_array($c) && $this->isEnabled($c)
                ));
                if ($enabledChildren === []) {
                    $type = $this->normalizeFrontendType((string) ($level1['type'] ?? 'none'));
                    if ($type === 'none') {
                        throw ValidationException::withMessages([
                            "items.{$i}.type" => ["\u{4e00}\u{7ea7}\u{83dc}\u{5355}\u{300c}".trim((string) ($level1['name'] ?? ''))."\u{300d}\u{65e0}\u{5b50}\u{83dc}\u{5355}\u{65f6}\u{5fc5}\u{987b}\u{8bbe}\u{4e3a}\u{94fe}\u{63a5}\u{6216}\u{70b9}\u{51fb}\u{4e8b}\u{4ef6}"],
                        ]);
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     *
     * @throws ValidationException
     */
    private function validateNode(array $node, string $path, bool $isLevel2, bool $forPublish): void
    {
        $name = trim((string) ($node['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages([
                "{$path}.name" => ["\u{8bf7}\u{8f93}\u{5165}\u{83dc}\u{5355}\u{540d}\u{79f0}"],
            ]);
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw ValidationException::withMessages([
                "{$path}.name" => ["\u{83dc}\u{5355}\u{540d}\u{79f0}\u{4e0d}\u{8d85}\u{8fc7} ".self::MAX_NAME." \u{4e2a}\u{5b57}\u{7b26}"],
            ]);
        }

        $id = trim((string) ($node['id'] ?? ''));
        if ($id === '') {
            throw ValidationException::withMessages([
                "{$path}.id" => ["\u{83dc}\u{5355}\u{8282}\u{70b9} ID \u{4e0d}\u{80fd}\u{4e3a}\u{7a7a}"],
            ]);
        }

        $type = $this->normalizeFrontendType((string) ($node['type'] ?? 'none'));
        $url = trim((string) ($node['url'] ?? ''));
        $key = trim((string) ($node['key'] ?? ''));

        $children = $node['children'] ?? [];
        $hasChildren = is_array($children) && count($children) > 0;

        // Leaf validation for type-specific fields (always for save when leaf types set).
        if (! $hasChildren || $isLevel2) {
            if ($type === 'link') {
                if ($url === '') {
                    throw ValidationException::withMessages([
                        "{$path}.url" => ["\u{8bf7}\u{8f93}\u{5165}\u{83dc}\u{5355}\u{94fe}\u{63a5}"],
                    ]);
                }
                if (strlen($url) > self::MAX_URL) {
                    throw ValidationException::withMessages([
                        "{$path}.url" => ["\u{83dc}\u{5355}\u{94fe}\u{63a5}\u{4e0d}\u{8d85}\u{8fc7} ".self::MAX_URL." \u{4e2a}\u{5b57}\u{7b26}"],
                    ]);
                }
            }
            if ($type === 'click') {
                if ($key === '') {
                    throw ValidationException::withMessages([
                        "{$path}.key" => ["\u{8bf7}\u{8f93}\u{5165} KEY \u{503c}"],
                    ]);
                }
                if (strlen($key) > self::MAX_KEY) {
                    throw ValidationException::withMessages([
                        "{$path}.key" => ["KEY \u{503c}\u{4e0d}\u{8d85}\u{8fc7} ".self::MAX_KEY." \u{4e2a}\u{5b57}\u{7b26}"],
                    ]);
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function insertTree(array $items, ?int $parentId): void
    {
        foreach (array_values($items) as $index => $node) {
            if (! is_array($node)) {
                continue;
            }
            $row = WeixinMenu::query()->create([
                'node_key' => mb_substr(trim((string) ($node['id'] ?? '')), 0, 64),
                'parent_id' => $parentId,
                'name' => mb_substr(trim((string) ($node['name'] ?? '')), 0, self::MAX_NAME),
                'menu_type' => $this->frontendTypeToDb((string) ($node['type'] ?? 'none')),
                'url' => $this->nullableTrim((string) ($node['url'] ?? ''), self::MAX_URL),
                'event_key' => $this->nullableTrim((string) ($node['key'] ?? ''), self::MAX_KEY),
                'sort_no' => (int) ($node['sort'] ?? ($index + 1)),
                'enabled' => $this->isEnabled($node),
                'synced_at' => null,
            ]);

            $children = $node['children'] ?? [];
            if (is_array($children) && $children !== []) {
                $this->insertTree($children, (int) $row->id);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{button: list<array<string, mixed>>}
     */
    private function toWechatMenuBody(array $items): array
    {
        $buttons = [];
        foreach ($items as $level1) {
            if (! is_array($level1) || ! $this->isEnabled($level1)) {
                continue;
            }

            $children = is_array($level1['children'] ?? null) ? $level1['children'] : [];
            $enabledChildren = [];
            foreach ($children as $child) {
                if (is_array($child) && $this->isEnabled($child)) {
                    $enabledChildren[] = $child;
                }
            }

            $name = mb_substr(trim((string) ($level1['name'] ?? '')), 0, self::MAX_NAME);
            if ($enabledChildren !== []) {
                $sub = [];
                foreach ($enabledChildren as $child) {
                    $sub[] = $this->toWechatLeafButton($child);
                }
                $buttons[] = [
                    'name' => $name,
                    'sub_button' => $sub,
                ];
                continue;
            }

            $buttons[] = $this->toWechatLeafButton($level1);
        }

        return ['button' => $buttons];
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function toWechatLeafButton(array $node): array
    {
        $name = mb_substr(trim((string) ($node['name'] ?? '')), 0, self::MAX_NAME);
        $type = $this->normalizeFrontendType((string) ($node['type'] ?? 'none'));

        if ($type === 'click') {
            return [
                'type' => 'click',
                'name' => $name,
                'key' => trim((string) ($node['key'] ?? '')),
            ];
        }

        // link / view (default for publishable leaf)
        return [
            'type' => 'view',
            'name' => $name,
            'url' => trim((string) ($node['url'] ?? '')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toFrontendNode(WeixinMenu $row): array
    {
        $children = [];
        foreach ($row->children as $child) {
            $children[] = [
                'id' => (string) $child->node_key,
                'name' => (string) $child->name,
                'type' => $this->dbTypeToFrontend((string) $child->menu_type),
                'url' => (string) ($child->url ?? ''),
                'key' => (string) ($child->event_key ?? ''),
                'sort' => (int) $child->sort_no,
                'enabled' => (bool) $child->enabled,
                'children' => [],
            ];
        }

        return [
            'id' => (string) $row->node_key,
            'name' => (string) $row->name,
            'type' => $this->dbTypeToFrontend((string) $row->menu_type),
            'url' => (string) ($row->url ?? ''),
            'key' => (string) ($row->event_key ?? ''),
            'sort' => (int) $row->sort_no,
            'enabled' => (bool) $row->enabled,
            'children' => $children,
        ];
    }

    private function normalizeFrontendType(string $type): string
    {
        $type = strtolower(trim($type));
        if ($type === 'view') {
            return 'link';
        }
        if (in_array($type, ['none', 'link', 'click'], true)) {
            return $type;
        }

        return 'none';
    }

    private function frontendTypeToDb(string $type): string
    {
        return match ($this->normalizeFrontendType($type)) {
            'link' => 'view',
            'click' => 'click',
            default => 'none',
        };
    }

    private function dbTypeToFrontend(string $type): string
    {
        return match (strtolower(trim($type))) {
            'view' => 'link',
            'click' => 'click',
            default => 'none',
        };
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function isEnabled(array $node): bool
    {
        if (! array_key_exists('enabled', $node)) {
            return true;
        }
        $value = $node['enabled'];
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function nullableTrim(string $value, int $max): ?string
    {
        $text = trim($value);
        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, $max);
    }
}
