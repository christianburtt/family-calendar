<?php

namespace App\Shopping\Models;

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ShoppingCategory;
use App\Support\TextFolding;
use Database\Factories\Shopping\ShoppingItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A canonical household item in the shopping catalog.
 *
 * @property int $id
 * @property int $calendar_id
 * @property int|null $preferred_store_id
 * @property string $name
 * @property ShoppingCategory $category
 * @property string|null $default_quantity
 * @property string|null $default_unit
 * @property int|null $restock_interval_days
 * @property Carbon|null $snoozed_until
 * @property string|null $notes
 * @property string $search_text
 * @property int|null $created_by_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builder<static> inCalendar(Calendar|int $calendar)
 */
#[Fillable([
    'calendar_id',
    'preferred_store_id',
    'name',
    'category',
    'default_quantity',
    'default_unit',
    'restock_interval_days',
    'snoozed_until',
    'notes',
    'created_by_id',
])]
#[UseFactory(ShoppingItemFactory::class)]
class ShoppingItem extends Model
{
    /** @use HasFactory<ShoppingItemFactory> */
    use HasFactory;

    /**
     * The table associated with the model.
     */
    protected $table = 'shopping_items';

    /**
     * Keep the folded search column in sync when the item is written.
     */
    protected static function booted(): void
    {
        static::saving(function (ShoppingItem $item): void {
            $item->search_text = TextFolding::foldAll([$item->name, $item->notes]);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => ShoppingCategory::class,
            'default_quantity' => 'decimal:2',
            'restock_interval_days' => 'integer',
            'snoozed_until' => 'datetime',
        ];
    }

    /**
     * Get the household the item belongs to.
     *
     * @return BelongsTo<Calendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    /**
     * Get the preferred store for this item.
     *
     * @return BelongsTo<Store, $this>
     */
    public function preferredStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'preferred_store_id');
    }

    /**
     * Get the person who created the catalog item.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    /**
     * Get shopping list entries linked to this catalog item.
     *
     * @return HasMany<ShoppingListEntry, $this>
     */
    public function listEntries(): HasMany
    {
        return $this->hasMany(ShoppingListEntry::class, 'shopping_item_id');
    }

    /**
     * Get learned receipt aliases that resolve to this catalog item.
     *
     * @return HasMany<ItemAlias, $this>
     */
    public function aliases(): HasMany
    {
        return $this->hasMany(ItemAlias::class, 'shopping_item_id');
    }

    /**
     * Get receipt lines mapped to this catalog item.
     *
     * @return HasMany<ReceiptLine, $this>
     */
    public function receiptLines(): HasMany
    {
        return $this->hasMany(ReceiptLine::class, 'shopping_item_id');
    }

    /**
     * Determine whether replenishment suggestions for this item are currently snoozed.
     */
    public function isSnoozed(?Carbon $now = null): bool
    {
        return $this->snoozed_until !== null
            && $this->snoozed_until->isAfter($now ?? Carbon::now());
    }

    /**
     * Limit the query to one household's catalog items.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeInCalendar(Builder $query, Calendar|int $calendar): void
    {
        $query->where('calendar_id', $calendar instanceof Calendar ? $calendar->id : $calendar);
    }
}
