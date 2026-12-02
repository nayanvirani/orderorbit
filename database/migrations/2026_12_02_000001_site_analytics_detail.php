<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Website analytics, Google Analytics-style detail: region and city, screen, time zone and
 * browser and system versions for visitors; channel, page title, scroll depth and whether the
 * page opened the visit for page views.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_visitors', function (Blueprint $table) {
            $table->string('region', 80)->nullable()->after('country');
            $table->string('city', 80)->nullable()->after('region');
            $table->string('timezone', 60)->nullable()->after('language');
            $table->string('screen', 16)->nullable()->after('timezone');
            $table->string('browser_version', 20)->nullable()->after('browser');
            $table->string('os_version', 20)->nullable()->after('os');
            $table->string('first_channel', 24)->nullable()->after('first_source');
        });
        Schema::table('site_hits', function (Blueprint $table) {
            $table->string('channel', 24)->nullable()->after('campaign');
            $table->string('region', 80)->nullable()->after('country');
            $table->string('city', 80)->nullable()->after('region');
            $table->string('title', 200)->nullable()->after('path');
            $table->unsignedTinyInteger('scroll_pct')->nullable()->after('duration_ms');
            $table->boolean('entry')->default(false)->after('kind');
            $table->index(['session_key', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('site_hits', function (Blueprint $table) {
            $table->dropIndex(['session_key', 'created_at']);
            $table->dropColumn(['channel', 'region', 'city', 'title', 'scroll_pct', 'entry']);
        });
        Schema::table('site_visitors', fn (Blueprint $table) => $table->dropColumn(['region', 'city', 'timezone', 'screen', 'browser_version', 'os_version', 'first_channel']));
    }
};
