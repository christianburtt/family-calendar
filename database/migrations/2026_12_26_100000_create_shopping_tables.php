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
        Schema::create('shopping_stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('color', 7)->default('#2563eb');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['calendar_id', 'sort_order']);
        });

        Schema::create('shopping_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_id')->constrained()->cascadeOnDelete();
            $table->foreignId('preferred_store_id')->nullable()->constrained('shopping_stores')->nullOnDelete();
            $table->string('name');
            $table->string('category')->default('other');
            $table->decimal('default_quantity', 8, 2)->nullable();
            $table->string('default_unit', 32)->nullable();
            $table->unsignedInteger('restock_interval_days')->nullable();
            $table->text('notes')->nullable();
            $table->string('search_text')->default('');
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['calendar_id', 'category']);
            $table->index(['calendar_id', 'search_text']);
        });

        Schema::create('shopping_list_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shopping_item_id')->nullable()->constrained('shopping_items')->nullOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('shopping_stores')->nullOnDelete();
            $table->string('name');
            $table->string('category')->default('other');
            $table->decimal('quantity', 8, 2)->default(1);
            $table->string('unit', 32)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_checked')->default(false);
            $table->timestamp('checked_at')->nullable();
            $table->foreignId('checked_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('added_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['calendar_id', 'is_checked']);
            $table->index(['calendar_id', 'store_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shopping_list_entries');
        Schema::dropIfExists('shopping_items');
        Schema::dropIfExists('shopping_stores');
    }
};
