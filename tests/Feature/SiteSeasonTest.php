<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SiteSeasonTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_christmas_look_shows_only_in_preview_until_switched_on(): void
    {
        $this->get('/')->assertOk()->assertDontSee('xmas-ribbon', false);

        $preview = $this->get('/?season=christmas')->assertOk()->assertSee('xmas-ribbon', false)->assertSee('Preview, only you see this');
        $cookie = collect($preview->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'oo_site_season');
        $this->assertNotNull($cookie, 'Kept while browsing');
        $this->get('/?season=off')->assertOk()->assertDontSee('xmas-ribbon', false);

        DB::table('platform_settings')->insert(['key' => 'site_season', 'value' => json_encode('christmas'), 'created_at' => now(), 'updated_at' => now()]);
        cache()->forget('site-season');
        $this->get('/pricing')->assertOk()->assertSee('xmas-ribbon', false)->assertDontSee('Preview, only you see this');
    }
}
