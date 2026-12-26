<?php

namespace App\Shopping\Models;

use App\Models\Calendar;
use Database\Factories\Shopping\StoreFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A store where the household shops (e.g., Kaufland, Lidl, Mega Image).
 *
 * @property int $id
 * @property int $calendar_id
 * @property string $name
 * @property string $color
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builder<static> inCalendar(Calendar|int $calendar)
 */
#[Fillable(['calendar_id', 'name', 'color', 'sort_order'])]
#[UseFactory(StoreFactory::class)]
class Store extends Model
{
    /** @use HasFactory<StoreFactory> */
    use HasFactory;

    /**
     * The table associated with the model.
     */
    protected $table = 'shopping_stores';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    /**
     * Get the household the store belongs to.
     *
     * @return BelongsTo<Calendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    /**
     * Catalog items that prefer this store.
     *
     * @return HasMany<ShoppingItem, $this>
     */
    public function preferredItems(): HasMany
    {
        return $this->hasMany(ShoppingItem::class, 'preferred_store_id');
    }

    /**
     * Active or checked shopping list entries assigned to this store.
     *
     * @return HasMany<ShoppingListEntry, $this>
     */
    public function listEntries(): HasMany
    {
        return $this->hasMany(ShoppingListEntry::class, 'store_id');
    }

    /**
     * Receipts recorded at this store.
     *
     * @return HasMany<Receipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class, 'store_id');
    }

    /**
     * Limit the query to one household's stores.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeInCalendar(Builder $query, Calendar|int $calendar): void
    {
        $query->where('calendar_id', $calendar instanceof Calendar ? $calendar->id : $calendar);
    }
}
