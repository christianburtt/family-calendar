<?php

namespace App\Shopping\Models;

use App\Models\Calendar;
use Database\Factories\Shopping\ReceiptFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One uploaded photo or PDF page belonging to a shopping receipt.
 *
 * @property int $id
 * @property int $calendar_id
 * @property int $shopping_receipt_id
 * @property int $page_order
 * @property string $original_name
 * @property string|null $disk
 * @property string $path
 * @property string $mime_type
 * @property int $size
 * @property string $sha256
 * @property string|null $thumbnail_path
 * @property string|null $ocr_markdown
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builder<static> inCalendar(Calendar|int $calendar)
 */
#[Fillable([
    'calendar_id',
    'shopping_receipt_id',
    'page_order',
    'original_name',
    'disk',
    'path',
    'mime_type',
    'size',
    'sha256',
    'thumbnail_path',
    'ocr_markdown',
])]
#[UseFactory(ReceiptFileFactory::class)]
class ReceiptFile extends Model
{
    /** @use HasFactory<ReceiptFileFactory> */
    use HasFactory;

    /**
     * The table associated with the model.
     */
    protected $table = 'shopping_receipt_files';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'page_order' => 'integer',
            'size' => 'integer',
        ];
    }

    /**
     * Get the household the file belongs to.
     *
     * @return BelongsTo<Calendar, $this>
     */
    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class);
    }

    /**
     * Get the receipt this file belongs to.
     *
     * @return BelongsTo<Receipt, $this>
     */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class, 'shopping_receipt_id');
    }

    /**
     * Whether the file is a PDF rather than a photograph.
     */
    public function isPdf(): bool
    {
        return $this->mime_type === 'application/pdf';
    }

    /**
     * The storage disk the file lives on.
     *
     * A null disk means the environment's default, which is how Laravel Cloud
     * attaches a private bucket.
     */
    public function storage(): FilesystemAdapter
    {
        return Storage::disk($this->disk);
    }

    /**
     * Limit the query to one household's receipt files.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeInCalendar(Builder $query, Calendar|int $calendar): void
    {
        $query->where('calendar_id', $calendar instanceof Calendar ? $calendar->id : $calendar);
    }
}
