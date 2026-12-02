<?php

namespace App\Services\OrderPage;

use App\Models\OrderFiles\OrderFile;
use App\Models\OrderFiles\OrderFileOrder;
use App\Models\Store;
use App\Services\Mail\EmailSender;
use App\Services\Mail\OutgoingEmail;
use App\Services\Shopify\AdminApi;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Order files: documents the merchant adds to each item of an order (warranty card, IGI
 * certificate, engraving image…). Every file belongs to one store, one order and one item, and is
 * only ever shown to that order's customer: signed in (Shopify's session token says who they are,
 * and their email and the order number must match the order) or as a guest with the order email,
 * the order number and a 6-digit code sent to that email.
 */
class OrderFiles
{
    public const MIMES = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    public const MAX_MB = 10;

    public const LINK_MINUTES = 5;

    public const CODE_MINUTES = 10;

    public const ACCESS_MINUTES = 30;

    /** Wrong tries (order details or code) before lookups lock, and for how long. */
    public const MAX_TRIES = 5;

    public const LOCK_SECONDS = 1800;

    /** Codes sent for one order per hour. */
    public const MAX_CODES = 3;

    public function __construct(private readonly AdminApi $api, private readonly EmailSender $sender) {}

    /**
     * An order from Shopify by its number ("#1042" or "1042"), with its items. Null when there's
     * no such order (or it's older than 60 days and the store hasn't allowed all orders).
     */
    public function findOrder(Store $store, string $name): ?array
    {
        $key = OrderFileOrder::nameKey($name);
        if ($key === '' || mb_strlen($key) > 30) {
            return null;
        }
        $data = $this->api->graphql($store, <<<'GQL'
            query ($q: String!) {
              shop { id }
              orders(first: 5, query: $q) {
                nodes {
                  id name email createdAt cancelledAt displayFulfillmentStatus
                  customer { id }
                  lineItems(first: 100) { nodes { id title variantTitle quantity image { url } } }
                }
              }
            }
            GQL, ['q' => 'name:"#'.$key.'" OR name:"'.$key.'" OR name:'.$key]);
        $nodes = (array) ($data['orders']['nodes'] ?? []);
        // The typed number, or the order's number without the store's prefix ("1042" for "#VP1042").
        $match = fn (array $o) => OrderFileOrder::nameKey((string) ($o['name'] ?? '')) === $key
            || (ctype_digit($key) && preg_replace('/\D+/', '', (string) ($o['name'] ?? '')) === $key);
        if (! array_filter($nodes, $match)) {
            \Illuminate\Support\Facades\Log::channel('stderr')->info('order files: order not found', ['store' => $store->id, 'looked_for' => $key, 'shopify_returned' => array_column($nodes, 'name')]);
        }
        foreach ($nodes as $o) {
            if ($match($o)) {
                return [
                    'id' => $this->numeric($o['id']), 'name' => (string) $o['name'], 'email' => $o['email'] ?? null,
                    'customer_id' => isset($o['customer']['id']) ? $this->numeric($o['customer']['id']) : null,
                    // The order in the customer's account (the order status link needs access Growvia doesn't ask for).
                    'status_url' => isset($data['shop']['id']) ? 'https://shopify.com/'.$this->numeric($data['shop']['id']).'/account/orders/'.$this->numeric($o['id']) : null,
                    'created_at' => $o['createdAt'] ?? null,
                    'cancelled' => ! empty($o['cancelledAt']), 'fulfillment' => $o['displayFulfillmentStatus'] ?? null,
                    'lines' => array_map(fn ($l) => [
                        'id' => $this->numeric($l['id']), 'title' => mb_substr((string) $l['title'], 0, 255), 'variant' => $l['variantTitle'] ?? null,
                        'quantity' => (int) ($l['quantity'] ?? 1), 'image' => $l['image']['url'] ?? null,
                    ], (array) ($o['lineItems']['nodes'] ?? [])),
                ];
            }
        }

        return null;
    }

    /** Saves (or refreshes) who an order belongs to, from Shopify's order. */
    public function remember(Store $store, array $order): OrderFileOrder
    {
        $record = OrderFileOrder::firstOrNew(['store_id' => $store->id, 'order_id' => $order['id']]);
        $record->fill([
            'order_name' => $order['name'], 'name_key' => OrderFileOrder::nameKey($order['name']), 'customer_id' => $order['customer_id'],
            'email' => $order['email'] ? mb_strtolower(trim($order['email'])) : null, 'email_hash' => OrderFileOrder::emailHash($order['email']),
            'status_url' => $order['status_url'], 'lines' => $order['lines'],
        ])->save();

        return $record;
    }

    /** The store's file types, in order. */
    public static function types(Store $store): Collection
    {
        return DB::table('order_file_types')->where('store_id', $store->id)->orderBy('position')->orderBy('id')->get();
    }

    /** Saves a file for one item of the order. Returns an error for the form, or null. */
    public function upload(Store $store, OrderFileOrder $order, string $lineId, int $typeId, UploadedFile $file, ?string $by): ?string
    {
        if (! collect($order->lines ?? [])->contains(fn ($l) => (string) $l['id'] === $lineId)) {
            return 'That item isn\'t in this order.';
        }
        $type = DB::table('order_file_types')->where('store_id', $store->id)->where('id', $typeId)->first();
        if (! $type) {
            return 'Choose a file type.';
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        $accepts = explode(',', $type->accepts);
        $allowed = array_filter(self::MIMES, fn ($mime) => in_array(str_starts_with($mime, 'image/') ? 'image' : 'pdf', $accepts, true));
        if (! isset($allowed[$ext])) {
            return $type->name.' takes '.implode(' or ', array_map(fn ($a) => $a === 'pdf' ? 'a PDF' : 'an image (JPG, PNG or WebP)', $accepts)).'.';
        }
        if ($file->getSize() > self::MAX_MB * 1024 * 1024) {
            return 'Use a file of '.self::MAX_MB.' MB or less.';
        }
        // The content must be what the name says (a renamed program isn't accepted).
        $detected = (string) ((new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: '');
        if ($detected !== self::MIMES[$ext] && ! (str_starts_with($detected, 'image/') && str_starts_with(self::MIMES[$ext], 'image/') && in_array($detected, self::MIMES, true))) {
            return 'This file\'s content doesn\'t match its type ('.strtoupper($ext).'). Save it again and upload it.';
        }
        $name = mb_substr(preg_replace('/[^\w .()-]+/u', '', $file->getClientOriginalName()) ?: "file.{$ext}", 0, 160);
        $stored = \App\Services\Documents\ProductDocuments::bucket()
            ? ['file_path' => $file->storeAs("order-files/{$store->id}/{$order->id}", Str::uuid().'.'.$ext, 'documents'), 'file_data' => null]
            : ['file_path' => null, 'file_data' => base64_encode((string) file_get_contents($file->getRealPath()))];
        OrderFile::create($stored + [
            'store_id' => $store->id, 'order_file_order_id' => $order->id, 'line_id' => $lineId, 'order_file_type_id' => $type->id, 'type_name' => $type->name,
            'file_name' => $name, 'file_size' => $file->getSize(), 'file_mime' => in_array($detected, self::MIMES, true) ? $detected : self::MIMES[$ext], 'added_by' => $by,
        ]);

        return null;
    }

    /** Removes a file: its links stop working at once. */
    public function remove(OrderFile $file): void
    {
        if ($file->file_path) {
            rescue(fn () => Storage::disk('documents')->delete($file->file_path), report: false);
        }
        $file->delete();
    }

    /** Removes every file of these orders (customer data deletion and uninstalls). */
    public function forget(Store $store, array $orderIds): int
    {
        $orders = OrderFileOrder::where('store_id', $store->id)->whereIn('order_id', array_map('strval', $orderIds))->get();
        foreach ($orders as $order) {
            $order->files()->get()->each(fn (OrderFile $f) => $this->remove($f));
            $order->delete();
        }

        return $orders->count();
    }

    /**
     * The order's items with their files and short-lived download links, for the customer.
     *
     * @return list<array{id: string, title: string, variant: ?string, image: ?string, files: list<array>}>
     */
    public function items(OrderFileOrder $order, string $via): array
    {
        $files = $order->files()->orderBy('created_at')->get()->groupBy('line_id');

        return array_values(array_map(fn ($l) => [
            'id' => (string) $l['id'], 'title' => $l['title'], 'variant' => $l['variant'] ?? null, 'image' => $l['image'] ?? null,
            'files' => ($files[(string) $l['id']] ?? collect())->map(fn (OrderFile $f) => [
                'name' => $f->type_name, 'file_name' => $f->file_name, 'type' => str_starts_with($f->file_mime, 'image/') ? 'Image' : 'PDF',
                'size' => self::size($f->file_size), 'url' => $this->link($f, $via),
            ])->values()->all(),
        ], $order->lines ?? []));
    }

    /** A download link for one file that works for 5 minutes. */
    public function link(OrderFile $file, string $via): string
    {
        return URL::temporarySignedRoute('order-files.download', now()->addMinutes(self::LINK_MINUTES), ['file' => $file->id, 'via' => $via]);
    }

    public function response(OrderFile $file, string $via, ?string $ip): \Symfony\Component\HttpFoundation\Response
    {
        DB::table('order_file_downloads')->insert(['store_id' => $file->store_id, 'order_file_id' => $file->id, 'via' => $via, 'ip' => $ip, 'created_at' => now()]);
        $inline = (bool) preg_match('#^(application/pdf|image/)#', $file->file_mime);
        $headers = ['Content-Type' => $file->file_mime, 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox"];
        if ($file->file_path) {
            return Storage::disk('documents')->response($file->file_path, $file->file_name, $headers, $inline ? 'inline' : 'attachment');
        }

        return response((string) base64_decode((string) OrderFile::whereKey($file->id)->value('file_data')), 200,
            $headers + ['Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.str_replace('"', '', $file->file_name).'"']);
    }

    /**
     * The signed-in customer's order, or null. All must hold: the order is theirs in Shopify (the
     * customer id comes from Shopify's signed session token), the order number they're looking at
     * is this order's, and their email is the order's email.
     */
    public function forCustomer(Store $store, string $customerGid, string $orderGid, string $orderName): ?OrderFileOrder
    {
        $customerId = $this->numeric($customerGid);
        $orderId = $this->numeric($orderGid);
        if ($customerId === '' || $orderId === '' || ! str_starts_with($customerGid, 'gid://shopify/Customer/')) {
            return null;
        }
        $order = OrderFileOrder::where('store_id', $store->id)->where('order_id', $orderId)->first();
        $why = ! $order ? 'no files added to this order yet' : ((string) $order->customer_id !== $customerId ? 'order belongs to another customer (or none)' : ($order->name_key !== OrderFileOrder::nameKey($orderName) ? 'order number does not match' : null));
        if (! $why) {
            $email = $this->customerEmail($store, $customerId);
            $why = $email === null ? 'customer email not readable from Shopify' : (! hash_equals((string) $order->email_hash, (string) OrderFileOrder::emailHash($email)) ? 'customer email differs from the order email' : null);
        }
        if ($why) {
            file_put_contents('php://stderr', "order files: account block shows nothing for order {$orderId} ({$why})\n");

            return null;
        }

        return $order;
    }

    /** The customer's email in Shopify (cached 10 minutes). */
    public function customerEmail(Store $store, string $customerId): ?string
    {
        return Cache::remember("order-files:email:{$store->id}:{$customerId}", 600, function () use ($store, $customerId) {
            $data = $this->api->graphql($store, 'query ($id: ID!) { customer(id: $id) { defaultEmailAddress { emailAddress } } }', ['id' => 'gid://shopify/Customer/'.$customerId]);

            return $data['customer']['defaultEmailAddress']['emailAddress'] ?? null;
        });
    }

    /**
     * Guest step 1: the email and order number must belong to the same order (with files). Then a
     * 6-digit code goes to the order's email. Returns [record|null, error|null]; the error never
     * says which detail was wrong.
     */
    public function requestCode(Store $store, string $email, string $orderName, ?string $ip): array
    {
        $key = OrderFileOrder::nameKey($orderName);
        $hash = OrderFileOrder::emailHash($email);
        $locks = ["order-files:try:{$store->id}:order:{$key}", "order-files:try:{$store->id}:email:{$hash}", "order-files:try:ip:{$ip}"];
        if ($this->locked($locks)) {
            return [null, 'too_many'];
        }
        $order = $key !== '' && $hash ? OrderFileOrder::where('store_id', $store->id)->where('name_key', $key)->where('email_hash', $hash)->first() : null;
        if (! $order || ! $order->files()->exists()) {
            $this->fail($locks);

            return [null, 'not_found'];
        }
        if (DB::table('order_file_codes')->where('order_file_order_id', $order->id)->where('created_at', '>=', now()->subHour())->count() >= self::MAX_CODES) {
            return [null, 'too_many'];
        }
        $this->sendCode($store, $order);

        return [$order, null];
    }

    /** Sends a new code (older codes for the order stop working). */
    public function sendCode(Store $store, OrderFileOrder $order): bool
    {
        $code = (string) random_int(100000, 999999);
        DB::table('order_file_codes')->where('order_file_order_id', $order->id)->whereNull('used_at')->update(['used_at' => now()]);
        DB::table('order_file_codes')->insert(['store_id' => $store->id, 'order_file_order_id' => $order->id, 'code_hash' => hash_hmac('sha256', $code, (string) config('app.key')),
            'expires_at' => now()->addMinutes(self::CODE_MINUTES), 'created_at' => now()]);
        $shop = $store->name ?: $store->shop_domain;
        $result = rescue(fn () => $this->sender->send(OutgoingEmail::designed((string) $order->email, "{$code} is your code for order {$order->order_name}", [
            'heading' => $code,
            'intro' => "Your code to see the documents for order {$order->order_name}. It works for ".self::CODE_MINUTES." minutes, once.\n\nIf you didn't ask for it, ignore this email: nobody can see your documents without it.",
            'footer' => $shop,
        ], ['fromName' => $shop, 'category' => 'order_files', 'storeId' => $store->id])), report: true);
        return (bool) $result?->ok();
    }

    /** Guest step 2: the code. Returns null when right, else an error key. */
    public function checkCode(Store $store, OrderFileOrder $order, string $code, ?string $ip): ?string
    {
        $locks = ["order-files:try:{$store->id}:order:{$order->name_key}", "order-files:try:{$store->id}:email:{$order->email_hash}", "order-files:try:ip:{$ip}"];
        if ($this->locked($locks)) {
            return 'too_many';
        }
        $row = DB::table('order_file_codes')->where('order_file_order_id', $order->id)->whereNull('used_at')->orderByDesc('id')->first();
        if (! $row) {
            return 'expired';
        }
        if (now()->greaterThan($row->expires_at)) {
            return 'expired';
        }
        $code = preg_replace('/\D+/', '', $code);
        if (! hash_equals($row->code_hash, hash_hmac('sha256', (string) $code, (string) config('app.key')))) {
            $attempts = $row->attempts + 1;
            DB::table('order_file_codes')->where('id', $row->id)->update(['attempts' => $attempts] + ($attempts >= self::MAX_TRIES ? ['used_at' => now()] : []));
            $this->fail($locks);

            return $attempts >= self::MAX_TRIES ? 'used_up' : 'wrong:'.(self::MAX_TRIES - $attempts);
        }
        DB::table('order_file_codes')->where('id', $row->id)->update(['used_at' => now()]);
        foreach ($locks as $lock) {
            RateLimiter::clear($lock);
        }

        return null;
    }

    /** Emails the customer that files were added (once per save), linking to their order page. */
    public function notify(Store $store, OrderFileOrder $order): bool
    {
        $new = $order->files()->where('notified', false)->whereIn('order_file_type_id', DB::table('order_file_types')->where('store_id', $store->id)->where('notify', true)->select('id'))->get();
        if ($new->isEmpty() || ! $order->email) {
            return false;
        }
        $lines = collect($order->lines ?? [])->keyBy('id');
        $what = $new->groupBy('line_id')->map(fn ($files, $line) => implode(' and ', $files->pluck('type_name')->unique()->all()).' for your '.($lines[$line]['title'] ?? 'item'))->implode('; ');
        $shop = $store->name ?: $store->shop_domain;
        $guest = OrderPage::files($store)['guest'] ? route('order-documents.form', ['shop' => self::handle($store)]) : null;
        $result = rescue(fn () => $this->sender->send(OutgoingEmail::designed((string) $order->email, "Your documents for order {$order->order_name} are ready", [
            'heading' => 'Your documents are ready',
            'intro' => "The {$what} are ready. You can download them any time from your order.",
            'cta' => $order->status_url ? ['View your order', $order->status_url] : ($guest ? ['Find your documents', $guest] : null),
            'help' => $order->status_url && $guest ? "No account? Find them at {$guest} with your email and order number." : null,
            'footer' => $shop,
        ], ['fromName' => $shop, 'category' => 'order_files', 'storeId' => $store->id])), report: true);
        if ($result?->ok()) {
            $order->files()->whereIn('id', $new->pluck('id'))->update(['notified' => true]);
            $order->update(['notified_at' => now()]);

            return true;
        }

        return false;
    }

    /** The store's part of the guest page address: "my-store" for my-store.myshopify.com. */
    public static function handle(Store $store): string
    {
        return Str::before($store->shop_domain, '.myshopify.com');
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, (int) round($bytes / 1024)).' KB';
    }

    private function locked(array $keys): bool
    {
        foreach ($keys as $key) {
            if (RateLimiter::tooManyAttempts($key, self::MAX_TRIES)) {
                return true;
            }
        }

        return false;
    }

    private function fail(array $keys): void
    {
        foreach ($keys as $key) {
            RateLimiter::hit($key, self::LOCK_SECONDS);
        }
    }

    /** Fulfillment states that mean the parcel has left (or is ready for pickup). */
    public const SHIPPED = ['FULFILLED', 'MARKED_AS_FULFILLED', 'IN_TRANSIT', 'OUT_FOR_DELIVERY', 'ATTEMPTED_DELIVERY', 'DELIVERED', 'PICKED_UP', 'READY_FOR_PICKUP'];

    /**
     * Whether a signed-in customer's order has shipped, and its tracking link, read by Growvia's
     * server (customer accounts would need an extra permission for it). Null when the order isn't
     * this customer's. Cached 5 minutes.
     */
    public function shipping(Store $store, string $customerGid, string $orderGid): ?array
    {
        $customerId = $this->numeric($customerGid);
        $orderId = $this->numeric($orderGid);
        if ($customerId === '' || $orderId === '' || ! str_starts_with($customerGid, 'gid://shopify/Customer/')) {
            return null;
        }
        $o = Cache::remember("order-progress:ship:{$store->id}:{$orderId}", 300, function () use ($store, $orderId) {
            $data = $this->api->graphql($store, 'query ($id: ID!) { order(id: $id) {
                customer { id } displayFulfillmentStatus
                fulfillments(first: 10) { displayStatus trackingInfo(first: 1) { url } } } }', ['id' => 'gid://shopify/Order/'.$orderId]);

            return $data['order'] ?? false;
        });
        if (! $o || $this->numeric((string) ($o['customer']['id'] ?? '')) !== $customerId) {
            return null;
        }
        $fulfillments = $o['fulfillments'] ?? [];
        $shipped = ($o['displayFulfillmentStatus'] ?? '') === 'FULFILLED'
            || collect($fulfillments)->contains(fn ($f) => in_array($f['displayStatus'] ?? '', self::SHIPPED, true));
        $tracking = collect($fulfillments)->map(fn ($f) => $f['trackingInfo'][0]['url'] ?? null)->first(fn ($u) => is_string($u) && str_starts_with($u, 'https://'));

        return ['shipped' => $shipped, 'tracking' => $tracking];
    }

    private function numeric(string $gid): string
    {
        return preg_match('/(\d+)$/', $gid, $m) ? $m[1] : '';
    }
}
