<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order progress (one tracker per store, shown on every order's page) and order files (documents
 * the merchant adds to each item of an order, seen only by that order's customer).
 */
return new class extends Migration
{
    public function up(): void
    {
        // One row per store: the tracker's steps and texts, and the order files' texts and switches.
        Schema::create('order_page_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('progress')->nullable();
            $table->json('files')->nullable();
            $table->timestamps();
        });

        // The kinds of file a store gives customers: Warranty card, IGI certificate…
        Schema::create('order_file_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('accepts', 20)->default('pdf,image'); // pdf | image | pdf,image
            $table->boolean('notify')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->index(['store_id', 'position']);
        });

        // An order that has (or had) files: who it belongs to, so only they can see them.
        Schema::create('order_file_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('order_id', 40); // numeric Shopify id
            $table->string('order_name', 40);
            $table->string('name_key', 40); // "1042": the name without # and spaces, for guest lookups
            $table->string('customer_id', 40)->nullable(); // numeric Shopify id
            $table->text('email')->nullable(); // encrypted
            $table->string('email_hash', 64)->nullable();
            $table->text('status_url')->nullable();
            $table->json('lines')->nullable(); // [{id, title, variant, quantity, image}]
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'order_id']);
            $table->index(['store_id', 'name_key']);
        });

        Schema::create('order_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_file_order_id')->constrained()->cascadeOnDelete();
            $table->string('line_id', 40); // numeric line item id
            $table->foreignId('order_file_type_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type_name', 80); // kept if the type is removed later
            $table->string('file_name', 160);
            $table->unsignedInteger('file_size');
            $table->string('file_mime', 60);
            $table->string('file_path', 255)->nullable(); // in the "documents" storage disk
            $table->longText('file_data')->nullable(); // base64, when there is no storage bucket
            $table->string('added_by', 190)->nullable();
            $table->boolean('notified')->default(false);
            $table->timestamps();
            $table->index(['order_file_order_id', 'line_id']);
        });

        Schema::create('order_file_downloads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_file_id')->constrained()->cascadeOnDelete();
            $table->string('via', 10); // account | guest
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['store_id', 'created_at']);
        });

        // 6-digit codes emailed to a guest before they can see an order's files.
        Schema::create('order_file_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_file_order_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['order_file_order_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_file_codes');
        Schema::dropIfExists('order_file_downloads');
        Schema::dropIfExists('order_files');
        Schema::dropIfExists('order_file_orders');
        Schema::dropIfExists('order_file_types');
        Schema::dropIfExists('order_page_settings');
    }
};
