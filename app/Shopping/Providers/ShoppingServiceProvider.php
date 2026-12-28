<?php

namespace App\Shopping\Providers;

use App\Shopping\Extraction\ReceiptExtractorManager;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use App\Shopping\Ocr\ReceiptOcrManager;
use App\Shopping\Planner\TripPlannerManager;
use App\Shopping\Policies\ReceiptPolicy;
use App\Shopping\Policies\ShoppingItemPolicy;
use App\Shopping\Policies\ShoppingListEntryPolicy;
use App\Shopping\Policies\StorePolicy;
use App\Shopping\Services\ConfirmShoppingReceipt;
use App\Shopping\Services\ReceiptItemMatcher;
use App\Shopping\Services\ReceiptStorage;
use App\Shopping\Services\ReplenishmentCadenceService;
use App\Shopping\Services\ShoppingInsightsService;
use App\Support\Images\ImageNormaliser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the shopping module into the application.
 */
class ShoppingServiceProvider extends ServiceProvider
{
    /**
     * Register the module's services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(config_path('shopping.php'), 'shopping');

        $this->app->singleton(ReceiptOcrManager::class, fn ($app): ReceiptOcrManager => new ReceiptOcrManager($app));
        $this->app->singleton(ReceiptExtractorManager::class, fn ($app): ReceiptExtractorManager => new ReceiptExtractorManager($app));
        $this->app->singleton(ImageNormaliser::class);
        $this->app->singleton(ReceiptStorage::class);
        $this->app->singleton(ReceiptItemMatcher::class);
        $this->app->singleton(ConfirmShoppingReceipt::class);
        $this->app->singleton(ShoppingInsightsService::class);
        $this->app->singleton(ReplenishmentCadenceService::class);
        $this->app->singleton(TripPlannerManager::class, fn ($app): TripPlannerManager => new TripPlannerManager($app));
    }

    /**
     * Bootstrap the module.
     */
    public function boot(): void
    {
        Gate::policy(Store::class, StorePolicy::class);
        Gate::policy(ShoppingItem::class, ShoppingItemPolicy::class);
        Gate::policy(ShoppingListEntry::class, ShoppingListEntryPolicy::class);
        Gate::policy(Receipt::class, ReceiptPolicy::class);
    }
}
