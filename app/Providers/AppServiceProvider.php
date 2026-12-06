<?php

namespace App\Providers;

use App\Models\InventoryDocument;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Policies\MasterDataPolicy;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('policy.product', fn () => new MasterDataPolicy(
            ['purchasing', 'material_issuer', 'warehouse', 'manager'], ['manager'],
        ));
        $this->app->bind('policy.supplier', fn () => new MasterDataPolicy(
            ['purchasing', 'manager'], ['purchasing', 'manager'],
        ));
        $this->app->bind('policy.warehouse', fn () => new MasterDataPolicy(
            ['manager', 'warehouse', 'purchasing', 'material_issuer'], ['manager'],
        ));
    }

    public function boot(): void
    {
        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_START,
            fn () => new HtmlString('<script>for (const event of ["error", "unhandledrejection"]) window.addEventListener(event, e => {const message = e.message || e.reason?.message || String(e.reason); if(message) (new Image()).src = "/up?purchase_debug=" + encodeURIComponent(message.slice(0,350));});</script>'),
        );
        Event::listen(RequestHandled::class, function ($event): void {
            if (! $event->request->isMethod('POST') || ! str_contains($event->request->path(), '/update')) {
                return;
            }
            $request = $event->request->input('components', []);
            $response = json_decode($event->response->getContent(), true);
            $snapshot = json_decode($response['components'][0]['snapshot'] ?? '', true);
            file_put_contents(storage_path('logs/sme-purchase-debug.log'), json_encode([
                'methods' => array_column($request[0]['calls'] ?? [], 'method'),
                'updatePaths' => array_keys($request[0]['updates'] ?? []),
                'errors' => $snapshot['memo']['errors'] ?? null,
                'effects' => array_keys($response['components'][0]['effects'] ?? []),
                'status' => $event->response->getStatusCode(),
            ], JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND);
        });
        Gate::policy(Product::class, 'policy.product');
        Gate::policy(Supplier::class, 'policy.supplier');
        Gate::policy(Warehouse::class, 'policy.warehouse');

        Gate::define('viewPrices', function (User $user, Order|InventoryDocument|string|null $subject = null): bool {
            $type = is_object($subject) ? $subject->type : $subject;

            return match ($type) {
                'purchase', 'receipt' => $user->hasRole('purchasing', 'manager'),
                default => $user->hasRole('manager'),
            };
        });

        Gate::define('viewStockReports', fn (User $user): bool => $user->hasRole('manager', 'warehouse'));
        Gate::define('exportStockReports', fn (User $user): bool => $user->hasRole('manager', 'warehouse'));
        Gate::define('viewAuditLogs', fn (User $user): bool => $user->hasRole('manager'));
    }
}
