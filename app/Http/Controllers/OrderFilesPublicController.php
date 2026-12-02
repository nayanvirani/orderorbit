<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidSessionToken;
use App\Models\OrderFiles\OrderFile;
use App\Models\OrderFiles\OrderFileOrder;
use App\Models\Store;
use App\Services\OrderPage\OrderFiles;
use App\Services\OrderPage\OrderPage;
use App\Services\Shopify\SessionToken;
use App\Support\Features;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Order files for customers: the list the customer account block asks for (signed in, with
 * Shopify's session token), the download links, and Growvia's "Find your documents" page for
 * guests (email + order number, then a 6-digit code sent to the order's email).
 */
class OrderFilesPublicController extends Controller
{
    private const CORS = ['Access-Control-Allow-Origin' => '*', 'Access-Control-Allow-Methods' => 'POST, OPTIONS', 'Access-Control-Allow-Headers' => 'Authorization, Content-Type', 'Access-Control-Max-Age' => '600'];

    public function preflight(): Response
    {
        return response('', 204, self::CORS);
    }

    /**
     * The signed-in customer's files for one order. Anything that doesn't check out gives an empty
     * list (never an error that tells whether an order has files).
     */
    public function account(Request $request, SessionToken $tokens, OrderFiles $files): JsonResponse
    {
        $token = (string) Str::after((string) $request->header('Authorization'), 'Bearer ');
        try {
            $claims = $tokens->decode($token, extension: true);
        } catch (InvalidSessionToken $e) {
            file_put_contents('php://stderr', 'order files: account block token refused ('.$e->getMessage().")\n");

            return response()->json(['error' => 'token'], 401, self::CORS);
        }
        $shop = preg_replace('#^https?://#', '', (string) ($claims['dest'] ?? ''));
        $store = Store::where('shop_domain', $shop)->first();
        $empty = response()->json(['items' => []], 200, self::CORS);
        if (! $store?->isInstalled() || ! Features::enabled('order_files', $store) || Features::killed('customer_accounts') || ! OrderPage::files($store)['account']) {
            return $empty;
        }
        if (empty($claims['sub'])) {
            return response()->json(['error' => 'signed_out'], 401, self::CORS);
        }
        $data = $request->validate(['order_id' => ['required', 'string', 'max:80'], 'order_name' => ['required', 'string', 'max:40']]);
        try {
            $order = $files->forCustomer($store, (string) $claims['sub'], $data['order_id'], $data['order_name']);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'unavailable'], 503, self::CORS);
        }

        return $order ? response()->json(['items' => $files->items($order, 'account')], 200, self::CORS) : $empty;
    }

    /** Order progress: whether the signed-in customer's order has shipped (POST /api/order-progress/status). */
    public function progressStatus(Request $request, SessionToken $tokens, OrderFiles $files): JsonResponse
    {
        try {
            $claims = $tokens->decode((string) Str::after((string) $request->header('Authorization'), 'Bearer '), extension: true);
        } catch (InvalidSessionToken) {
            return response()->json(['error' => 'token'], 401, self::CORS);
        }
        $store = Store::where('shop_domain', preg_replace('#^https?://#', '', (string) ($claims['dest'] ?? '')))->first();
        if (! $store?->isInstalled() || ! Features::enabled('order_progress', $store) || empty($claims['sub'])) {
            return response()->json(['error' => 'unavailable'], 404, self::CORS);
        }
        $data = $request->validate(['order_id' => ['required', 'string', 'max:80']]);
        try {
            $status = $files->shipping($store, (string) $claims['sub'], $data['order_id']);
        } catch (\Throwable $e) {
            file_put_contents('php://stderr', 'order progress: shipping status failed ('.$e->getMessage().")\n");

            return response()->json(['error' => 'unavailable'], 503, self::CORS);
        }

        return $status ? response()->json($status, 200, self::CORS) : response()->json(['error' => 'not_found'], 404, self::CORS);
    }

    /** A file from a 5-minute signed link; a guest's link also needs their verified session. */
    public function download(Request $request, int $file, OrderFiles $files): \Symfony\Component\HttpFoundation\Response
    {
        if (! $request->hasValidSignature()) {
            return response()->view('documents.message', ['title' => 'This link has expired', 'text' => 'Download links work for '.OrderFiles::LINK_MINUTES.' minutes. Go back to your order and press Download again.'], 403);
        }
        $f = OrderFile::with('order')->find($file);
        $via = $request->query('via') === 'guest' ? 'guest' : 'account';
        if (! $f || ! $f->order) {
            return response()->view('documents.message', ['title' => 'File not found', 'text' => 'This file was removed. Contact the store if you need it.'], 404);
        }
        if ($via === 'guest' && ! $this->hasAccess($request, $f->order)) {
            return response()->view('documents.message', ['title' => 'Please check your details again', 'text' => 'For your security, open your documents again from the "Find your documents" page.'], 403);
        }

        return $files->response($f, $via, $request->ip());
    }

    /**
     * The order progress bar and steps as a picture for one order's dates, from the store's saved
     * steps (nothing the customer sends is drawn except the dates and whether it shipped).
     */
    public function progressImage(Request $request, string $shop): \Symfony\Component\HttpFoundation\Response
    {
        $store = preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/', $shop) ? Store::where('shop_domain', $shop.'.myshopify.com')->first() : null;
        $p = $store ? OrderPage::progress($store) : null;
        abort_unless($store?->isInstalled() && Features::enabled('order_progress', $store) && $p['active'] && $p['steps'], 404);
        $data = $request->validate(['placed' => ['required', 'date_format:Y-m-d'], 'today' => ['required', 'date_format:Y-m-d'], 'shipped' => ['nullable', 'in:0,1'], 'layout' => ['nullable', 'in:row,column']]);
        abort_unless(abs(strtotime($data['placed']) - time()) < 3 * 365 * 86400 && abs(strtotime($data['today']) - time()) < 3 * 86400, 422);
        $plan = \App\Services\OrderPage\ProgressImage::plan($p, $data['placed'], $data['today'], ($data['shipped'] ?? '0') === '1');

        return response(\App\Services\OrderPage\ProgressImage::png($plan, $p['color'], $p['labels']['bar']['show'], $p['labels']['dates']['show'], $data['layout'] ?? 'row'), 200, [
            'Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=86400', 'Access-Control-Allow-Origin' => '*', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ---------------- Guest page ----------------

    public function form(Request $request, string $shop): Response
    {
        $store = $this->guestStore($shop);

        return $this->view($store, 'form', ['error' => session('order_files_error'), 'email' => old('email'), 'order' => old('order', $request->query('order'))]);
    }

    public function lookup(Request $request, string $shop, OrderFiles $files): RedirectResponse
    {
        $store = $this->guestStore($shop);
        $data = $request->validate(['email' => ['required', 'email', 'max:190'], 'order' => ['required', 'string', 'max:40']],
            ['email.required' => 'Enter your email.', 'email.email' => 'Enter a valid email.', 'order.required' => 'Enter your order number.']);
        [$order, $error] = $files->requestCode($store, $data['email'], $data['order'], $request->ip());
        if (! $order) {
            return back()->withInput($request->only('email', 'order'))->with('order_files_error', $error);
        }
        $request->session()->put($this->key($store, 'pending'), ['id' => $order->id, 'sent' => time()]);

        return redirect()->route('order-documents.code', ['shop' => $shop]);
    }

    public function code(Request $request, string $shop): Response|RedirectResponse
    {
        $store = $this->guestStore($shop);
        $order = $this->pending($request, $store);
        if (! $order) {
            return redirect()->route('order-documents.form', ['shop' => $shop]);
        }

        return $this->view($store, 'code', ['email' => self::mask((string) $order->email), 'error' => session('order_files_error'),
            'wait' => max(0, 60 - (time() - (int) $request->session()->get($this->key($store, 'pending'))['sent']))]);
    }

    public function verify(Request $request, string $shop, OrderFiles $files): RedirectResponse
    {
        $store = $this->guestStore($shop);
        $order = $this->pending($request, $store);
        if (! $order) {
            return redirect()->route('order-documents.form', ['shop' => $shop]);
        }
        $error = $files->checkCode($store, $order, (string) $request->input('code', ''), $request->ip());
        if ($error) {
            return back()->with('order_files_error', $error);
        }
        $request->session()->forget($this->key($store, 'pending'));
        $request->session()->regenerate();
        // One order at a time: a new verification replaces the last one.
        $request->session()->put($this->key($store, 'access'), ['id' => $order->id, 'until' => now()->addMinutes(OrderFiles::ACCESS_MINUTES)->getTimestamp()]);

        return redirect()->route('order-documents.show', ['shop' => $shop]);
    }

    public function resend(Request $request, string $shop, OrderFiles $files): RedirectResponse
    {
        $store = $this->guestStore($shop);
        $order = $this->pending($request, $store);
        $pending = $request->session()->get($this->key($store, 'pending'));
        if (! $order) {
            return redirect()->route('order-documents.form', ['shop' => $shop]);
        }
        if (time() - (int) $pending['sent'] < 60) {
            return back();
        }
        if (\Illuminate\Support\Facades\DB::table('order_file_codes')->where('order_file_order_id', $order->id)->where('created_at', '>=', now()->subHour())->count() >= OrderFiles::MAX_CODES) {
            return back()->with('order_files_error', 'too_many');
        }
        $files->sendCode($store, $order);
        $request->session()->put($this->key($store, 'pending'), ['id' => $order->id, 'sent' => time()]);

        return back()->with('order_files_error', 'resent');
    }

    public function show(Request $request, string $shop, OrderFiles $files): Response|RedirectResponse
    {
        $store = $this->guestStore($shop);
        $access = $request->session()->get($this->key($store, 'access'));
        $order = $access && $access['until'] > time() ? OrderFileOrder::where('store_id', $store->id)->find($access['id']) : null;
        if (! $order) {
            return redirect()->route('order-documents.form', ['shop' => $shop]);
        }

        return $this->view($store, 'show', ['order' => $order, 'items' => $files->items($order, 'guest'), 'email' => self::mask((string) $order->email),
            'minutes' => max(1, (int) ceil(($access['until'] - time()) / 60))]);
    }

    public function done(Request $request, string $shop): RedirectResponse
    {
        $store = $this->guestStore($shop);
        $request->session()->forget([$this->key($store, 'access'), $this->key($store, 'pending')]);

        return redirect()->route('order-documents.form', ['shop' => $shop]);
    }

    /** "priya@example.com" → "p•••a@example.com". */
    public static function mask(string $email): string
    {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $shown = mb_strlen($name) <= 2 ? mb_substr($name, 0, 1).'•••' : mb_substr($name, 0, 1).'•••'.mb_substr($name, -1);

        return $shown.'@'.$domain;
    }

    private function hasAccess(Request $request, OrderFileOrder $order): bool
    {
        $access = $request->hasSession() ? $request->session()->get('order_files.'.$order->store_id.'.access') : null;

        return $access && (int) $access['id'] === $order->id && $access['until'] > time();
    }

    private function pending(Request $request, Store $store): ?OrderFileOrder
    {
        $pending = $request->session()->get($this->key($store, 'pending'));
        // The code step lasts as long as the code.
        if (! $pending || time() - (int) $pending['sent'] > OrderFiles::CODE_MINUTES * 60 + 300) {
            return null;
        }

        return OrderFileOrder::where('store_id', $store->id)->find($pending['id']);
    }

    private function key(Store $store, string $what): string
    {
        return "order_files.{$store->id}.{$what}";
    }

    private function guestStore(string $shop): Store
    {
        $store = preg_match('/^[a-z0-9][a-z0-9-]{0,60}$/', $shop) ? Store::where('shop_domain', $shop.'.myshopify.com')->first() : null;
        $why = ! $store ? 'no store '.$shop : (! $store->isInstalled() ? 'not installed' : (! Features::enabled('order_files', $store) ? 'feature off' : (! OrderPage::files($store)['guest'] ? 'guest page off in settings' : null)));
        if ($why) {
            file_put_contents('php://stderr', "order files: guest page 404 ({$why})\n");
            abort(404);
        }

        return $store;
    }

    private function view(Store $store, string $step, array $data): Response
    {
        return response()->view('order-documents.'.$step, $data + ['store' => $store, 'shop' => OrderFiles::handle($store), 'shopName' => $store->name ?: $store->shop_domain,
            'text' => OrderPage::files($store)['text'], 'showSize' => OrderPage::files($store)['show_size'], 'showEmpty' => OrderPage::files($store)['show_empty']])
            ->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex')->header('Referrer-Policy', 'no-referrer');
    }
}
