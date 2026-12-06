<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('production_products', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 100)->unique();
            $table->string('name');
            $table->string('unit', 50);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('production_recipe_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('production_product_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->decimal('quantity', 15, 3);
            $table->unique(['production_product_id', 'product_id'], 'recipe_product_unique');
        });
        Schema::create('manufacturing_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('number')->unique();
            $table->string('status', 20)->default('draft');
            $table->date('document_date');
            $table->foreignId('production_product_id')->constrained();
            $table->string('production_code', 100);
            $table->string('production_name');
            $table->string('production_unit', 50);
            $table->decimal('quantity', 15, 3);
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->index(['status', 'document_date']);
        });
        Schema::create('manufacturing_order_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('manufacturing_order_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->string('product_sku');
            $table->string('product_name');
            $table->string('unit', 50);
            $table->decimal('quantity', 15, 3);
            $table->unique(['manufacturing_order_id', 'product_id'], 'manufacturing_product_unique');
        });
        Schema::create('material_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('number')->unique();
            $table->string('type', 16);
            $table->string('status', 20)->default('draft');
            $table->date('document_date');
            $table->foreignId('manufacturing_order_id')->nullable()->constrained();
            $table->foreignId('return_of_id')->nullable()->constrained('material_documents');
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users');
            $table->text('returned_reason')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();
            $table->index(['type', 'status', 'document_date']);
        });
        Schema::create('material_document_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('material_document_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('warehouse_id')->constrained();
            $table->foreignId('issue_line_id')->nullable()->constrained('material_document_lines');
            $table->string('product_sku');
            $table->string('product_name');
            $table->string('unit', 50);
            $table->decimal('quantity', 15, 3);
        });
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->unsignedBigInteger('inventory_document_line_id')->nullable()->change();
            $table->foreignId('material_document_line_id')->nullable()->unique()->constrained();
        });
    }

    public function down(): void
    {
        if (DB::table('inventory_movements')->whereNotNull('material_document_line_id')->exists()) {
            throw new RuntimeException('已有領退料庫存異動，請先保存資料後再還原。');
        }
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('material_document_line_id');
        });
        Schema::dropIfExists('material_document_lines');
        Schema::dropIfExists('material_documents');
        Schema::dropIfExists('manufacturing_order_lines');
        Schema::dropIfExists('manufacturing_orders');
        Schema::dropIfExists('production_recipe_lines');
        Schema::dropIfExists('production_products');
    }
};
