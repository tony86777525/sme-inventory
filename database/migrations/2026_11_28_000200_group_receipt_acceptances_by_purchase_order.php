<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipt_acceptances', function (Blueprint $table): void {
            $table->foreignId('receipt_id')->nullable()->change();
            $table->foreignId('order_id')->nullable()->constrained('orders');
            $table->string('review_fingerprint', 64)->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->index(['review_fingerprint', 'order_id'], 'acceptances_order_review_index');
        });

        DB::table('receipt_acceptances')->update([
            'order_id' => DB::table('inventory_documents')->select('order_id')
                ->whereColumn('inventory_documents.id', 'receipt_acceptances.receipt_id'),
        ]);

        Schema::table('inventory_documents', function (Blueprint $table): void {
            $table->foreignId('receipt_acceptance_id')->nullable()->constrained('receipt_acceptances');
            $table->index(['type', 'status', 'order_id'], 'inventory_documents_order_receipt_index');
        });
    }

    public function down(): void
    {
        if (DB::table('receipt_acceptances')->whereNull('receipt_id')->exists()) {
            throw new RuntimeException('已建立整單驗收紀錄，請使用移轉前備份復原。');
        }

        Schema::table('inventory_documents', function (Blueprint $table): void {
            $table->dropIndex('inventory_documents_order_receipt_index');
            $table->dropConstrainedForeignId('receipt_acceptance_id');
        });
        Schema::table('receipt_acceptances', function (Blueprint $table): void {
            $table->dropIndex('acceptances_order_review_index');
            $table->dropConstrainedForeignId('order_id');
            $table->dropColumn(['review_fingerprint', 'reversed_at']);
            $table->unsignedBigInteger('receipt_id')->nullable(false)->change();
        });
    }
};
