<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContactSubmission extends Model
{
    public const STATUSES = ['new' => 'New', 'read' => 'Read', 'replied' => 'Replied', 'closed' => 'Closed'];

    /** What the website form can be about: Growvia and the sender's store only (no partnerships or sales pitches). */
    public const TOPICS = [
        'Before installing' => 'Question before installing',
        'Setup' => 'Help setting up Growvia',
        'Billing' => 'Plans and billing',
        'Problem' => 'Something isn\'t working',
        'Feature request' => 'Feature request',
    ];

    protected $fillable = ['name', 'email', 'company', 'store_url', 'topic', 'message', 'ip', 'status', 'read_at', 'replied_at', 'replied_by', 'reply', 'store_id'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'replied_at' => 'datetime'];
    }

    public function store(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function replier(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'replied_by');
    }

    /** The host of a store address ("https://www.shop.com/x" → "shop.com"), or '' when it isn't one. */
    public static function host(?string $url): string
    {
        $host = strtolower((string) (parse_url(str_contains((string) $url, '://') ? trim((string) $url) : 'https://'.trim((string) $url), PHP_URL_HOST) ?? ''));
        $host = preg_replace('/^www\./', '', $host);

        return preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host) ? $host : '';
    }

    /**
     * Whether the address is a real Shopify store: an installed Growvia store, or a store Shopify
     * answers for (its /meta.json names the myshopify domain; a password page still counts).
     * Returns the store's address to keep, false when it isn't a Shopify store, or null when the
     * store couldn't be reached (the message is then accepted, so a slow site never blocks a merchant).
     */
    public static function verifyStore(string $url): string|false|null
    {
        $host = self::host($url);
        if ($host === '') {
            return false;
        }
        if (self::matchStore($host)) {
            return $host;
        }
        try {
            $meta = \Illuminate\Support\Facades\Http::timeout(6)->connectTimeout(4)->acceptJson()->withHeaders(['User-Agent' => 'Growvia contact check'])->get("https://{$host}/meta.json");
            if ($meta->successful() && is_string($meta->json('myshopify_domain'))) {
                return $host;
            }
            $home = \Illuminate\Support\Facades\Http::timeout(6)->connectTimeout(4)->withHeaders(['User-Agent' => 'Growvia contact check'])->get("https://{$host}/");
            $shopify = $home->header('x-shopid') !== '' || str_contains(strtolower($home->header('powered-by')), 'shopify');

            return $shopify && $home->status() !== 404 ? $host : false;
        } catch (\Illuminate\Http\Client\ConnectionException) {
            return null;
        }
    }

    /** The installed store the sender named, matched by its myshopify domain or store URL. */
    public static function matchStore(?string $url): ?int
    {
        $host = strtolower((string) (parse_url(str_contains((string) $url, '://') ? (string) $url : 'https://'.trim((string) $url), PHP_URL_HOST) ?? ''));
        if ($host === '') {
            return null;
        }
        $host = preg_replace('/^www\./', '', $host);

        return Store::where('shop_domain', $host)->orWhere('shop_domain', str_replace('.myshopify.com', '', $host).'.myshopify.com')->value('id');
    }
}
