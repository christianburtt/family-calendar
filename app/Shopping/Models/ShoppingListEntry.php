<?php

namespace App\Shopping\Models;

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ShoppingCategory;
use Database\Factories\Shopping\ShoppingListEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An entry on a household's active (or recently checked) shopping list.
 *
 * @property int $id
 * @property int $calendar_id
 * @property int|null $shopping_item_id
 * @property int|null $store_id
 * @property string $name
 * @property ShoppingCategory $category
 * @property string $quantity
 * @property string|null $unit
 * @property string|null $notes
 * @property bool $is_checked
 * @property Carbon|null $checked_at
 * @property int|null $checked_by_id
 * @property int|null $added_by_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builder<static> inCalendar(Calendar|int $calendar)
 */
#[Fillable([
    'calendar_id',
    'shopping_item_id',
    'store_id',
    'name',
    'category',
    'quantity',
    'unit',
    'notes',
    'is_checked',
    'checked_at',
    'checked_by_id',
    'added_by_id',
])]
#[UseFactory(ShoppingListEntryFactory::class)]
class ShoppingListEntry extends Model
{
    /** @use HasFactory<ShoppingListEntryFactory> */
    use HasFactory;

    /**
     * The table associated with the model.
     */
    protected $table = 'shopping_list_entries';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => ShoppingCategory::class,
            'quantity' => 'decimal:2',
            'is_checked' => 'boolean',
            'checked_at' => 'datetime',
        ];
    }

    /**
     * Get the household the entry belongs to.
     *
     * @return BelongsTo<Calendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    /**
     * Get the linked catalog item, if any.
     *
     * @return BelongsTo<ShoppingItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ShoppingItem::class, 'shopping_item_id');
    }

    /**
     * Get the assigned store, if any.
     *
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /**
     * Get the person who added the entry.
     *
     * @return BelongsTo<User, $this>
     */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by_id');
    }

    /**
     * Get the person who checked off the entry.
     *
     * @return BelongsTo<User, $this>
     */
    public function checkedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by_id');
    }

    /**
     * Limit the query to one household's shopping list entries.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeInCalendar(Builder $query, Calendar|int $calendar): void
    {
        $query->where('calendar_id', $calendar instanceof Calendar ? $calendar->id : $calendar);
    }
}
