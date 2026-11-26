<?php

namespace App\Console\Commands;

use App\Models\Automation\AutomationEmail;
use App\Models\Store;
use App\Services\Mail\EmailSender;
use App\Services\Mail\OutgoingEmail;
use Illuminate\Console\Command;

/**
 * Sends the emails workflows prepared, through the providers set up in the super admin.
 * Emails that can't go yet are retried with growing delays; after 3 days they expire.
 */
class SendEmails extends Command
{
    public const MAX_AGE_HOURS = 72;

    /** Minutes to wait before each retry. */
    private const BACKOFF = [1, 5, 15, 30, 60, 120, 240, 480];

    protected $signature = 'orderorbit:send-emails {--limit=200}';

    protected $description = 'Send prepared workflow emails through the configured email providers';

    public function handle(EmailSender $sender): int
    {
        if (\App\Support\Features::killed('automation_emails')) {
            $this->info('Automation emails are switched off (Internal Admin › Feature flags); they wait in the queue.');

            return self::SUCCESS;
        }
        $due = AutomationEmail::whereIn('status', ['queued', 'retrying', 'waiting_for_provider'])
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')->limit((int) $this->option('limit'))->get();
        $stores = Store::whereIn('id', $due->pluck('store_id')->unique())->get()->keyBy('id');
        $counts = ['sent' => 0, 'waiting' => 0, 'failed' => 0, 'expired' => 0];

        foreach ($due as $row) {
            $store = $stores[$row->store_id] ?? null;
            if ($store === null || ! $store->isInstalled()) {
                $row->forceFill(['status' => 'failed', 'error' => 'The store uninstalled the app.'])->save();
                $counts['failed']++;

                continue;
            }
            if ($row->created_at->lt(now()->subHours(self::MAX_AGE_HOURS))) {
                $row->forceFill(['status' => 'expired', 'error' => 'Not sent within '.(self::MAX_AGE_HOURS / 24).' days, so it was dropped rather than arriving late.'])->save();
                $counts['expired']++;

                continue;
            }
            if (! $row->to_email) {
                $row->forceFill(['status' => 'failed', 'error' => 'This customer has no email address.'])->save();
                $counts['failed']++;

                continue;
            }

            [$body, $attachments] = $this->documents($row);
            $result = $sender->send(OutgoingEmail::fromText($row->to_email, $row->subject, $body, [
                'fromName' => $store->name ?: null, 'replyTo' => $store->email ?: null, 'category' => 'automation', 'storeId' => $store->id,
                'attachments' => $attachments,
            ]));

            if ($result->ok()) {
                $row->forceFill(['status' => 'sent', 'sent_at' => now(), 'provider' => $result->provider->driver, 'message_id' => $result->messageId, 'error' => null, 'attempts' => $row->attempts + 1])->save();
                // Klaviyo (G31): "Workflow email sent" for the merchant's flows.
                if ($klaviyo = \App\Services\Integrations\Klaviyo::for($store)) {
                    app(\App\Services\Integrations\Klaviyo::class)->event($klaviyo, (string) $row->to_email, 'workflow_email_sent',
                        ['subject' => mb_substr((string) $row->subject, 0, 150), 'run' => $row->run_id], "workflow-email:{$row->id}");
                }
            } elseif ($result->status === 'failed') {
                $row->forceFill(['status' => 'failed', 'error' => $result->error, 'attempts' => $row->attempts + 1])->save();
            } else {
                $noProvider = str_contains((string) $result->error, 'No email provider') || str_contains((string) $result->error, 'switched off');
                $attempts = $noProvider ? $row->attempts : $row->attempts + 1;
                $row->forceFill([
                    'status' => $noProvider ? 'waiting_for_provider' : 'retrying', 'error' => $result->error, 'attempts' => $attempts,
                    'next_attempt_at' => now()->addMinutes($noProvider ? 5 : self::BACKOFF[min($attempts, count(self::BACKOFF)) - 1] ?? 480),
                ])->save();
            }
            $counts[$result->ok() ? 'sent' : ($result->status === 'failed' ? 'failed' : 'waiting')]++;
        }

        $this->info(collect($counts)->map(fn ($n, $k) => "{$n} {$k}")->implode(', '));

        return self::SUCCESS;
    }

    /**
     * Product documents (G42) for this email: PDFs attached when chosen and 10 MB or less in total,
     * otherwise a download link per document added under the message.
     *
     * @return array{0: string, 1: array}
     */
    private function documents(AutomationEmail $row): array
    {
        if (! $row->documents) {
            return [$row->body, []];
        }
        $issued = \App\Models\Documents\IssuedDocument::with('document')->where('store_id', $row->store_id)->whereIn('id', (array) $row->documents)->get()
            ->filter(fn ($d) => $d->document !== null)->values();
        if ($issued->isEmpty()) {
            return [$row->body, []];
        }

        $documents = app(\App\Services\Documents\ProductDocuments::class);
        // Uploaded files are checked by size first, so a large file is sent as a link without loading it.
        $uploaded = (int) $issued->sum(fn ($d) => $d->document->kind === 'file' ? (int) $d->document->file_size : 0);
        if ($row->documents_as === 'attach' && $uploaded <= \App\Services\Documents\ProductDocuments::MAX_ATTACH) {
            $files = [];
            $total = 0;
            foreach ($issued as $d) {
                $data = $documents->pdf($d);
                $total += strlen($data);
                $files[] = ['name' => $d->fileName(), 'mime' => $d->document->kind === 'file' ? ($d->document->file_mime ?: 'application/pdf') : 'application/pdf', 'data' => $data];
            }
            if ($total <= \App\Services\Documents\ProductDocuments::MAX_ATTACH) {
                return [$row->body, $files];
            }
        }

        $links = $issued->map(fn ($d) => '- '.$d->document->name.($d->serial ? ' ('.$d->serial.')' : '').': '.$d->url())->implode("\n");
        $until = $issued->min('expires_at');

        return [rtrim($row->body)."\n\nYour documents".($until->year < now()->addYears(50)->year ? ' (links work until '.$until->format('j M Y').')' : '').":\n".$links, []];
    }
}
