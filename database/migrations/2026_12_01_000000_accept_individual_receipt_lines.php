<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_documents', function (Blueprint $table) {
            $table->unsignedBigInteger('warehouse_id')->nullable()->change();
        });
        Schema::table('inventory_document_lines', function (Blueprint $table) {
            $table->string('receipt_kind', 16)->nullable();
            $table->string('processing_status', 16)->nullable();
            $table->foreignId('supplement_order_line_id')->nullable()->unique()->constrained('order_lines');
        });
        Schema::create('receipt_acceptance_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_acceptance_id')->constrained();
            $table->foreignId('receipt_line_id')->constrained('inventory_document_lines');
            $table->foreignId('order_line_id')->constrained();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('warehouse_id')->constrained();
            $table->decimal('quantity', 15, 3);
            $table->decimal('unit_price', 15, 4);
            $table->decimal('amount', 30, 0);
            $table->string('handling', 16);
            $table->unique(['receipt_acceptance_id', 'receipt_line_id'], 'acceptance_source_unique');
        });
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->index('inventory_document_line_id', 'movement_source_line_index');
            $table->foreignId('receipt_acceptance_line_id')->nullable()->constrained();
        });
        Schema::table('inventory_movements', function (Blueprint $table) {
            $table->dropUnique(['inventory_document_line_id']);
        });

        // Convert earlier postings without touching the balances or creating movements again.
        DB::table('inventory_documents')->where('type', 'receipt')->orderBy('id')->chunkById(100, function ($receipts) {
            foreach ($receipts as $receipt) {
                $lines = DB::table('inventory_document_lines')->where('inventory_document_id', $receipt->id);
                $posted = in_array($receipt->status, ['posted', 'reversed'], true);
                $lines->update(['receipt_kind' => 'normal', 'processing_status' => $posted ? 'processed' : 'pending']);
                if (! $posted) {
                    continue;
                }
                $acceptanceId = $receipt->receipt_acceptance_id
                    ?? DB::table('receipt_acceptances')->where('receipt_id', $receipt->id)->value('id')
                    ?? DB::table('receipt_acceptances')->insertGetId([
                        'number' => 'AC-'.Str::ulid(), 'order_id' => $receipt->order_id,
                        'created_by' => $receipt->created_by, 'accepted_by' => $receipt->posted_by,
                        'accepted_at' => $receipt->posted_at, 'reversed_at' => $receipt->reversed_at,
                    ]);
                foreach ($lines->get() as $line) {
                    $id = DB::table('receipt_acceptance_lines')->insertGetId([
                        'receipt_acceptance_id' => $acceptanceId, 'receipt_line_id' => $line->id,
                        'order_line_id' => $line->order_line_id, 'product_id' => $line->product_id,
                        'warehouse_id' => $receipt->warehouse_id, 'quantity' => $line->quantity,
                        'unit_price' => $line->unit_price, 'amount' => $line->amount, 'handling' => 'normal',
                    ]);
                    $movementId = DB::table('inventory_movements')->where('inventory_document_line_id', $line->id)->value('id');
                    if ($movementId !== null) {
                        DB::table('inventory_movements')->where('id', $movementId)->orWhere('reversal_of_id', $movementId)
                            ->update(['receipt_acceptance_line_id' => $id]);
                    }
                }
            }
        });
        DB::table('inventory_documents')->where('type', 'receipt')->update(['warehouse_id' => null]);
        DB::table('orders')->where('type', 'purchase')->where('status', 'draft')->update(['status' => 'confirmed']);

        Schema::table('inventory_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('receipt_acceptance_id');
        });
        Schema::table('receipt_acceptances', function (Blueprint $table) {
            $table->dropIndex('acceptances_order_review_index');
            $table->dropForeign(['receipt_id']);
            $table->dropUnique(['receipt_id']);
            $table->dropColumn(['receipt_id', 'review_fingerprint', 'comparison']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('supplement_kind');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('明細可跨驗收單及倉別，回復整單驗收時請還原移轉前備份。');
    }
};
