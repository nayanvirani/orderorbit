<?php

namespace Tests\Feature;

use App\Support\SiteSeason;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SiteSeasonTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_look_has_its_styles_and_bar(): void
    {
        $this->assertCount(14, SiteSeason::looks());
        foreach (SiteSeason::looks() as $key => $look) {
            $this->assertFileExists(public_path("css/seasons/{$key}.css"));
            $this->assertArrayHasKey($look['festival'], SiteSeason::FESTIVALS);
            $this->assertNotSame('', $look['text']);
            $this->assertCount(6, $look['particles']);
            $this->get("/?season={$key}")->assertOk()->assertSee("css/seasons/{$key}.css", false)->assertSee($look['text']);
        }
    }

    public function test_a_look_shows_only_in_preview_until_a_rule_is_saved(): void
    {
        $this->get('/')->assertOk()->assertDontSee('xmas-ribbon', false);

        $preview = $this->get('/?season=kite-rangoli-bright')->assertOk()->assertSee('xmas-ribbon', false)->assertSee('only you see this');
        $this->assertNotNull(collect($preview->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === 'oo_site_season'), 'Kept while browsing');
        $this->get('/?season=off')->assertOk()->assertDontSee('xmas-ribbon', false); // No rule saved: the normal design
        // Older links: "christmas" is Silent Night.
        $this->get('/?season=christmas')->assertSee('css/seasons/christmas-silent-night.css', false);
    }

    public function test_each_country_sees_its_own_look_on_its_dates(): void
    {
        $dropped = SiteSeason::saveRules([
            ['look' => 'christmas-winter-frost', 'countries' => 'gb, IE'],
            ['look' => 'christmas-classic', 'countries' => ''],
            ['look' => 'christmas-midnight-gold', 'countries' => 'US, ZZ'],
            ['look' => 'kite-sky-blue', 'countries' => 'IN', 'from' => '2027-01-10', 'until' => '2027-01-16'],
            ['look' => 'nope', 'countries' => 'FR'],
        ]);
        $this->assertSame(['rule 3: country ZZ', 'rule 5 (unknown look)'], $dropped);

        $this->assertSame('christmas-winter-frost', SiteSeason::forCountry('GB', '2026-12-20'));
        $this->assertSame('christmas-midnight-gold', SiteSeason::forCountry('US', '2026-12-20'));
        $this->assertSame('christmas-classic', SiteSeason::forCountry('IN', '2026-12-20'), 'Before its dates: everyone else');
        $this->assertSame('kite-sky-blue', SiteSeason::forCountry('IN', '2027-01-14'));
        $this->assertSame('christmas-classic', SiteSeason::forCountry(null, '2026-12-20'), 'Unknown country: everyone else');

        // Previewing a country shows what its visitors see, without the look cookie.
        $this->get('/pricing?country=GB')->assertOk()->assertSee('css/seasons/christmas-winter-frost.css', false)->assertSee('🇬🇧 GB');
        $this->get('/pricing?season=off')->assertSee('css/seasons/christmas-classic.css', false)->assertDontSee('only you see this');
    }

    public function test_the_earlier_single_setting_still_works(): void
    {
        DB::table('platform_settings')->insert(['key' => 'site_season', 'value' => json_encode('christmas'), 'created_at' => now(), 'updated_at' => now()]);
        cache()->forget('site-season');
        $this->assertSame('christmas-silent-night', SiteSeason::forCountry('US'));
        $this->get('/pricing')->assertOk()->assertSee('css/seasons/christmas-silent-night.css', false);
    }
}
