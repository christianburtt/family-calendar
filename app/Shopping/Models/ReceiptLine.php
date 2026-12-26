<?php

namespace App\Shopping\Models;

use App\Models\Calendar;
use App\Shopping\Enums\ShoppingCategory;
use Database\Factories\Shopping\ReceiptLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A single extracted or edited line item on a shopping receipt.
 *
 * @property int $id
 * @property int $calendar_id
 * @property int $shopping_receipt_id
 * @property int|null $shopping_item_id
 * @property int $line_order
 * @property string $raw_name
 * @property string|null $normalized_name
 * @property ShoppingCategory $category
 * @property string $quantity
 * @property string|null $unit
 * @property string|null $unit_price
 * @property string|null $line_total
 * @property bool $is_ignored
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builder<static> inCalendar(Calendar|int $calendar)
 */
#[Fillable([
    'calendar_id',
    'shopping_receipt_id',
    'shopping_item_id',
    'line_order',
    'raw_name',
    'normalized_name',
    'category',
    'quantity',
    'unit',
    'unit_price',
    'line_total',
    'is_ignored',
])]
#[UseFactory(ReceiptLineFactory::class)]
class ReceiptLine extends Model
{
    /** @use HasFactory<ReceiptLineFactory> */
    use HasFactory;

    /**
     * The table associated with the model.
     */
    protected $table = 'shopping_receipt_lines';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'line_order' => 'integer',
            'category' => ShoppingCategory::class,
            'quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'line_total' => 'decimal:2',
            'is_ignored' => 'boolean',
        ];
    }

    /**
     * Get the household the receipt line belongs to.
     *
     * @return BelongsTo<Calendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    /**
     * Get the receipt this line belongs to.
     *
     * @return BelongsTo<Receipt, $this>
     */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class, 'shopping_receipt_id');
    }

    /**
     * Get the linked canonical catalog item, if mapped.
     *
     * @return BelongsTo<ShoppingItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ShoppingItem::class, 'shopping_item_id');
    }

    /**
     * Limit the query to one household's receipt lines.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeInCalendar(Builder $query, Calendar|int $calendar): void
    {
        $query->where('calendar_id', $calendar instanceof Calendar ? $calendar->id : $calendar);
    }
}
