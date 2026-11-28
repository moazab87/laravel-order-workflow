<?php

namespace App\Http;

use App\Orders\OrderStatus;
use App\Orders\OrderWorkflow;
use Illuminate\Http\JsonResponse;

final class OrderController
{
    public function __construct(private readonly OrderWorkflow $workflow) {}

    public function create(CreateOrderRequest $request): JsonResponse
    {
        $data = $request->validated();
        $order = $this->workflow->create($data['idempotency_key'], $data['customer'], $data['items']);

        return response()->json(['data' => $order], 201);
    }

    public function confirm(OrderOperationRequest $request, int $order): JsonResponse
    {
        return $this->transition($request, $order, OrderStatus::Confirmed);
    }

    public function cancel(OrderOperationRequest $request, int $order): JsonResponse
    {
        return $this->transition($request, $order, OrderStatus::Cancelled);
    }

    private function transition(OrderOperationRequest $request, int $order, OrderStatus $target): JsonResponse
    {
        return response()->json([
            'data' => $this->workflow->transition($request->validated('idempotency_key'), $order, $target),
        ]);
    }
}
