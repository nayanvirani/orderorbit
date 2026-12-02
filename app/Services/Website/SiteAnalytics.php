<?php

namespace App\Services\Website;

use App\Support\GeoIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Analytics for the public website (Internal Admin › Website analytics), kept on our own server
 * like a small Google Analytics: every page view with IP, country, region, city, device, browser,
 * screen, channel and source (UTM tags or the referring site), time on page and scroll depth, plus
 * clicks on tracked buttons and links to other sites. Visitors with the cookie (after Accept, or
 * without a banner where the settings allow) keep one id across visits; others get an anonymous
 * key that changes every day. A visitor who sends the contact form is linked to their name, email
 * and store.
 */
class SiteAnalytics
{
    public const COOKIE = 'gv_vid';

    public const CONSENT = 'gv_consent';

    /** A visit (session) ends after this many minutes without a page view. */
    public const SESSION_MINUTES = 30;

    public const CHANNELS = ['Organic Search', 'Direct', 'Referral', 'Organic Social', 'AI assistants', 'Email', 'Paid Search', 'Paid Social', 'Other'];

    private const SEARCH = ['google.', 'bing.com', 'duckduckgo.com', 'yahoo.', 'yandex.', 'baidu.com', 'ecosia.org', 'search.brave.com', 'naver.com', 'seznam.cz'];

    private const SOCIAL = ['facebook.com', 'fb.com', 'instagram.com', 'linkedin.com', 'lnkd.in', 't.co', 'twitter.com', 'x.com', 'reddit.com', 'youtube.com', 'pinterest.', 'tiktok.com', 'quora.com', 'threads.net', 'whatsapp.com', 'telegram.org'];

    private const AI = ['chatgpt.com', 'chat.openai.com', 'perplexity.ai', 'claude.ai', 'gemini.google.com', 'copilot.microsoft.com', 'you.com', 'phind.com', 'poe.com', 'deepseek.com'];

    private const SETTINGS = 'site-analytics-settings:v1';

    /** Funnels: name => steps ("/pricing" a page, "/blog/*" pages starting so, "*" any page, "event:name" a click). */
    public const DEFAULT_FUNNELS = [
        'Visit to install' => ['*', '/pricing', 'event:cta_install_clicked'],
        'Blog to install' => ['/blog/*', '/features/*', 'event:cta_install_clicked'],
        'Contact' => ['*', '/contact', 'event:contact_submitted'],
    ];

    /** consent: everywhere | eu (banner only for EU/EEA/UK/CH) | off; timezone for reports; IPs never counted. */
    public static function settings(): array
    {
        $saved = Cache::rememberForever(self::SETTINGS, function () {
            try {
                return (array) json_decode((string) DB::table('platform_settings')->where('key', 'site_analytics')->value('value'), true);
            } catch (Throwable) {
                return [];
            }
        });

        return array_merge(['consent' => 'everywhere', 'timezone' => 'Asia/Kolkata', 'exclude_ips' => [], 'weekly_email' => true, 'weekly_to' => [],
            'funnels' => self::DEFAULT_FUNNELS], $saved);
    }

    public static function saveSettings(array $values): void
    {
        DB::table('platform_settings')->updateOrInsert(['key' => 'site_analytics'], ['value' => json_encode($values), 'updated_at' => now(), 'created_at' => now()]);
        Cache::forget(self::SETTINGS);
    }

    /** Google Analytics' default channel grouping, plus AI assistants (ChatGPT, Perplexity, Claude…). */
    public static function channel(?string $source, ?string $medium, ?string $refHost): string
    {
        $s = strtolower((string) $source);
        $m = strtolower((string) $medium);
        $host = strtolower((string) ($refHost ?: $source));
        $is = fn (array $list) => $host !== '' && collect($list)->contains(fn ($x) => str_contains($host, $x));
        $paid = (bool) preg_match('/^(cpc|ppc|paid|paidsearch|paid_search|paid-social|paidsocial|cpm|display|banner)/', $m);

        return match (true) {
            $s === '' && $m === '' => 'Direct',
            $paid && ($is(self::SOCIAL) || in_array($s, ['facebook', 'instagram', 'meta', 'linkedin', 'tiktok', 'x', 'twitter', 'pinterest'], true)) => 'Paid Social',
            $paid => 'Paid Search',
            in_array($m, ['email', 'e-mail', 'newsletter'], true) || str_contains($s, 'newsletter') || str_contains($s, 'klaviyo') => 'Email',
            $is(self::AI) || in_array($s, ['chatgpt', 'perplexity', 'claude', 'gemini', 'copilot'], true) => 'AI assistants',
            $is(self::SEARCH) || $m === 'organic' => 'Organic Search',
            $is(self::SOCIAL) || in_array($m, ['social', 'social-network', 'sm'], true) => 'Organic Social',
            $m === 'referral' || $refHost !== null => 'Referral',
            default => 'Other',
        };
    }

    /** Whether this visitor may have the analytics cookie (accepted, or no banner needed here). */
    public static function consents(Request $request, ?string $country): bool
    {
        $choice = $request->cookie(self::CONSENT);
        if ($choice === 'no') {
            return false;
        }
        $mode = self::settings()['consent'];

        return $choice === 'yes' || $mode === 'off' || ($mode === 'eu' && $country !== null && ! in_array($country, GeoIp::CONSENT_REGION, true));
    }

    /** What a page view needs from the request (read before the reply, saved after it). */
    public static function capture(Request $request, ?string $visitorCookie): array
    {
        $agent = (string) $request->userAgent();
        $referrer = (string) $request->headers->get('referer', '');
        $refHost = strtolower((string) parse_url($referrer, PHP_URL_HOST));
        $own = strtolower($request->getHost());
        $external = $refHost !== '' && $refHost !== $own && ! str_ends_with($refHost, '.'.$own);
        $utm = fn ($k) => ($v = trim((string) $request->query($k))) !== '' ? mb_substr($v, 0, 120) : null;
        $source = $utm('utm_source') ?? ($external ? preg_replace('/^www\./', '', $refHost) : null);
        $medium = $utm('utm_medium') ?? match (true) {
            ! $external => null,
            collect(self::SEARCH)->contains(fn ($s) => str_contains($refHost, $s)) => 'organic',
            collect(self::SOCIAL)->contains(fn ($s) => str_contains($refHost, $s)) => 'social',
            default => 'referral',
        };
        $ip = (string) $request->ip();
        $where = GeoIp::locate($ip);
        $consent = $visitorCookie !== null && self::consents($request, $where['country']);

        return [
            'key' => $consent ? $visitorCookie : 'd:'.substr(hash('sha256', $ip.'|'.$agent.'|'.now()->toDateString().'|'.config('app.key')), 0, 40),
            'consent' => $consent, 'ip' => $ip, 'path' => '/'.ltrim(mb_substr($request->path(), 0, 250), '/'),
            'referrer' => $external ? mb_substr($referrer, 0, 255) : null, 'source' => $source, 'medium' => $medium ? mb_substr($medium, 0, 60) : null,
            'campaign' => $utm('utm_campaign'), 'channel' => self::channel($source, $medium, $external ? $refHost : null),
            'language' => mb_substr(strtolower(explode(',', (string) $request->headers->get('accept-language', ''))[0]), 0, 12) ?: null,
        ] + $where + self::device($agent);
    }

    /** Device type, browser and system (with versions) from a user agent. */
    public static function device(string $agent): array
    {
        $a = strtolower($agent);
        $v = fn (string $pattern) => preg_match($pattern, $agent, $m) ? $m[1] : null;
        [$browser, $bv] = match (true) {
            str_contains($a, 'edg/') => ['Edge', $v('#Edg/(\d+)#')],
            str_contains($a, 'opr/') || str_contains($a, 'opera') => ['Opera', $v('#OPR/(\d+)#')],
            str_contains($a, 'samsungbrowser') => ['Samsung Internet', $v('#SamsungBrowser/(\d+)#')],
            str_contains($a, 'firefox') || str_contains($a, 'fxios') => ['Firefox', $v('#(?:Firefox|FxiOS)/(\d+)#')],
            str_contains($a, 'chrome') || str_contains($a, 'crios') => ['Chrome', $v('#(?:Chrome|CriOS)/(\d+)#')],
            str_contains($a, 'safari') => ['Safari', $v('#Version/(\d+(?:\.\d+)?)#')],
            default => ['Other', null],
        };
        [$os, $ov] = match (true) {
            str_contains($a, 'iphone') || str_contains($a, 'ipad') => ['iOS', $v('#OS (\d+)[_.]\d#')],
            str_contains($a, 'android') => ['Android', $v('#Android (\d+(?:\.\d+)?)#')],
            str_contains($a, 'windows') => ['Windows', str_contains($a, 'windows nt 10') ? '10/11' : $v('#Windows NT (\d+\.\d+)#')],
            str_contains($a, 'mac os') || str_contains($a, 'macintosh') => ['macOS', ($m = $v('#Mac OS X (\d+[_.]\d+)#')) ? str_replace('_', '.', $m) : null],
            str_contains($a, 'cros') => ['ChromeOS', null],
            str_contains($a, 'linux') => ['Linux', null],
            default => ['Other', null],
        };

        return [
            'device' => match (true) { str_contains($a, 'ipad') || str_contains($a, 'tablet') => 'Tablet', str_contains($a, 'mobi') || str_contains($a, 'iphone') || str_contains($a, 'android') => 'Mobile', default => 'Desktop' },
            'browser' => $browser, 'browser_version' => $bv, 'os' => $os, 'os_version' => $ov,
        ];
    }

    /** Saves a page view (after the reply). */
    public static function recordView(array $c, string $token): void
    {
        try {
            DB::transaction(function () use ($c, $token) {
                $now = now();
                $visitor = DB::table('site_visitors')->where('visitor_key', $c['key'])->lockForUpdate()->first();
                $newSession = ! $visitor || ! $visitor->session_key || \Illuminate\Support\Carbon::parse($visitor->last_seen_at)->lt($now->copy()->subMinutes(self::SESSION_MINUTES));
                $session = $newSession ? Str::random(24) : $visitor->session_key;
                $fields = ['last_seen_at' => $now, 'session_key' => $session, 'ip' => $c['ip'], 'country' => $c['country'] ?? $visitor?->country,
                    'region' => $c['region'] ?? $visitor?->region, 'city' => $c['city'] ?? $visitor?->city,
                    'device' => $c['device'], 'browser' => $c['browser'], 'browser_version' => $c['browser_version'], 'os' => $c['os'], 'os_version' => $c['os_version'],
                    'language' => $c['language'], 'consent' => $c['consent']];
                if ($visitor) {
                    DB::table('site_visitors')->where('id', $visitor->id)->update($fields + ['pageviews' => $visitor->pageviews + 1, 'visits' => $visitor->visits + ($newSession ? 1 : 0)]);
                    $id = $visitor->id;
                } else {
                    $id = DB::table('site_visitors')->insertGetId($fields + ['visitor_key' => $c['key'], 'first_seen_at' => $now, 'visits' => 1, 'pageviews' => 1,
                        'first_landing' => $c['path'], 'first_source' => $c['source'], 'first_referrer' => $c['referrer'], 'first_channel' => $c['channel']]);
                }
                // Within a visit, the source of its first page counts (as in Google Analytics).
                $first = $newSession ? null : DB::table('site_hits')->where('session_key', $session)->where('kind', 'view')->orderBy('id')->first(['source', 'medium', 'campaign', 'channel']);
                DB::table('site_hits')->insert(['site_visitor_id' => $id, 'token' => $token, 'session_key' => $session, 'kind' => 'view', 'entry' => $newSession, 'path' => $c['path'],
                    'referrer' => $c['referrer'], 'source' => $first->source ?? $c['source'], 'medium' => $first->medium ?? $c['medium'], 'campaign' => $first->campaign ?? $c['campaign'],
                    'channel' => $first->channel ?? $c['channel'], 'ip' => $c['ip'], 'country' => $c['country'], 'region' => $c['region'], 'city' => $c['city'], 'created_at' => $now]);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The page's beacon: details only the browser knows (screen, time zone, title) when the page
     * opens, time on page and scroll depth when it's left, or a click on a tracked button or link.
     */
    public static function beacon(string $token, array $data): void
    {
        $view = DB::table('site_hits')->where('token', $token)->where('kind', 'view')->first();
        if (! $view) {
            return;
        }
        // The page's script answered: a real browser, not an automated visit that never runs JavaScript.
        if (! $view->verified) {
            DB::table('site_hits')->where('id', $view->id)->update(['verified' => true]);
            DB::table('site_visitors')->where('id', $view->site_visitor_id)->where('verified', false)->update(['verified' => true]);
        }
        $event = (string) ($data['e'] ?? '');
        if ($event !== '') {
            DB::table('site_hits')->insert(['site_visitor_id' => $view->site_visitor_id, 'session_key' => $view->session_key, 'kind' => 'event', 'verified' => true, 'path' => $view->path,
                'event' => mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower($event)), 0, 60), 'label' => isset($data['l']) ? mb_substr(trim((string) $data['l']), 0, 120) : null,
                'ip' => $view->ip, 'country' => $view->country, 'region' => $view->region, 'city' => $view->city, 'channel' => $view->channel, 'created_at' => now()]);

            return;
        }
        $hit = [];
        if (isset($data['d']) && (int) $data['d'] > 0) {
            $hit['duration_ms'] = min((int) $data['d'], 30 * 60 * 1000); // a tab left open isn't reading
        }
        if (isset($data['s'])) {
            $hit['scroll_pct'] = max(0, min(100, (int) $data['s']));
        }
        if (! empty($data['ti'])) {
            $hit['title'] = mb_substr(trim((string) $data['ti']), 0, 200);
        }
        if ($hit) {
            DB::table('site_hits')->where('id', $view->id)->update($hit);
        }
        $visitor = array_filter([
            'screen' => preg_match('/^\d{2,5}x\d{2,5}$/', (string) ($data['sc'] ?? '')) ? $data['sc'] : null,
            'timezone' => preg_match('#^[A-Za-z_]+(/[A-Za-z0-9_+\-]+){0,2}$#', (string) ($data['tz'] ?? '')) ? mb_substr($data['tz'], 0, 60) : null,
        ]);
        if ($visitor) {
            DB::table('site_visitors')->where('id', $view->site_visitor_id)->update($visitor);
        }
    }

    /**
     * A new app install: the website visitor who installed, if any, found by the IP address the
     * merchant opened the app from (Shopify's admin can't pass our cookie). Among visitors from that
     * IP in the last 14 days, one who clicked "Install app" wins, then the most recent.
     */
    public static function attributeInstall(\App\Models\Store $store, ?string $ip): void
    {
        try {
            $visitor = $ip ? DB::table('site_visitors')->where('ip', $ip)->where('last_seen_at', '>=', now()->subDays(14))
                ->orderByDesc(DB::table('site_hits')->selectRaw('count(*)')->whereColumn('site_hits.site_visitor_id', 'site_visitors.id')->where('event', 'cta_install_clicked'))
                ->orderByDesc('last_seen_at')->first() : null;
            $clicked = $visitor && DB::table('site_hits')->where('site_visitor_id', $visitor->id)->where('event', 'cta_install_clicked')->exists();
            $first = $visitor ? DB::table('site_hits')->where('site_visitor_id', $visitor->id)->where('kind', 'view')->orderBy('id')->first() : null;
            DB::table('site_installs')->updateOrInsert(['store_id' => $store->id], [
                'site_visitor_id' => $visitor?->id, 'matched_by' => $visitor ? ($clicked ? 'ip+install-click' : 'ip') : null,
                'channel' => self::cut($first->channel ?? $visitor?->first_channel, 24), 'source' => self::cut($first->source ?? $visitor?->first_source, 120),
                'campaign' => self::cut($first->campaign ?? null, 120), 'landing' => self::cut($first->path ?? $visitor?->first_landing, 255),
                'country' => self::cut($visitor?->country, 2), 'installed_at' => now(),
            ]);
            if ($visitor) {
                DB::table('site_visitors')->where('id', $visitor->id)->update(['store_url' => $visitor->store_url ?: $store->shop_domain]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function cut(?string $v, int $max): ?string
    {
        return $v === null || $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** Links today's visitor to what they sent in the contact form. */
    public static function identify(Request $request, \App\Models\ContactSubmission $m): void
    {
        try {
            $c = self::capture($request, self::visitorCookie($request));
            DB::table('site_visitors')->where('visitor_key', $c['key'])->update(['name' => mb_substr($m->name, 0, 120), 'email' => mb_substr($m->email, 0, 190),
                'store_url' => $m->store_url ? mb_substr($m->store_url, 0, 190) : null, 'contact_submission_id' => $m->id]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public static function visitorCookie(Request $request): ?string
    {
        $v = $request->cookie(self::COOKIE);

        return is_string($v) && preg_match('/^[A-Za-z0-9]{32}$/', $v) ? $v : null;
    }

    /** Old data goes: page views after 13 months, IP addresses after 90 days. */
    public static function prune(): array
    {
        $hits = DB::table('site_hits')->where('created_at', '<', now()->subMonths(13))->delete();
        DB::table('site_hits')->where('created_at', '<', now()->subDays(90))->whereNotNull('ip')->update(['ip' => null]);
        DB::table('site_visitors')->where('last_seen_at', '<', now()->subDays(90))->whereNotNull('ip')->update(['ip' => null]);
        $visitors = DB::table('site_visitors')->where('last_seen_at', '<', now()->subMonths(13))->delete();
        DB::table('crawler_hits')->where('day', '<', now()->subMonths(13)->toDateString())->delete();

        return [$hits, $visitors];
    }
}
