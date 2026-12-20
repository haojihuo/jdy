<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DemoOrder;
use App\Models\Mongo\DemoOrderLine;
use App\Services\Mqtt\MqttPublisher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 演示订单控制器。
 * 展示 MySQL 主表 + Mongo 子表写入与 MQTT 事件发布的组合流程。
 */
class DemoOrderController extends Controller
{
    /**
     * 查询演示订单及其子表行数据。
     */
    public function show(int $id)
    {
        $order = DemoOrder::query()->with('lines')->findOrFail($id);

        return response()->json([
            'order' => $order,
            'lines' => $order->lines,
        ]);
    }

    /**
     * 创建演示订单并完成主从写入与事件发布。
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:255',
            'status' => 'sometimes|string|max:32',
            'lines' => 'required|array|min:1',
            'lines.*.sku' => 'required|string',
            'lines.*.qty' => 'required|integer|min:1',
            'lines.*.meta' => 'sometimes|array',
        ]);

        // 先写主表，保证主键可用于后续子表关联。
        $order = DB::transaction(function () use ($data) {
            return DemoOrder::query()->create([
                'title' => $data['title'],
                'status' => $data['status'] ?? 'draft',
            ]);
        });

        try {
            // Mongo 写入失败时执行补偿删除，避免主从数据悬挂。
            foreach ($data['lines'] as $line) {
                DemoOrderLine::query()->create([
                    'master_id' => $order->id,
                    'sku' => $line['sku'],
                    'qty' => $line['qty'],
                    'meta' => $line['meta'] ?? [],
                ]);
            }
        } catch (\Throwable $e) {
            $order->delete();
            throw $e;
        }

        $order = $order->fresh('lines');

        try {
            // 消息发布失败不回滚业务写入，避免影响主交易链路可用性。
            app(MqttPublisher::class)->publish(
                'newcube/demo/order.created',
                json_encode(['order_id' => $order->id], JSON_THROW_ON_ERROR)
            );
        } catch (\Throwable) {
        }

        return response()->json(['order' => $order], 201);
    }
}
