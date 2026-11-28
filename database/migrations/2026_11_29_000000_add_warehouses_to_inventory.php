<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $defaultId = DB::table('warehouses')->insertGetId([
            'code' => 'DEFAULT',
            'name' => '預設倉',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach (['inventory_documents', 'inventory_movements'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->foreignId('warehouse_id')->nullable();
            });
            DB::table($tableName)->update(['warehouse_id' => $defaultId]);
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedBigInteger('warehouse_id')->nullable(false)->change();
                $table->index('warehouse_id');
                $table->foreign('warehouse_id')->references('id')->on('warehouses');
            });
        }

        Schema::create('warehouse_stock_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('warehouse_id')->constrained();
            $table->decimal('quantity', 15, 3)->default(0);
            $table->unique(['warehouse_id', 'product_id']);
        });
        DB::table('warehouse_stock_balances')->insertUsing(
            ['product_id', 'warehouse_id', 'quantity'],
            DB::table('stock_balances')->select('product_id')->selectRaw('? as warehouse_id', [$defaultId])->addSelect('quantity'),
        );
        Schema::drop('stock_balances');
        Schema::rename('warehouse_stock_balances', 'stock_balances');
    }

    public function down(): void
    {
        $defaultId = DB::table('warehouses')->where('code', 'DEFAULT')->value('id');
        if (DB::table('inventory_documents')->where('warehouse_id', '!=', $defaultId)->exists()
            || DB::table('inventory_movements')->where('warehouse_id', '!=', $defaultId)->exists()
            || DB::table('stock_balances')->where('warehouse_id', '!=', $defaultId)->where('quantity', '!=', 0)->exists()) {
            throw new RuntimeException('已有分倉庫存或單據，無法直接回復單倉。');
        }

        Schema::create('legacy_stock_balances', function (Blueprint $table): void {
            $table->foreignId('product_id')->primary()->constrained();
            $table->decimal('quantity', 15, 3)->default(0);
        });
        DB::table('legacy_stock_balances')->insertUsing(
            ['product_id', 'quantity'],
            DB::table('stock_balances')->where('warehouse_id', $defaultId)->select('product_id', 'quantity'),
        );
        Schema::drop('stock_balances');
        Schema::rename('legacy_stock_balances', 'stock_balances');

        foreach (['inventory_movements', 'inventory_documents'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropForeign(['warehouse_id']);
            });
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropIndex(['warehouse_id']);
                $table->dropColumn('warehouse_id');
            });
        }

        Schema::drop('warehouses');
    }
};
