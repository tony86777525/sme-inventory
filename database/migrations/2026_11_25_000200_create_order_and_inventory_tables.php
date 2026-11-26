<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_balances', function (Blueprint $table): void {
            $table->foreignId('product_id')->primary()->constrained();
            $table->decimal('quantity', 15, 3)->default(0);
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 32)->unique();
            $table->string('type', 20);
            $table->string('status', 20);
            $table->date('order_date');
            $table->foreignId('customer_id')->nullable()->constrained();
            $table->foreignId('supplier_id')->nullable()->constrained();
            $table->string('party_name');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->text('close_reason')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->text('void_reason')->nullable();
            $table->timestamps();
            $table->index(['type', 'status', 'order_date']);
        });

        Schema::create('order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->string('product_sku');
            $table->string('product_name');
            $table->string('unit');
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_price', 15, 4);
            $table->decimal('amount', 30, 0);
            $table->decimal('processed_quantity', 15, 3)->default(0);
            $table->decimal('closed_quantity', 15, 3)->nullable();
        });

        Schema::create('inventory_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 32)->unique();
            $table->string('type', 20);
            $table->string('status', 20);
            $table->date('document_date');
            $table->foreignId('order_id')->nullable()->constrained();
            $table->text('reason')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users');
            $table->timestamp('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users');
            $table->foreignId('reversal_of_id')->nullable()->unique()->constrained('inventory_documents');
            $table->timestamps();
            $table->index(['type', 'status', 'document_date'], 'inventory_documents_type_status_date_index');
        });

        Schema::create('inventory_document_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_document_id')->constrained();
            $table->foreignId('order_line_id')->nullable()->constrained();
            $table->foreignId('product_id')->constrained();
            $table->string('product_sku');
            $table->string('product_name');
            $table->string('unit');
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_price', 15, 4)->nullable();
            $table->decimal('amount', 30, 0)->nullable();
        });

        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('inventory_document_line_id')->unique()->constrained();
            $table->decimal('quantity', 15, 3);
            $table->timestamp('posted_at');
            $table->foreignId('user_id')->constrained();
            $table->foreignId('reversal_of_id')->nullable()->unique()->constrained('inventory_movements');
            $table->index(['product_id', 'posted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_document_lines');
        Schema::dropIfExists('inventory_documents');
        Schema::dropIfExists('order_lines');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('stock_balances');
    }
};
