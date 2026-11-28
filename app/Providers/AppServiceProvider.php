<?php

namespace App\Providers;

use App\Models\Customer;
use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Policies\MasterDataPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('policy.product', fn () => new MasterDataPolicy(
            ['purchasing', 'sales', 'warehouse', 'manager'], ['manager'],
        ));
        $this->app->bind('policy.customer', fn () => new MasterDataPolicy(
            ['sales', 'manager'], ['sales', 'manager'],
        ));
        $this->app->bind('policy.supplier', fn () => new MasterDataPolicy(
            ['purchasing', 'manager'], ['purchasing', 'manager'],
        ));
        $this->app->bind('policy.warehouse', fn () => new MasterDataPolicy(
            ['manager', 'warehouse', 'purchasing'], ['manager'],
        ));
    }

    public function boot(): void
    {
        Gate::policy(Product::class, 'policy.product');
        Gate::policy(Customer::class, 'policy.customer');
        Gate::policy(Supplier::class, 'policy.supplier');
        Gate::policy(Warehouse::class, 'policy.warehouse');

        Gate::define('viewPrices', function (User $user, Order|InventoryDocument|string|null $subject = null): bool {
            $type = is_object($subject) ? $subject->type : $subject;

            return match ($type) {
                'purchase', 'receipt' => $user->hasRole('purchasing', 'manager'),
                'sales', 'shipment' => $user->hasRole('sales', 'manager'),
                default => $user->hasRole('manager'),
            };
        });

        Gate::define('viewStockReports', fn (User $user): bool => $user->hasRole('manager', 'warehouse'));
        Gate::define('exportStockReports', fn (User $user): bool => $user->hasRole('manager', 'warehouse'));
        Gate::define('viewAuditLogs', fn (User $user): bool => $user->hasRole('manager'));
    }
}
