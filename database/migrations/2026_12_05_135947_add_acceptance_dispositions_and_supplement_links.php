<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('receipt_acceptance_lines', function (Blueprint $table): void {
            $table->unsignedBigInteger('warehouse_id')->nullable()->change();
            $table->foreignId('supplement_order_id')->nullable()->constrained('orders');
            $table->foreignId('supplement_acceptance_id')->nullable()->constrained('receipt_acceptances');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('receipt_acceptance_lines')->whereNull('warehouse_id')->exists()) {
            throw new RuntimeException('驗收已包含不入庫明細，無法回復強制倉別欄位。');
        }

        Schema::table('receipt_acceptance_lines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('supplement_acceptance_id');
            $table->dropConstrainedForeignId('supplement_order_id');
            $table->unsignedBigInteger('warehouse_id')->nullable(false)->change();
        });
    }
};
