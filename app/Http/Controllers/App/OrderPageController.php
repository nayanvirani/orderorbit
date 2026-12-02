<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\OrderFiles\OrderFile;
use App\Models\OrderFiles\OrderFileOrder;
use App\Models\Store;
use App\Services\OrderPage\OrderFiles;
use App\Services\OrderPage\OrderPage;
use App\Support\Features;
use App\Support\Spa\Page;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Automation › Order progress (the tracker on every order's page) and Automation › Order files
 * (documents for each item of an order, seen only by that order's customer).
 */
class OrderPageController extends Controller
{
    public function progress(Store $store): Page
    {
        abort_unless(Features::enabled('order_progress', $store), 404);

        return page('automation/order-progress', [
            'settings' => OrderPage::progress($store),
            'labelNames' => array_map(fn ($l) => $l[0], OrderPage::PROGRESS_LABELS),
        ]);
    }

    public function saveProgress(Request $request, Store $store): RedirectResponse
    {
        abort_unless(Features::enabled('order_progress', $store), 404);
        $data = $request->validate([
            'active' => ['boolean'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'total_days' => ['required', 'integer', 'min:1', 'max:365'],
            'counting' => ['required', 'in:calendar,business'],
            'split' => ['required', 'in:auto,custom'],
            'steps' => ['required', 'array', 'min:1', 'max:10'],
            'steps.*.name' => ['required', 'string', 'max:40'],
            'steps.*.days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'labels' => ['array'],
            'labels.*.show' => ['boolean'],
            'labels.*.text' => ['nullable', 'string', 'max:200'],
        ], ['steps.*.name.required' => 'Give every step a name.']);
        if ($data['split'] === 'auto' && $data['total_days'] < count($data['steps'])) {
            throw ValidationException::withMessages(['total_days' => 'Use at least one day for each step.']);
        }
        $steps = array_map(fn ($s) => ['name' => trim($s['name']), 'days' => (int) ($s['days'] ?? 1)], array_values($data['steps']));
        $labels = [];
        foreach (OrderPage::PROGRESS_LABELS as $key => [, $default]) {
            $labels[$key] = ['show' => (bool) ($data['labels'][$key]['show'] ?? true)] + ($default === null ? [] : ['text' => trim((string) ($data['labels'][$key]['text'] ?? '')) ?: $default]);
        }
        OrderPage::save($store, 'progress', [
            'active' => (bool) ($data['active'] ?? false), 'color' => $data['color'] ?? '#5b45f0', 'counting' => $data['counting'], 'split' => $data['split'], 'steps' => $steps, 'labels' => $labels,
            'total_days' => $data['split'] === 'custom' ? array_sum(array_column($steps, 'days')) : (int) $data['total_days'],
        ]);
        $published = OrderPage::publish($store);

        return redirect()->to(app_route('app.automation.progress', ['notice' => $published ? 'order_page_saved' : 'order_page_saved_later']));
    }

    public function files(Request $request, Store $store): Page
    {
        abort_unless(Features::enabled('order_files', $store), 404);
        $orders = OrderFileOrder::where('store_id', $store->id)->whereHas('files')->withCount('files')->orderByDesc('updated_at')->limit(25)->get();

        return page('automation/order-files', [
            'types' => OrderFiles::types($store)->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'accepts' => $t->accepts, 'notify' => (bool) $t->notify])->values(),
            'settings' => OrderPage::files($store),
            'orders' => $orders->map(fn ($o) => ['name' => $o->order_name, 'files' => $o->files_count, 'updated' => $o->updated_at?->toIso8601String()])->values(),
            'guestUrl' => route('order-documents.form', ['shop' => OrderFiles::handle($store)]),
            'downloads' => DB::table('order_file_downloads')->where('store_id', $store->id)->where('created_at', '>=', now()->subDays(30))->count(),
            'notFound' => $request->query('missing'),
        ]);
    }

    public function saveTypes(Request $request, Store $store): RedirectResponse
    {
        abort_unless(Features::enabled('order_files', $store), 404);
        $data = $request->validate([
            'types' => ['array', 'max:30'],
            'types.*.id' => ['nullable', 'integer'],
            'types.*.name' => ['required', 'string', 'max:80'],
            'types.*.accepts' => ['required', \Illuminate\Validation\Rule::in(['pdf', 'image', 'pdf,image'])],
            'types.*.notify' => ['boolean'],
        ], ['types.*.name.required' => 'Give every file type a name.']);
        $keep = [];
        foreach (array_values($data['types'] ?? []) as $i => $t) {
            $row = ['name' => trim($t['name']), 'accepts' => $t['accepts'], 'notify' => (bool) ($t['notify'] ?? true), 'position' => $i, 'updated_at' => now()];
            $id = ! empty($t['id']) ? DB::table('order_file_types')->where('store_id', $store->id)->where('id', $t['id'])->value('id') : null;
            if ($id) {
                DB::table('order_file_types')->where('id', $id)->update($row);
            } else {
                $id = DB::table('order_file_types')->insertGetId($row + ['store_id' => $store->id, 'created_at' => now()]);
            }
            $keep[] = $id;
        }
        // Files already added keep their type's name when a type is removed.
        DB::table('order_file_types')->where('store_id', $store->id)->whereNotIn('id', $keep ?: [0])->delete();

        return redirect()->to(app_route('app.automation.files', ['notice' => 'order_files_types_saved']));
    }

    public function saveFilesSettings(Request $request, Store $store): RedirectResponse
    {
        abort_unless(Features::enabled('order_files', $store), 404);
        $data = $request->validate([
            'account' => ['boolean'], 'guest' => ['boolean'], 'show_empty' => ['boolean'], 'email' => ['boolean'], 'show_size' => ['boolean'],
            'text' => ['array'], 'text.*' => ['nullable', 'string', 'max:200'],
        ]);
        $text = [];
        foreach (OrderPage::FILES_TEXT as $key => $default) {
            $text[$key] = trim((string) ($data['text'][$key] ?? '')) ?: $default;
        }
        OrderPage::save($store, 'files', [
            'account' => (bool) ($data['account'] ?? true), 'guest' => (bool) ($data['guest'] ?? true), 'show_empty' => (bool) ($data['show_empty'] ?? true),
            'email' => (bool) ($data['email'] ?? true), 'show_size' => (bool) ($data['show_size'] ?? false), 'text' => $text,
        ]);
        $published = OrderPage::publish($store);

        return redirect()->to(app_route('app.automation.files', ['notice' => $published ? 'order_page_saved' : 'order_page_saved_later']));
    }

    /** Opens an order by its number, from Shopify (so the items and the customer are current). */
    public function order(Request $request, Store $store, OrderFiles $service): Page|RedirectResponse
    {
        abort_unless(Features::enabled('order_files', $store), 404);
        $name = (string) $request->query('order', '');
        try {
            $order = $service->findOrder($store, $name);
        } catch (\Throwable $e) {
            report($e);
            \Illuminate\Support\Facades\Log::channel('stderr')->warning('order files: Shopify order lookup failed', ['store' => $store->id, 'error' => mb_substr($e->getMessage(), 0, 500)]);
            $order = null;
        }
        if (! $order) {
            return redirect()->to(app_route('app.automation.files', ['missing' => mb_substr($name, 0, 30)]));
        }
        $record = $service->remember($store, $order);
        $files = $record->files()->orderBy('created_at')->get()->groupBy('line_id');
        AuditLog::viewed('order files', $store, ['order' => $record->order_name]);

        return page('automation/order-files-order', [
            'order' => ['id' => $record->id, 'name' => $record->order_name, 'cancelled' => $order['cancelled'], 'fulfillment' => $order['fulfillment'],
                'has_email' => (bool) $record->email, 'has_customer' => (bool) $record->customer_id,
                'created_at' => $order['created_at'], 'notified_at' => $record->notified_at?->toIso8601String()],
            'lines' => array_map(fn ($l) => $l + ['files' => ($files[(string) $l['id']] ?? collect())->map(fn (OrderFile $f) => [
                'id' => $f->id, 'type' => $f->type_name, 'type_id' => $f->order_file_type_id, 'name' => $f->file_name, 'size' => OrderFiles::size($f->file_size),
                'added' => $f->created_at?->toIso8601String(), 'notified' => $f->notified,
                'downloads' => DB::table('order_file_downloads')->where('order_file_id', $f->id)->count(),
            ])->values()->all()], $record->lines ?? []),
            'types' => OrderFiles::types($store)->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'accepts' => $t->accepts])->values(),
            'pending' => $record->files()->where('notified', false)->count(),
            'emailOn' => OrderPage::files($store)['email'],
            'maxMb' => OrderFiles::MAX_MB,
        ]);
    }

    public function upload(Request $request, Store $store, int $order, OrderFiles $service): RedirectResponse
    {
        abort_unless(Features::enabled('order_files', $store), 404);
        $record = OrderFileOrder::where('store_id', $store->id)->findOrFail($order);
        $request->validate(['line_id' => ['required', 'string', 'max:40'], 'type_id' => ['required', 'integer'], 'file' => ['required', 'file']],
            ['file.required' => 'Choose a file.', 'type_id.required' => 'Choose a file type.']);
        if ($error = $service->upload($store, $record, (string) $request->input('line_id'), (int) $request->input('type_id'), $request->file('file'), $request->attributes->get('storeUser')?->email)) {
            throw ValidationException::withMessages(['file' => $error]);
        }
        $record->touch();
        AuditLog::record('order_files.added', $store, ['order' => $record->order_name]);

        return redirect()->to(app_route('app.automation.files.order', ['order' => $record->order_name, 'notice' => 'order_file_added']));
    }

    public function remove(Store $store, int $order, int $file, OrderFiles $service): RedirectResponse
    {
        abort_unless(Features::enabled('order_files', $store), 404);
        $record = OrderFileOrder::where('store_id', $store->id)->findOrFail($order);
        $service->remove($record->files()->findOrFail($file));
        AuditLog::record('order_files.removed', $store, ['order' => $record->order_name]);

        return redirect()->to(app_route('app.automation.files.order', ['order' => $record->order_name, 'notice' => 'order_file_removed']));
    }

    public function notify(Request $request, Store $store, int $order, OrderFiles $service): RedirectResponse
    {
        abort_unless(Features::enabled('order_files', $store), 404);
        $record = OrderFileOrder::where('store_id', $store->id)->findOrFail($order);
        $notifiable = $record->files()->where('notified', false)
            ->whereIn('order_file_type_id', DB::table('order_file_types')->where('store_id', $store->id)->where('notify', true)->select('id'))->exists();
        if ($request->boolean('email', true) && OrderPage::files($store)['email'] && $notifiable && $record->email) {
            $sent = $service->notify($store, $record);

            return redirect()->to(app_route('app.automation.files.order', ['order' => $record->order_name, 'notice' => $sent ? 'order_files_emailed' : 'order_files_email_failed']));
        }
        // Emails off, or no file type that emails: nothing to send, so the button goes away.
        $record->files()->update(['notified' => true]);

        return redirect()->to(app_route('app.automation.files.order', ['order' => $record->order_name, 'notice' => 'order_files_saved']));
    }
}
