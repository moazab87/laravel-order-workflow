<?php

namespace App\Orders;

use Illuminate\Database\Connection;

final class OrderWorkflow
{
    public function __construct(private readonly IdempotentOperation $operations) {}

    /** @param list<array{product_id: int|string, quantity: int|string}> $items */
    public function create(string $key, string $customer, array $items): array
    {
        $items = array_map(static fn (array $item): array => [
            'product_id' => (int) $item['product_id'],
            'quantity' => (int) $item['quantity'],
        ], $items);
        usort($items, static fn (array $a, array $b): int => $a['product_id'] <=> $b['product_id']);

        return $this->operations->run(
            $key,
            ['create', $customer, $items],
            function (Connection $db) use ($customer, $items): array {
                foreach ($items as $item) {
                    $productId = $item['product_id'];
                    $quantity = $item['quantity'];
                    $product = $db->table('products')->where('id', $productId);
                    $locked = $product->lockForUpdate()->first(['id']);

                    if ($locked === null) {
                        throw new WorkflowException('product_not_found', 404, "Product {$productId} was not found.");
                    }

                    if ($product->where('available_stock', '>=', $quantity)->decrement('available_stock', $quantity) !== 1) {
                        throw new WorkflowException('insufficient_stock', 409, "Product {$productId} has insufficient stock.");
                    }
                }

                $status = OrderStatus::Pending->value;
                $id = $db->table('orders')->insertGetId(['customer' => $customer, 'status' => $status]);
                $db->table('order_items')->insert(array_map(
                    static fn (array $item): array => ['order_id' => $id] + $item,
                    $items,
                ));

                return ['id' => $id, 'customer' => $customer, 'status' => $status, 'items' => $items];
            },
        );
    }

    public function transition(string $key, int $id, OrderStatus $target): array
    {
        return $this->operations->run(
            $key,
            ['transition', $id, $target->value],
            function (Connection $db) use ($id, $target): array {
                $orders = $db->table('orders')->where('id', $id);
                $order = $orders->lockForUpdate()->first();

                if ($order === null) {
                    throw new WorkflowException('order_not_found', 404, 'The order was not found.');
                }

                $current = OrderStatus::from($order->status);

                if (! $current->canTransitionTo($target)) {
                    throw new WorkflowException('invalid_transition', 409, "Cannot change an order from {$current->value} to {$target->value}.");
                }

                $lines = $db->table('order_items')->where('order_id', $id)->orderBy('product_id')->get();
                $items = $lines->map(static fn (object $line): array => [
                    'product_id' => (int) $line->product_id,
                    'quantity' => (int) $line->quantity,
                ])->all();

                if ($target === OrderStatus::Cancelled) {
                    foreach ($items as $item) {
                        // The atomic UPDATE locks each product row until commit on InnoDB.
                        $db->table('products')->where('id', $item['product_id'])->increment('available_stock', $item['quantity']);
                    }
                }

                $orders->update(['status' => $target->value]);

                return ['id' => $id, 'customer' => $order->customer, 'status' => $target->value, 'items' => $items];
            },
        );
    }
}
