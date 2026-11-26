<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order downloads: a product document can also show on the customer's order page (customer
 * accounts), with no workflow needed. Files can now be images, ZIPs, ebooks, audio or video
 * (kept in the storage bucket instead of the database), and each document sets how long its
 * download links work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_documents', function (Blueprint $table) {
            $table->boolean('show_on_order_page')->default(false)->after('active');
            $table->string('file_path', 255)->nullable()->after('file_data'); // in the "documents" storage disk
            $table->string('file_mime', 120)->nullable()->after('file_path');
            $table->unsignedSmallInteger('link_days')->default(30)->after('per'); // 0 = as long as the order exists
        });
    }

    public function down(): void
    {
        Schema::table('product_documents', fn (Blueprint $table) => $table->dropColumn(['show_on_order_page', 'file_path', 'file_mime', 'link_days']));
    }
};
