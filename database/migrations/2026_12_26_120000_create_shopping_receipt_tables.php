<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('shopping_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('shopping_stores')->nullOnDelete();
            $table->string('store_name_raw')->nullable();
            $table->date('purchased_at')->nullable();
            $table->string('currency', 3)->default('RON');
            $table->decimal('total_amount', 10, 2)->nullable();
            $table->string('status')->default('pending');
            $table->unsignedInteger('revision')->default(1);
            $table->longText('ocr_text')->nullable();
            $table->text('ocr_error')->nullable();
            $table->string('ocr_model')->nullable();
            $table->string('extractor_model')->nullable();
            $table->foreignId('uploaded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('duplicate_of_id')->nullable()->constrained('shopping_receipts')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['calendar_id', 'status']);
            $table->index(['calendar_id', 'purchased_at']);
            $table->index(['calendar_id', 'store_id']);
        });

        Schema::create('shopping_receipt_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shopping_receipt_id')->constrained('shopping_receipts')->cascadeOnDelete();
            $table->unsignedInteger('page_order')->default(1);
            $table->string('original_name');
            $table->string('disk')->nullable();
            $table->string('path');
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->string('sha256', 64);
            $table->string('thumbnail_path')->nullable();
            $table->longText('ocr_markdown')->nullable();
            $table->timestamps();

            $table->index(['calendar_id', 'sha256']);
            $table->index(['shopping_receipt_id', 'page_order']);
        });

        Schema::create('shopping_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shopping_receipt_id')->constrained('shopping_receipts')->cascadeOnDelete();
            $table->foreignId('shopping_item_id')->nullable()->constrained('shopping_items')->nullOnDelete();
            $table->unsignedInteger('line_order')->default(0);
            $table->string('raw_name');
            $table->string('normalized_name')->nullable();
            $table->string('category')->default('other');
            $table->decimal('quantity', 8, 3)->default(1);
            $table->string('unit', 32)->nullable();
            $table->decimal('unit_price', 10, 2)->nullable();
            $table->decimal('line_total', 10, 2)->nullable();
            $table->boolean('is_ignored')->default(false);
            $table->timestamps();

            $table->index(['shopping_receipt_id', 'line_order']);
            $table->index(['calendar_id', 'shopping_item_id']);
        });

        Schema::create('shopping_item_aliases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shopping_item_id')->constrained('shopping_items')->cascadeOnDelete();
            $table->string('raw_text');
            $table->string('folded_text');
            $table->timestamps();

            $table->unique(['calendar_id', 'folded_text']);
            $table->index(['calendar_id', 'shopping_item_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shopping_item_aliases');
        Schema::dropIfExists('shopping_receipt_lines');
        Schema::dropIfExists('shopping_receipt_files');
        Schema::dropIfExists('shopping_receipts');
    }
};
