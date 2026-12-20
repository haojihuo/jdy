<?php

namespace App\Pm\Research;

use App\Models\HsSource;
use App\Research\Search\KimiFetcher;
use App\Research\Search\SearchResult;
use Throwable;

/**
 * 来源缓存：按归一化 URL 的 sha256 存一份清洗后的 markdown，同一标准 / 同一竞品不重复抓；
 * 抓取失败也记一笔（fetch_error），24 小时内不再重试。
 */
final class SourceStore
{
    public function __construct(private readonly KimiFetcher $fetcher, private readonly int $retryAfterHours = 24) {}

    public static function hash(string $url): string
    {
        $r = new SearchResult('', '', $url, '');

        return hash('sha256', $r->normalizedUrl());
    }

    /** 只登记（搜索结果），不抓正文。 */
    public function register(string $url, ?string $title = null): HsSource
    {
        $hash = self::hash($url);
        $row = HsSource::query()->where('url_hash', $hash)->first();
        if ($row === null) {
            $row = HsSource::query()->create([
                'url_hash' => $hash,
                'url' => mb_substr($url, 0, 1024),
                'host' => mb_substr(strtolower((string) parse_url($url, PHP_URL_HOST)), 0, 160),
                'title' => $title !== null ? mb_substr($title, 0, 300) : null,
                'grade' => SourceGrader::grade($url),
            ]);
        } elseif ($row->title === null && $title !== null) {
            $row->title = mb_substr($title, 0, 300);
            $row->save();
        }

        return $row;
    }

    /** 抓正文（命中缓存直接返回）。返回的 content 已清洗。 */
    public function fetch(string $url, ?string $title = null): HsSource
    {
        $row = $this->register($url, $title);
        if ($row->content !== null && $row->content !== '') {
            return $row;
        }
        if ($row->fetch_error !== null && $row->fetched_at !== null && $row->fetched_at->gt(now()->subHours($this->retryAfterHours))) {
            return $row;
        }
        try {
            $r = $this->fetcher->fetch($url);
            $content = ContentCleaner::clean((string) $r['markdown']);
            $row->content = $content;
            $row->length = mb_strlen($content);
            if (($r['title'] ?? '') !== '' && $row->title === null) {
                $row->title = mb_substr((string) $r['title'], 0, 300);
            }
            $row->fetch_error = null;
        } catch (Throwable $e) {
            $row->fetch_error = mb_substr($e->getMessage(), 0, 300);
        }
        $row->fetched_at = now();
        $row->save();

        return $row;
    }

    public function allowed(string $url): bool
    {
        return $this->fetcher->allowed($url);
    }
}
