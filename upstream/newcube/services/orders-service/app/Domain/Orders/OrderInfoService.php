<?php

namespace App\Domain\Orders;

use App\Models\Order;
use Illuminate\Database\Eloquent\Collection;

class OrderInfoService
{
    /**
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

    public function getById(int $id): ?Order
    {
        return Order::query()->find($id);
    }

    public function create(array $data): Order
    {
        /** @var Order $order */
        $order = Order::query()->create($data);

        return $order->refresh();
    }

    public function update(Order $order, array $data): Order
    {
        $order->fill($data);
        $order->save();

        return $order->refresh();
    }

    public function delete(Order $order): bool
    {
        return (bool) $order->delete();
    }
}
