<?php

namespace App\Shopping\Models;

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ReceiptStatus;
use Database\Factories\Shopping\ReceiptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A scanned or uploaded household supermarket receipt and its extracted lines.
 *
 * @property int $id
 * @property int $calendar_id
 * @property int|null $store_id
 * @property string|null $store_name_raw
 * @property Carbon|null $purchased_at
 * @property string $currency
 * @property string|null $total_amount
 * @property ReceiptStatus $status
 * @property int $revision
 * @property string|null $ocr_text
 * @property string|null $ocr_error
 * @property string|null $ocr_model
 * @property string|null $extractor_model
 * @property int|null $uploaded_by_id
 * @property int|null $confirmed_by_id
 * @property Carbon|null $confirmed_at
 * @property int|null $duplicate_of_id
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builder<static> inCalendar(Calendar|int $calendar)
 */
#[Fillable([
    'calendar_id',
    'store_id',
    'store_name_raw',
    'purchased_at',
    'currency',
    'total_amount',
    'status',
    'ocr_text',
    'ocr_error',
    'ocr_model',
    'extractor_model',
    'uploaded_by_id',
    'confirmed_by_id',
    'confirmed_at',
    'duplicate_of_id',
    'notes',
])]
#[UseFactory(ReceiptFactory::class)]
class Receipt extends Model
{
    /** @use HasFactory<ReceiptFactory> */
    use HasFactory;

    /**
     * The table associated with the model.
     */
    protected $table = 'shopping_receipts';

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'revision' => 1,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purchased_at' => 'date',
            'total_amount' => 'decimal:2',
            'status' => ReceiptStatus::class,
            'revision' => 'integer',
            'confirmed_at' => 'datetime',
        ];
    }

    /**
     * Get the household the receipt belongs to.
     *
     * @return BelongsTo<Calendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    /**
     * Get the matched store for this receipt, if any.
     *
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /**
     * Get the person who uploaded the receipt.
     *
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }

    /**
     * Get the person who confirmed the receipt.
     *
     * @return BelongsTo<User, $this>
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_id');
    }

    /**
     * Get the earlier receipt this upload duplicates, if any.
     *
     * @return BelongsTo<self, $this>
     */
    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'duplicate_of_id');
    }

    /**
     * Get the uploaded receipt photos or PDFs in page order.
     *
     * @return HasMany<ReceiptFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(ReceiptFile::class, 'shopping_receipt_id')->orderBy('page_order');
    }

    /**
     * Get the extracted or edited line items in display order.
     *
     * @return HasMany<ReceiptLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(ReceiptLine::class, 'shopping_receipt_id')->orderBy('line_order');
    }

    /**
     * Limit the query to one household's receipts.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeInCalendar(Builder $query, Calendar|int $calendar): void
    {
        $query->where('calendar_id', $calendar instanceof Calendar ? $calendar->id : $calendar);
    }
}
