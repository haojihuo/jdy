<?php

namespace App\Domain\Weixin;

use App\Models\Tenant\WeixinAutoReply;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * Keyword auto-reply rules + passive reply XML builder.
 */
class WeixinAutoReplyService
{
    private const SORTABLE = [
        'keyword' => 'keyword',
        'title' => 'title',
        'description' => 'description',
        'link_url' => 'link_url',
        'updated_at' => 'updated_at',
        'created_at' => 'created_at',
        'sort_no' => 'sort_no',
    ];

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function list(string $keyword = '', int $page = 1, int $pageSize = 15, string $sortBy = 'updated_at', string $sortOrder = 'desc'): array
    {
        $page = max(1, $page);
        $pageSize = min(100, max(1, $pageSize));
        $column = self::SORTABLE[$sortBy] ?? 'updated_at';
        $direction = strtolower($sortOrder) === 'asc' ? 'asc' : 'desc';

        $query = WeixinAutoReply::query();
        $kw = trim($keyword);
        if ($kw !== '') {
            $like = '%'.$kw.'%';
            $query->where(function ($q) use ($like) {
                $q->where('keyword', 'like', $like)
                    ->orWhere('title', 'like', $like);
            });
        }

        /** @var LengthAwarePaginator<int, WeixinAutoReply> $paginator */
        $paginator = $query
            ->orderBy($column, $direction)
            ->orderByDesc('id')
            ->paginate($pageSize, ['*'], 'page', $page);

        $items = [];
        foreach ($paginator->items() as $row) {
            $items[] = $this->toPublic($row);
        }

        return [
            'items' => $items,
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'page_size' => $paginator->perPage(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function create(array $input): array
    {
        $data = $this->normalizeInput($input);
        $row = WeixinAutoReply::query()->create($data);

        return $this->toPublic($row->refresh());
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function update(int $id, array $input): array
    {
        $row = WeixinAutoReply::query()->find($id);
        if ($row === null) {
            throw ValidationException::withMessages([
                'id' => ["\u{81ea}\u{52a8}\u{56de}\u{590d}\u{89c4}\u{5219}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $row->fill($this->normalizeInput($input, partial: true));
        $row->save();

        return $this->toPublic($row->refresh());
    }

    /**
     * @throws ValidationException
     */
    public function delete(int $id): void
    {
        $row = WeixinAutoReply::query()->find($id);
        if ($row === null) {
            throw ValidationException::withMessages([
                'id' => ["\u{81ea}\u{52a8}\u{56de}\u{590d}\u{89c4}\u{5219}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }
        $row->delete();
    }

    /**
     * Find first matching enabled rule for inbound message context.
     *
     * @param  array{msg_type: string, content: ?string, event: ?string, event_key: ?string}  $context
     */
    public function matchRule(array $context): ?WeixinAutoReply
    {
        $msgType = strtolower((string) ($context['msg_type'] ?? ''));
        $event = strtolower((string) ($context['event'] ?? ''));
        $eventKey = trim((string) ($context['event_key'] ?? ''));
        $content = trim((string) ($context['content'] ?? ''));

        $rules = WeixinAutoReply::query()
            ->where('enabled', true)
            ->orderByDesc('sort_no')
            ->orderByDesc('id')
            ->get();

        if ($msgType === 'event' && $event === 'subscribe') {
            foreach ($rules as $rule) {
                $kw = mb_strtolower(trim((string) $rule->keyword));
                if (in_array($kw, ['subscribe', "\u{5173}\u{6ce8}"], true)) {
                    return $rule;
                }
            }
        }

        if ($msgType === 'event' && $event === 'click' && $eventKey !== '') {
            foreach ($rules as $rule) {
                if ($this->matches($eventKey, (string) $rule->keyword, (string) $rule->match_mode, exactPreferred: true)) {
                    return $rule;
                }
            }
        }

        if ($msgType === 'text' && $content !== '') {
            foreach ($rules as $rule) {
                if ($this->matches($content, (string) $rule->keyword, (string) $rule->match_mode, exactPreferred: false)) {
                    return $rule;
                }
            }
        }

        return null;
    }

    /**
     * Build passive reply XML (swap From/To). Returns null when no suitable reply body.
     */
    public function buildReplyXml(WeixinAutoReply $rule, string $toUserOpenId, string $fromOAAccount): ?string
    {
        $title = trim((string) $rule->title);
        $description = trim((string) ($rule->description ?? ''));
        $linkUrl = trim((string) ($rule->link_url ?? ''));
        $imageUrl = trim((string) ($rule->image_url ?? ''));
        $content = $this->stripHtml((string) ($rule->content ?? ''));

        $useNews = $title !== '' && ($linkUrl !== '' || $imageUrl !== '');
        $createTime = (string) time();

        if ($useNews) {
            $pic = $this->cdata($imageUrl);
            $url = $this->cdata($linkUrl !== '' ? $linkUrl : 'https://mp.weixin.qq.com/');
            $desc = $description !== '' ? $description : $content;

            return '<xml>'
                .'<ToUserName>'.$this->cdata($toUserOpenId).'</ToUserName>'
                .'<FromUserName>'.$this->cdata($fromOAAccount).'</FromUserName>'
                .'<CreateTime>'.$createTime.'</CreateTime>'
                .'<MsgType><![CDATA[news]]></MsgType>'
                .'<ArticleCount>1</ArticleCount>'
                .'<Articles><item>'
                .'<Title>'.$this->cdata($title).'</Title>'
                .'<Description>'.$this->cdata($desc).'</Description>'
                .'<PicUrl>'.$pic.'</PicUrl>'
                .'<Url>'.$url.'</Url>'
                .'</item></Articles>'
                .'</xml>';
        }

        $text = $content !== '' ? $content : ($title !== '' ? $title : $description);
        if ($text === '') {
            return null;
        }

        return '<xml>'
            .'<ToUserName>'.$this->cdata($toUserOpenId).'</ToUserName>'
            .'<FromUserName>'.$this->cdata($fromOAAccount).'</FromUserName>'
            .'<CreateTime>'.$createTime.'</CreateTime>'
            .'<MsgType><![CDATA[text]]></MsgType>'
            .'<Content>'.$this->cdata($text).'</Content>'
            .'</xml>';
    }

    private function matches(string $haystack, string $keyword, string $mode, bool $exactPreferred): bool
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return false;
        }

        $keywords = preg_split('/[,\x{ff0c}]\s*/u', $keyword);
        $mode = strtolower(trim($mode));

        foreach ($keywords as $kw) {
            $kw = trim($kw);
            if ($kw === '') {
                continue;
            }

            if ($exactPreferred || $mode === 'exact') {
                if (mb_strtolower($haystack) === mb_strtolower($kw)) {
                    return true;
                }
            } elseif (mb_stripos($haystack, $kw) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function normalizeInput(array $input, bool $partial = false): array
    {
        $out = [];

        if (! $partial || array_key_exists('keyword', $input) || array_key_exists('reply_keyword', $input)) {
            $keyword = trim((string) ($input['keyword'] ?? $input['reply_keyword'] ?? ''));
            if ($keyword === '') {
                throw ValidationException::withMessages([
                    'keyword' => ["\u{8bf7}\u{8f93}\u{5165}\u{5173}\u{952e}\u{8bcd}"],
                ]);
            }
            $out['keyword'] = mb_substr($keyword, 0, 64);
        }

        if (! $partial || array_key_exists('title', $input)) {
            $title = trim((string) ($input['title'] ?? ''));
            if ($title === '') {
                throw ValidationException::withMessages([
                    'title' => ["\u{8bf7}\u{8f93}\u{5165}\u{6807}\u{9898}"],
                ]);
            }
            $out['title'] = mb_substr($title, 0, 64);
        }

        if (! $partial || array_key_exists('description', $input)) {
            $description = trim((string) ($input['description'] ?? ''));
            if ($description === '' && ! $partial) {
                throw ValidationException::withMessages([
                    'description' => ["\u{8bf7}\u{8f93}\u{5165}\u{63cf}\u{8ff0}"],
                ]);
            }
            $out['description'] = $description === '' ? null : mb_substr($description, 0, 255);
        }

        if (array_key_exists('link_url', $input) || array_key_exists('linkUrl', $input)) {
            $link = trim((string) ($input['link_url'] ?? $input['linkUrl'] ?? ''));
            $out['link_url'] = $link === '' ? null : mb_substr($link, 0, 512);
        } elseif (! $partial) {
            $out['link_url'] = null;
        }

        if (array_key_exists('image_url', $input) || array_key_exists('imageUrl', $input)) {
            $image = trim((string) ($input['image_url'] ?? $input['imageUrl'] ?? ''));
            // Ignore blob: local preview URLs from browser
            if (str_starts_with($image, 'blob:')) {
                $image = '';
            }
            $out['image_url'] = $image === '' ? null : mb_substr($image, 0, 512);
        } elseif (! $partial) {
            $out['image_url'] = null;
        }

        if (array_key_exists('content', $input)) {
            $content = \App\Support\RichHtmlSanitizer::clean((string) ($input['content'] ?? '')); // jdy2-xa: auto reply content
            $out['content'] = trim($content) === '' ? null : $content;
        } elseif (! $partial) {
            $out['content'] = null;
        }

        if (array_key_exists('match_mode', $input)) {
            $mode = strtolower(trim((string) $input['match_mode']));
            $out['match_mode'] = in_array($mode, ['exact', 'contain'], true) ? $mode : 'contain';
        } elseif (! $partial) {
            $out['match_mode'] = 'contain';
        }

        if (array_key_exists('enabled', $input)) {
            $out['enabled'] = filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN);
        } elseif (! $partial) {
            $out['enabled'] = true;
        }

        if (array_key_exists('sort_no', $input) || array_key_exists('sortNo', $input)) {
            $out['sort_no'] = (int) ($input['sort_no'] ?? $input['sortNo'] ?? 0);
        } elseif (! $partial) {
            $out['sort_no'] = 0;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function toPublic(WeixinAutoReply $row): array
    {
        return [
            'id' => (int) $row->id,
            'keyword' => (string) $row->keyword,
            'match_mode' => (string) $row->match_mode,
            'title' => (string) $row->title,
            'description' => $row->description,
            'link_url' => $row->link_url,
            'image_url' => $row->image_url,
            'content' => $row->content,
            'enabled' => (bool) $row->enabled,
            'sort_no' => (int) $row->sort_no,
            'created_at' => optional($row->created_at)?->format('Y-m-d H:i:s'),
            'updated_at' => optional($row->updated_at)?->format('Y-m-d H:i:s'),
        ];
    }

    private function stripHtml(string $html): string
    {
        $text = $html;

        $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
        $text = preg_replace('/<\/(p|div|li|h[1-6]|tr)>/i', "\n", $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $lines = array_map('trim', explode("\n", $text));

        $result = [];
        $prevEmpty = false;
        foreach ($lines as $line) {
            if ($line === '') {
                if (! $prevEmpty) {
                    $result[] = '';
                }
                $prevEmpty = true;
            } else {
                $result[] = $line;
                $prevEmpty = false;
            }
        }

        return trim(implode("\n", $result));
    }

    private function cdata(string $value): string
    {
        $safe = str_replace(']]>', ']]]]><![CDATA[>', $value);

        return '<![CDATA['.$safe.']]>';
    }
}
