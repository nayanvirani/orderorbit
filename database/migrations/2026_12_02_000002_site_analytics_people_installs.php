<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Website analytics: page views from a real browser (the page's script answered) are marked, so
 * reports can leave out automated visits that never run JavaScript, as Google Analytics does; and
 * app installs are linked to the website visitor who installed (matched by IP address).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_hits', fn (Blueprint $table) => $table->boolean('verified')->default(false)->after('entry'));
        Schema::table('site_visitors', fn (Blueprint $table) => $table->boolean('verified')->default(false)->after('consent'));
        // Earlier visits: their script answered if they sent time on page, a title or a click.
        DB::table('site_hits')->where(fn ($q) => $q->where('kind', 'event')->orWhereNotNull('duration_ms')->orWhereNotNull('title'))->update(['verified' => true]);
        DB::table('site_visitors')->whereIn('id', DB::table('site_hits')->where('verified', true)->select('site_visitor_id'))->update(['verified' => true]);

        Schema::create('site_installs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('site_visitor_id')->nullable()->constrained('site_visitors')->nullOnDelete();
            $table->string('matched_by', 20)->nullable(); // ip | ip+install-click; null = no website visit found
            $table->string('channel', 24)->nullable();
            $table->string('source', 120)->nullable();
            $table->string('campaign', 120)->nullable();
            $table->string('landing', 255)->nullable();
            $table->string('country', 2)->nullable();
            $table->timestamp('installed_at');
            $table->index('installed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_installs');
        Schema::table('site_hits', fn (Blueprint $table) => $table->dropColumn('verified'));
        Schema::table('site_visitors', fn (Blueprint $table) => $table->dropColumn('verified'));
    }
};
