<?php

namespace App\Services\Analytics;

/**
 * Channel groups like Google Analytics' default ones, from a visit's source and medium (UTM tags,
 * click ids or the referring site, as the pixel records them).
 */
class Channels
{
    /** Every group, in report order, with its colour. */
    public const ALL = [
        'Organic search' => '#1a9e6a', 'Direct' => '#616161', 'Paid search' => '#0f8fa6', 'Paid social' => '#d4407a',
        'Organic social' => '#f08c3a', 'Email' => '#2c6ecb', 'Referral' => '#8a5cf6', 'AI assistants' => '#b8860b',
        'Other campaigns' => '#9a9a9a',
    ];

    private const SEARCH = '/(^|\.)(google|bing|yahoo|duckduckgo|baidu|yandex|ecosia|naver|seznam|qwant|startpage|brave)\./';

    private const SOCIAL = '/(^|\.)(facebook|fb|instagram|tiktok|pinterest|twitter|x|t|linkedin|lnkd|youtube|reddit|snapchat|threads|whatsapp|telegram|tumblr|vk|quora)\.(com|co|me|net|in|it|org)$|^(fb|ig|tiktok|pinterest|youtube|whatsapp)$|^(facebook|instagram|twitter|linkedin|reddit|snapchat)$/';

    private const AI = '/(^|\.)(chatgpt\.com|chat\.openai\.com|openai\.com|perplexity\.ai|gemini\.google\.com|bard\.google\.com|copilot\.microsoft\.com|claude\.ai|you\.com|phind\.com|poe\.com|meta\.ai|deepseek\.com|grok\.com)$|^(chatgpt|perplexity|gemini|copilot|claude)$/';

    private const EMAIL_SOURCES = '/^(klaviyo|mailchimp|omnisend|shopify_email|shopify-email|privy|drip|sendinblue|brevo|activecampaign|convertkit|hubspot|mailerlite|newsletter|email)$/';

    public static function of(?string $source, ?string $medium): string
    {
        $source = mb_strtolower(trim((string) $source));
        $medium = mb_strtolower(trim((string) $medium));
        if ($source === '' || $source === 'direct' || $source === '(direct)') {
            return $medium === '' || $medium === '(none)' ? 'Direct' : self::byMedium($source, $medium);
        }
        $paid = (bool) preg_match('/^(cpc|ppc|paid|paidsearch|paid_search|paid-search|cpm|cpv|cpa|display|banner|paid_social|paidsocial|paid-social|ads?)$/', $medium) || str_contains($medium, 'paid');
        $social = (bool) preg_match(self::SOCIAL, $source);
        $search = (bool) preg_match(self::SEARCH, $source) || in_array($source, ['google', 'bing', 'yahoo', 'duckduckgo', 'baidu', 'yandex', 'ecosia'], true);

        return match (true) {
            (bool) preg_match(self::AI, $source) => 'AI assistants',
            in_array($medium, ['email', 'e-mail', 'e_mail', 'newsletter'], true) || (bool) preg_match(self::EMAIL_SOURCES, $source) => 'Email',
            $paid && $social || in_array($medium, ['paid_social', 'paidsocial', 'paid-social'], true) => 'Paid social',
            $paid && ($search || in_array($medium, ['cpc', 'ppc', 'paidsearch', 'paid_search'], true)) => 'Paid search',
            $social || in_array($medium, ['social', 'social-network', 'social-media', 'sm'], true) => 'Organic social',
            $search || $medium === 'organic' => 'Organic search',
            $medium === 'referral' || ($medium === '' && str_contains($source, '.')) => 'Referral',
            default => self::byMedium($source, $medium),
        };
    }

    private static function byMedium(string $source, string $medium): string
    {
        return match (true) {
            in_array($medium, ['email', 'newsletter'], true) => 'Email',
            in_array($medium, ['cpc', 'ppc', 'paidsearch'], true) => 'Paid search',
            in_array($medium, ['social', 'paid_social'], true) => str_contains($medium, 'paid') ? 'Paid social' : 'Organic social',
            $medium === 'referral' => 'Referral',
            $medium === 'organic' => 'Organic search',
            default => 'Other campaigns',
        };
    }
}
