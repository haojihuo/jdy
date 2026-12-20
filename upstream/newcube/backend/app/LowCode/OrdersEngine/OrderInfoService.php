<?php

namespace App\LowCode\OrdersEngine;

use App\Models\Order;
use Illuminate\Database\Eloquent\Collection;

/**
 * 订单领域服务（local 模式）。
 * 负责订单数据的查询、创建、更新与删除。
 */
class OrderInfoService
{
    /**
     * 获取订单列表，支持按企业和状态筛选。
     *
     * @return Collection<int, Order>
     */
    public function list(int $limit = 50, ?int $companyId = null, ?string $status = null): Collection
    {
        $limit = max(1, min(100, $limit));

        $q = Order::query()->orderByDesc('id')->limit($limit);

        if ($companyId !== null) {
            $q->where('company_id', $companyId);
        }

        if (is_string($status) && $status !== '') {
            $q->where('status', $status);
        }

        return $q->get();
    }

    /**
     * 按主键查询订单。
     */
    public function getById(int $id): ?Order
    {
        return Order::query()->find($id);
    }

    /**
     * 创建订单。
     */
    public function create(array $data): Order
    {
        /** @var Order $order */
        $order = Order::query()->create($data);

        return $order->refresh();
    }

    /**
     * 更新订单。
     */
    public function update(Order $order, array $data): Order
    {
        $order->fill($data);
        $order->save();

        return $order->refresh();
    }

    /**
     * 删除订单。
     */
    public function delete(Order $order): bool
    {
        return (bool) $order->delete();
    }
}
