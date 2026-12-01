<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Products and inventory items that changed in Shopify, waiting for the worker to read them (one row
 * each, however many webhooks arrive), so the webhook itself answers without calling Shopify.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10); // product | item
            $table->unsignedBigInteger('shopify_id');
            $table->string('mark', 20);  // new on every webhook: a change that arrives while it's being read isn't lost
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->unique(['store_id', 'kind', 'shopify_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_changes');
    }
};
