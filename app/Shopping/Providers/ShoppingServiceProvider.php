<?php

namespace App\Shopping\Providers;

use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use App\Shopping\Policies\ShoppingItemPolicy;
use App\Shopping\Policies\ShoppingListEntryPolicy;
use App\Shopping\Policies\StorePolicy;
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
        //
    }

    /**
     * Bootstrap the module.
     */
    public function boot(): void
    {
        Gate::policy(Store::class, StorePolicy::class);
        Gate::policy(ShoppingItem::class, ShoppingItemPolicy::class);
        Gate::policy(ShoppingListEntry::class, ShoppingListEntryPolicy::class);
    }
}
