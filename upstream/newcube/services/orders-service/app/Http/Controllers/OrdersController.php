<?php

namespace App\Http\Controllers;

use App\Domain\Orders\OrderInfoService;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrdersController extends Controller
{
    private OrderInfoService $orders;

    public function __construct(OrderInfoService $orders)
    {
        $this->orders = $orders;
    }

    public function index(Request $request): JsonResponse
    {
        $companyId = $request->query('company_id');
        $status = $request->query('status');
        $limit = (int) $request->query('limit', 50);

        $cid = null;
        if ($companyId !== null && $companyId !== '') {
            $cid = (int) $companyId;
        }

        return response()->json(
            $this->orders->list($limit, $cid, is_string($status) ? $status : null)->values()
        );
    }

    public function show(int $id): JsonResponse
    {
        $order = $this->orders->getById($id);

        if ($order === null) {
            return response()->json(['message' => 'Order not found'], 404);
        }

        return response()->json($order);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'sometimes|nullable|integer|min:1',
            'title' => 'required|string|max:255',
            'status' => 'sometimes|string|max:32',
            'total_amount' => 'sometimes|numeric|min:0',
            'lines' => 'sometimes|array',
            'lines.*.sku' => 'required_with:lines|string|max:128',
            'lines.*.qty' => 'required_with:lines|integer|min:1',
            'lines.*.price' => 'sometimes|numeric|min:0',
            'meta' => 'sometimes|array',
        ]);

        if (! array_key_exists('status', $data)) {
            $data['status'] = 'draft';
        }
        if (! array_key_exists('total_amount', $data)) {
            $data['total_amount'] = 0;
        }

        $order = $this->orders->create($data);

        return response()->json($order, 201);
    }

    public function update(int $id, Request $request): JsonResponse
    {
        /** @var Order|null $order */
        $order = $this->orders->getById($id);

        if ($order === null) {
            return response()->json(['message' => 'Order not found'], 404);
        }

        $data = $request->validate([
            'company_id' => 'sometimes|nullable|integer|min:1',
            'title' => 'sometimes|string|max:255',
            'status' => 'sometimes|string|max:32',
            'total_amount' => 'sometimes|numeric|min:0',
            'lines' => 'sometimes|array',
            'lines.*.sku' => 'required_with:lines|string|max:128',
            'lines.*.qty' => 'required_with:lines|integer|min:1',
            'lines.*.price' => 'sometimes|numeric|min:0',
            'meta' => 'sometimes|array',
        ]);

        $order = $this->orders->update($order, $data);

        return response()->json($order);
    }

    public function destroy(int $id): JsonResponse
    {
        $order = $this->orders->getById($id);

        if ($order === null) {
            return response()->json(['message' => 'Order not found'], 404);
        }

        $this->orders->delete($order);

        return response()->json(['message' => 'Deleted']);
    }
}
