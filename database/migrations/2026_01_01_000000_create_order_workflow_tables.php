<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedInteger('available_stock');
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('customer', 100);
            $table->string('status', 20);
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->primary(['order_id', 'product_id']);
        });

        Schema::create('order_operations', function (Blueprint $table): void {
            $table->char('key_hash', 64)->primary();
            $table->char('fingerprint', 64);
            $table->json('response')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_operations');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('products');
    }
};
