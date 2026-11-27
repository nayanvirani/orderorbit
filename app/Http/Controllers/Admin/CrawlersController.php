<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Crawlers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Crawlers & SEO: which bots may crawl the public website (search engines, AI, SEO, scraping
 * tools, link previews), extra user agents, hidden paths and how strictly it's enforced.
 */
class CrawlersController extends Controller
{
    public function show(): View
    {
        return view('admin.crawlers', [
            'groups' => Crawlers::GROUPS,
            'settings' => Crawlers::settings(),
            'robots' => Crawlers::robotsTxt(route('site.sitemap')),
            'tag' => Crawlers::robotsTag(),
            // Crawlers seen in the last 30 days, busiest first, each with whether it's blocked now.
            'seen' => \Illuminate\Support\Facades\DB::table('crawler_hits')->where('day', '>=', now()->subDays(29)->toDateString())
                ->selectRaw('bot, max(bot_group) as bot_group, sum(hits) as hits, sum(blocked_hits) as blocked_hits, max(last_seen_at) as last_seen_at, max(user_agent) as user_agent')
                ->groupBy('bot')->orderByDesc('hits')->limit(100)->get()
                ->map(function ($r) {
                    $r->blocked = Crawlers::blocks((string) $r->user_agent) || in_array(strtolower($r->bot), array_map('strtolower', Crawlers::settings()['custom_blocked']), true);
                    $r->last_path = \Illuminate\Support\Facades\DB::table('crawler_hits')->where('bot', $r->bot)->orderByDesc('last_seen_at')->value('last_path');

                    return $r;
                }),
            'codePaths' => Crawlers::CODE_PATHS,
        ]);
    }

    /** Block or allow one crawler from the "Crawlers seen" list. */
    public function bot(Request $request): RedirectResponse
    {
        $data = $request->validate(['bot' => ['required', 'string', 'max:80'], 'block' => ['required', 'boolean']]);
        Crawlers::setBlocked($data['bot'], (bool) $data['block']);
        AuditLog::record('admin.crawler_'.($data['block'] ? 'blocked' : 'allowed'), null, ['bot' => $data['bot'], 'by' => $request->user()->email]);

        return back()->with('status', $data['bot'].($data['block'] ? ' is blocked now.' : ' is allowed now.'));
    }

    public function update(Request $request): RedirectResponse
    {
        $request->validate([
            'blocked' => ['array'], 'blocked.*' => ['string', 'max:80'],
            'custom_blocked' => ['nullable', 'string', 'max:5000'], 'custom_allowed' => ['nullable', 'string', 'max:5000'], 'paths' => ['nullable', 'string', 'max:5000'],
        ]);
        Crawlers::save($request->only(['blocked', 'custom_blocked', 'custom_allowed', 'paths', 'enforce', 'noai']));
        AuditLog::record('admin.crawlers_saved', null, ['by' => $request->user()->email, 'search_open' => Crawlers::searchOpen()]);

        return back()->with('status', 'Crawler settings saved. robots.txt, page tags and blocking are updated.');
    }

    public function reset(Request $request): RedirectResponse
    {
        Crawlers::reset();
        AuditLog::record('admin.crawlers_reset', null, ['by' => $request->user()->email]);

        return back()->with('status', 'Crawler settings reset to the defaults.');
    }
}
