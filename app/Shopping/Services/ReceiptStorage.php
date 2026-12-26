<?php

namespace App\Shopping\Services;

use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptFile;
use App\Support\Images\ImageNormaliser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Normalises and stores uploaded receipt photos or PDFs in private storage.
 *
 * Runs synchronously during the upload request while the temporary upload
 * exists, so the queue job can fail and be retried without ever losing scans.
 */
final class ReceiptStorage
{
    public function __construct(private readonly ImageNormaliser $normaliser) {}

    /**
     * Store 1-5 uploaded files for a receipt in page order.
     *
     * @param  list<UploadedFile>  $files
     * @return list<ReceiptFile>
     */
    public function store(Receipt $receipt, array $files): array
    {
        /** @var string|null $disk */
        $disk = config('shopping.disk');
        $storage = Storage::disk($disk);
        $stored = [];

        foreach ($files as $index => $file) {
            $normalised = $this->normaliser->normalise($file);
            $thumbnail = $this->normaliser->thumbnail($file);
            $directory = 'shopping/'.$receipt->calendar_id.'/'.Str::uuid();

            $extension = $normalised?->extension()
                ?? mb_strtolower($file->getClientOriginalExtension() ?: 'bin');

            if ($normalised !== null) {
                $path = $directory.'/original.'.$extension;
                $storage->put($path, $normalised->bytes);
                $bytes = $normalised->bytes;
                $mimeType = $normalised->mimeType;
            } else {
                $path = $storage->putFileAs($directory, $file, 'original.'.$extension);

                if ($path === false) {
                    throw new RuntimeException(__('The file could not be stored.'));
                }

                $bytes = (string) $storage->get($path);
                $mimeType = (string) $file->getMimeType();
            }

            $thumbnailPath = null;

            if ($thumbnail !== null) {
                $thumbnailPath = $directory.'/thumb.jpg';
                $storage->put($thumbnailPath, $thumbnail['bytes']);
            }

            $sha256 = hash('sha256', $bytes);

            $this->detectDuplicate($receipt, $sha256);

            $stored[] = ReceiptFile::create([
                'calendar_id' => $receipt->calendar_id,
                'shopping_receipt_id' => $receipt->id,
                'page_order' => $index + 1,
                'original_name' => $file->getClientOriginalName(),
                'disk' => $disk,
                'path' => $path,
                'mime_type' => $mimeType,
                'size' => strlen($bytes),
                'sha256' => $sha256,
                'thumbnail_path' => $thumbnailPath,
            ]);
        }

        return $stored;
    }

    /**
     * Remove all stored files and thumbnails belonging to a receipt.
     */
    public function delete(Receipt $receipt): void
    {
        $files = $receipt->files()->get();

        foreach ($files as $file) {
            $storage = $file->storage();

            if ($storage->exists($file->path)) {
                $storage->delete($file->path);
            }

            if ($file->thumbnail_path !== null && $storage->exists($file->thumbnail_path)) {
                $storage->delete($file->thumbnail_path);
            }
        }
    }

    /**
     * Flag the receipt when an identical file hash already exists in the same household.
     */
    private function detectDuplicate(Receipt $receipt, string $sha256): void
    {
        if ($receipt->duplicate_of_id !== null) {
            return;
        }

        $earlier = ReceiptFile::query()
            ->inCalendar($receipt->calendar_id)
            ->where('sha256', $sha256)
            ->where('shopping_receipt_id', '!=', $receipt->id)
            ->orderBy('id')
            ->first();

        if ($earlier !== null) {
            $receipt->forceFill(['duplicate_of_id' => $earlier->shopping_receipt_id])->save();
        }
    }
}
