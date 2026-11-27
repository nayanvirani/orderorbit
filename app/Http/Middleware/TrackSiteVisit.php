<?php

namespace App\Http\Middleware;

use App\Services\Website\SiteAnalytics;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Website analytics: records each public page a person opens (crawlers, the Growvia team and
 * link prefetches are left out) after the page is sent, and gives the page a token for its
 * time-on-page and click beacon. The visitor cookie is set only after the cookie banner's Accept.
 */
class TrackSiteVisit
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $prefetch = str_contains(strtolower($request->headers->get('sec-purpose', '').$request->headers->get('purpose', '')), 'prefetch');
        if (! $request->isMethod('GET') || $response->getStatusCode() !== 200 || $request->attributes->get('crawler') || $prefetch
            || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html') || $request->user()?->is_admin) {
            return $response;
        }

        $visitor = SiteAnalytics::visitorCookie($request);
        if ($request->cookie(SiteAnalytics::CONSENT) === 'yes' && ! $visitor) {
            $visitor = Str::random(32);
            Cookie::queue(Cookie::make(SiteAnalytics::COOKIE, $visitor, 60 * 24 * 365, '/', null, $request->isSecure(), true, false, 'Lax'));
        }
        $capture = SiteAnalytics::capture($request, $visitor);
        $token = Str::random(20);
        $content = $response->getContent();
        if (is_string($content) && str_contains($content, '</head>')) {
            $response->setContent(preg_replace('#</head>#', '<meta name="gv-hit" content="'.$token.'"></head>', $content, 1));
        }
        defer(fn () => SiteAnalytics::recordView($capture, $token));

        return $response;
    }
}
