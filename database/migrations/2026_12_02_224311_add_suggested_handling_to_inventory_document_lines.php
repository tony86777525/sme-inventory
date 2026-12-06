<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_document_lines', function (Blueprint $table): void {
            $table->string('suggested_handling', 16)->nullable();
        });

        DB::table('inventory_document_lines')
            ->whereIn('inventory_document_id', DB::table('inventory_documents')->select('id')->where('type', 'receipt'))
            ->update(['suggested_handling' => DB::raw("CASE WHEN receipt_kind = 'gift' THEN 'gift' WHEN receipt_kind = 'defer' THEN 'defer' ELSE 'normal' END")]);
    }

    public function down(): void
    {
        Schema::table('inventory_document_lines', function (Blueprint $table): void {
            $table->dropColumn('suggested_handling');
        });
    }
};
