<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

final class OrderWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    public function test_creating_an_order_reserves_each_item_and_confirmation_keeps_stock_unchanged(): void
    {
        $this->createOrder()->assertCreated()->assertExactJson(['data' => [
            'id' => 1,
            'customer' => 'Ada Finch',
            'status' => 'pending',
            'items' => [
                ['product_id' => 1, 'quantity' => 2],
                ['product_id' => 2, 'quantity' => 1],
            ],
        ]]);

        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'pending']);
        $this->assertDatabaseCount('order_items', 2);
        $this->assertStock(8, 2);

        $this->operation('confirm', 'confirm-1')->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertStock(8, 2);
    }

    public function test_failed_stock_reservation_rolls_back_an_earlier_decrement_and_releases_the_key(): void
    {
        $this->createOrder(items: [
            ['product_id' => 1, 'quantity' => 2],
            ['product_id' => 2, 'quantity' => 4],
        ])->assertConflict()->assertJsonPath('error.code', 'insufficient_stock');

        $this->assertStock(10, 3);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('order_operations', 0);

        $this->createOrder()->assertCreated();
        $this->assertStock(8, 2);
    }

    #[DataProvider('cancellableStates')]
    public function test_cancellation_restores_stock_once_and_replays_the_response(bool $confirmFirst): void
    {
        $this->createOrder()->assertCreated();

        if ($confirmFirst) {
            $this->operation('confirm', 'confirm-1')->assertOk();
        }

        $cancelled = $this->operation('cancel', 'cancel-1')->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->operation('cancel', 'cancel-1')->assertOk()->assertExactJson($cancelled->json());
        $this->operation('cancel', 'cancel-again')->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
        $this->operation('confirm', 'confirm-after-cancel')->assertConflict()->assertJsonPath('error.code', 'invalid_transition');

        $this->assertStock(10, 3);
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'cancelled']);
        $this->assertDatabaseCount('order_operations', $confirmFirst ? 3 : 2);
    }

    public static function cancellableStates(): array
    {
        return ['pending' => [false], 'confirmed' => [true]];
    }

    public function test_a_second_confirmation_with_a_new_key_is_invalid(): void
    {
        $this->createOrder()->assertCreated();
        $response = $this->operation('confirm', 'confirm-1')->assertOk();
        $this->operation('confirm', 'confirm-1')->assertOk()->assertExactJson($response->json());
        $this->operation('confirm', 'confirm-2')->assertConflict()->assertJsonPath('error.code', 'invalid_transition');
    }

    public function test_reordered_items_replay_the_original_creation_even_after_a_transition(): void
    {
        $original = $this->createOrder()->assertCreated();
        $this->operation('confirm', 'confirm-1')->assertOk();

        $this->createOrder(items: [
            ['product_id' => 2, 'quantity' => 1],
            ['product_id' => 1, 'quantity' => 2],
        ])->assertCreated()->assertExactJson($original->json());

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 2);
        $this->assertStock(8, 2);
    }

    public function test_same_key_with_different_payload_or_operation_conflicts(): void
    {
        $this->createOrder()->assertCreated();
        $this->createOrder(items: [['product_id' => 1, 'quantity' => 3]])
            ->assertConflict()->assertJsonPath('error.code', 'idempotency_conflict');
        $this->operation('cancel', 'create-1')->assertConflict()->assertJsonPath('error.code', 'idempotency_conflict');

        $this->assertStock(8, 2);
        $this->assertDatabaseHas('orders', ['id' => 1, 'status' => 'pending']);
    }

    public function test_missing_products_and_orders_have_consistent_errors(): void
    {
        $this->createOrder(items: [['product_id' => 99, 'quantity' => 1]])
            ->assertNotFound()->assertJsonPath('error.code', 'product_not_found');
        $this->postJson('/api/orders/99/cancel', [], ['Idempotency-Key' => 'missing'])
            ->assertNotFound()->assertJsonPath('error.code', 'order_not_found');

        $this->assertDatabaseCount('order_operations', 0);
    }

    public function test_invalid_items_and_missing_header_are_rejected_before_writing(): void
    {
        $this->post('/api/orders', [
            'idempotency_key' => 'body-keys-are-not-accepted',
            'customer' => 'Ada Finch',
            'items' => [['product_id' => 1, 'quantity' => 0], ['product_id' => 1, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_request')->assertJsonStructure([
            'error' => ['fields' => ['idempotency_key', 'items.0.quantity', 'items.1.product_id']],
        ]);

        $this->operation('cancel', 'invalid key')->assertUnprocessable()->assertJsonPath('error.code', 'invalid_request');
        $this->assertStock(10, 3);
        $this->assertDatabaseCount('order_operations', 0);
    }

    public function test_creation_rejects_coercible_item_values_and_query_only_payloads(): void
    {
        $this->createOrder(items: [['product_id' => true, 'quantity' => 1.5]])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['fields' => ['items.0.product_id', 'items.0.quantity']]]);

        $this->postJson('/api/orders?customer=Query-only&items[0][product_id]=1&items[0][quantity]=1', [],
            ['Idempotency-Key' => 'query-only'])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['fields' => ['customer', 'items']]]);

        $this->assertStock(10, 3);
        $this->assertDatabaseCount('order_operations', 0);
    }

    private function createOrder(string $key = 'create-1', ?array $items = null): TestResponse
    {
        return $this->postJson('/api/orders', [
            'customer' => 'Ada Finch',
            'items' => $items ?? [['product_id' => 1, 'quantity' => 2], ['product_id' => 2, 'quantity' => 1]],
        ], ['Idempotency-Key' => $key]);
    }

    private function operation(string $action, string $key): TestResponse
    {
        return $this->postJson("/api/orders/1/{$action}", [], ['Idempotency-Key' => $key]);
    }

    private function assertStock(int $first, int $second): void
    {
        $this->assertDatabaseHas('products', ['id' => 1, 'available_stock' => $first]);
        $this->assertDatabaseHas('products', ['id' => 2, 'available_stock' => $second]);
    }
}
