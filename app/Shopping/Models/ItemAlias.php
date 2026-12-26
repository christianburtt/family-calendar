<?php

namespace App\Shopping\Models;

use App\Models\Calendar;
use App\Support\TextFolding;
use Database\Factories\Shopping\ItemAliasFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A learned mapping from an abbreviated receipt label to a catalog item.
 *
 * @property int $id
 * @property int $calendar_id
 * @property int $shopping_item_id
 * @property string $raw_text
 * @property string $folded_text
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builder<static> inCalendar(Calendar|int $calendar)
 */
#[Fillable([
    'calendar_id',
    'shopping_item_id',
    'raw_text',
    'folded_text',
])]
#[UseFactory(ItemAliasFactory::class)]
class ItemAlias extends Model
{
    /** @use HasFactory<ItemAliasFactory> */
    use HasFactory;

    /**
     * The table associated with the model.
     */
    protected $table = 'shopping_item_aliases';

    /**
     * Keep the folded alias text in sync when the alias is written.
     */
    protected static function booted(): void
    {
        static::saving(function (ItemAlias $alias): void {
            $alias->folded_text = TextFolding::fold($alias->raw_text);
        });
    }

    /**
     * Get the household the alias belongs to.
     *
     * @return BelongsTo<Calendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    /**
     * Get the canonical catalog item this alias resolves to.
     *
     * @return BelongsTo<ShoppingItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ShoppingItem::class, 'shopping_item_id');
    }

    /**
     * Limit the query to one household's aliases.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeInCalendar(Builder $query, Calendar|int $calendar): void
    {
        $query->where('calendar_id', $calendar instanceof Calendar ? $calendar->id : $calendar);
    }
}
