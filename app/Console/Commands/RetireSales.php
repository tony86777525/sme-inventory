<?php

namespace App\Console\Commands;

use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\Role;
use App\Models\StockBalance;
use App\Services\DocumentValues;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RetireSales extends Command
{
    protected $signature = 'inventory:retire-sales {--apply : 清除舊銷售資料，預設僅列出筆數}';

    protected $description = '清除舊銷售、出貨及客戶資料，重新核對庫存，保留帳號與其他業務資料';

    public function handle(): int
    {
        $sales = DB::table('orders')->where('type', 'sales')->pluck('id');
        $shipmentIds = DB::table('inventory_documents')->where('type', 'shipment')->orWhereIn('order_id', $sales)->pluck('id');
        $this->table(['資料', '筆數'], [
            ['銷售訂單', $sales->count()], ['出貨單', $shipmentIds->count()],
            ['客戶', DB::table('customers')->count()], ['帳號（保留）', DB::table('users')->count()],
        ]);
        if (! $this->option('apply')) {
            return self::SUCCESS;
        }

        DB::transaction(function (): void {
            $sales = DB::table('orders')->where('type', 'sales')->orderBy('id')->lockForUpdate()->pluck('id');
            $documentIds = DB::table('inventory_documents')->where('type', 'shipment')->orWhereIn('order_id', $sales)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $allIds = $documentIds->merge(DB::table('inventory_documents')->whereIn('reversal_of_id', $documentIds)->pluck('id'))->unique();
            $lineIds = DB::table('inventory_document_lines')->whereIn('inventory_document_id', $allIds)->pluck('id');
            $movements = DB::table('inventory_movements')->whereIn('inventory_document_line_id', $lineIds)->orderBy('id')->lockForUpdate()->get();
            $keys = $movements->unique(fn ($row) => $row->warehouse_id.':'.$row->product_id)->sortBy(fn ($row) => sprintf('%020d:%020d', $row->warehouse_id, $row->product_id));
            $balances = [];
            foreach ($keys as $key) {
                $balances[$key->warehouse_id.':'.$key->product_id] = StockBalance::query()->where('warehouse_id', $key->warehouse_id)->where('product_id', $key->product_id)->lockForUpdate()->firstOrFail();
            }
            DB::table('inventory_movements')->whereIn('id', $movements->pluck('id'))->update(['reversal_of_id' => null]);
            DB::table('inventory_movements')->whereIn('id', $movements->pluck('id'))->delete();
            DB::table('audit_logs')->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('auditable_type', Order::class)->whereIn('auditable_id', $sales))
                ->orWhere(fn ($q) => $q->where('auditable_type', InventoryDocument::class)->whereIn('auditable_id', $allIds))
                ->orWhere('auditable_type', 'App\\Models\\Customer'))->delete();
            DB::table('inventory_document_lines')->whereIn('id', $lineIds)->delete();
            DB::table('inventory_documents')->whereIn('id', $allIds)->update(['reversal_of_id' => null]);
            DB::table('inventory_documents')->whereIn('id', $allIds)->delete();
            DB::table('order_lines')->whereIn('order_id', $sales)->delete();
            DB::table('orders')->whereIn('id', $sales)->delete();
            DB::table('customers')->delete();
            $role = Role::query()->where('key', 'sales')->lockForUpdate()->first();
            if ($role) {
                $role->users()->detach();
                $role->delete();
            }
            Role::query()->updateOrCreate(['key' => 'material_issuer'], ['name' => '領料']);
            foreach ($keys as $key) {
                $removed = $movements->filter(fn ($row): bool => $row->warehouse_id === $key->warehouse_id && $row->product_id === $key->product_id)
                    ->reduce(fn (string $sum, $row): string => bcadd($sum, $row->quantity, 3), '0.000');
                $balance = $balances[$key->warehouse_id.':'.$key->product_id];
                $quantity = bcsub($balance->quantity, $removed, 3);
                if (bccomp($quantity, '0', 3) < 0 || bccomp($quantity, DocumentValues::MAX_QUANTITY, 3) > 0) {
                    throw new RuntimeException('清理後庫存超出可儲存範圍，已取消清理，請先核對庫存。');
                }
                StockBalance::query()->where('warehouse_id', $key->warehouse_id)->where('product_id', $key->product_id)->update(['quantity' => $quantity]);
            }
        }, 5);
        $this->components->info('舊銷售資料已清除；帳號、採購及其他主檔保留，領料角色已建立。');

        return self::SUCCESS;
    }
}
