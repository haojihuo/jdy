<?php

namespace App\Research\Search;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * 一路搜索。为了能用 Http::pool 并发，拆成「发请求」和「解析响应」两步。
 */
interface SearchProvider
{
    public function name(): string;

    public function configured(): bool;

    /** 在 pool 里发请求：$http 已是 pool 的 PendingRequest（带 as(name)）。 */
    public function dispatch(PendingRequest $http, string $query, int $count): mixed;

    /** @return list<SearchResult> */
    public function parse(Response $response): array;
}
