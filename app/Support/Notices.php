<?php

namespace App\Support;

/**
 * Toast copy for the embedded app (section 2: global success and error copy).
 * Redirects carry ?notice=<key>; the layout shows the toast.
 */
class Notices
{
    public const MESSAGES = [
        'document_saved' => ['Document saved.', false],
        'order_page_saved' => ['Saved. Customers see it on their order page now.', false],
        'order_page_saved_later' => ['Saved. Shopify couldn\'t be reached, so customers see it after the next publish. Try saving again in a minute.', true],
        'order_files_types_saved' => ['File types saved.', false],
        'order_file_added' => ['File added. Email the customer when you\'ve added everything.', false],
        'order_file_removed' => ['File removed. Its download links stopped working.', false],
        'order_files_emailed' => ['Customer emailed.', false],
        'order_files_saved' => ['Saved without an email.', false],
        'order_files_email_failed' => ['The email couldn\'t be sent. The files are saved; try again in a minute.', true],
        'document_deleted' => ['Document deleted.', false],
        'document_test_sent' => ['Test email sent to you with the sample document.', false],
        'document_test_failed' => ['The test email couldn\'t be sent. Check the email provider in Internal Admin.', true],
        'saved' => ['Changes saved successfully.', false],
        'protect_checking' => ['Checking your products now. Alerts update in a minute or two.', false],
        'protect_importing' => ['Your products and orders are still importing. Alerts appear as soon as it finishes.', false],
        'url_recent' => ['Checked a moment ago. Your pages are also checked every few minutes.', false],
        'protect_recent' => ['Checked a few minutes ago. Growvia also checks by itself every hour.', false],
        'emailed' => ['Report emailed to you.', false],
        'ticket_created' => ['Ticket sent. We usually reply within one business day.', false],
        'reply_sent' => ['Reply sent.', false],
        'analytics_deleted' => ['All analytics data for your store was deleted.', false],
        'segment_created' => ['Segment added. Adjust its rules, then save.', false],
        'segment_archived' => ['Segment archived.', false],
        'segment_restored' => ['Segment restored.', false],
        'experiment_launched' => ['Test launched. Visitors are now split between the variants.', false],
        'experiment_pause' => ['Test paused. Everyone sees the control until you resume.', false],
        'experiment_resume' => ['Test resumed.', false],
        'experiment_stop' => ['Test stopped. The widget stays as published.', false],
        'experiment_apply' => ['Variant applied. The widget now shows it to everyone.', false],
        'retried' => ['Run retried. Check the log for the result.', false],
        'retry_failed' => ['The step failed again. The log shows why; it will retry on its own.', true],
        'analytics_connected' => ['Analytics is connected. New visits and orders will appear here.', false],
        'deleted' => ['The item was deleted successfully.', false],
        'invited' => ['Invite saved. They get this role when they first open Growvia.', false],
        'role_changed' => ['Role updated.', false],
        'access_removed' => ['Access removed.', false],
        'access_restored' => ['Access restored.', false],
        'rechecked' => ['Store capabilities re-checked.', false],
        'reconnected' => ['Shopify connection refreshed.', false],
        'created' => ['Draft created.', false],
        'published' => ['Your widget is live. Add or check its block in the Theme Editor.', false],
        'paused' => ['Widget paused.', false],
        'resumed' => ['Widget is live again.', false],
        'archived' => ['Widget archived.', false],
        'unarchived' => ['Widget restored from the archive.', false],
        'duplicated' => ['Widget duplicated.', false],
        'discarded' => ['Unsaved changes discarded.', false],
        'version_restored' => ['Version loaded into your draft. Publish to make it live.', false],
        'placement_checked' => ['Theme placement checked.', false],
        'orders_imported' => ['Recent orders imported. Pops show them on your store within a minute.', false],
        'orders_blocked' => ['Shopify hasn\'t approved Growvia to read orders yet. See the steps in the Sales pop panel.', true],
        'orders_scope' => ['Growvia needs permission to read orders. Reload the app and approve the updated permissions, then try again.', true],
        'bulk_done' => ['Changes applied.', false],
        'publish_unavailable' => ['This widget has no published version yet. Publish it from the builder first.', true],
        'invalid' => ['Fix the highlighted fields before publishing.', true],
        'plan_updated' => ['Your plan is active. Thanks for choosing Growvia!', false],
        'plan_pending' => ['We\'re waiting for Shopify to confirm your plan. This page updates once it does.', false],
        'network' => ['We couldn\'t complete that request. Please try again.', true],
        'permission' => ['You don\'t have permission to perform this action.', true],
        'shopify' => ['Your Shopify connection needs attention. Open Settings → Store to review it.', true],
        'invalid_color' => ['Colours must be hex values like #5b4bff.', true],
        'invalid_email' => ['Enter a valid email address.', true],
        'already_member' => ['That person already has access to Growvia.', true],
        'last_owner' => ['A store needs at least one owner.', true],
        'self' => ['You can\'t change your own role or access.', true],
        'upgrade_required' => ['Your store has passed its plan\'s sales limit. Upgrade to turn everything back on.', true],
        'plan_limit' => ['Your plan\'s limit for this feature is reached. Pause the one that\'s live or upgrade for unlimited.', true],
        'unexpected' => ['Something went wrong. Please try again. If it continues, contact support with the request ID.', true],
    ];

    public static function get(?string $key): ?array
    {
        return $key !== null ? (self::MESSAGES[$key] ?? null) : null;
    }

    /**
     * A Shopify failure as merchants should see it: Shopify's own explanation when it gave one
     * (e.g. a userErrors message), never the raw API response (that is reported to us instead).
     */
    public static function shopifyError(string $lead, \Throwable $e): string
    {
        $message = $e->getMessage();
        if (str_starts_with($message, 'Admin API errors') || str_contains($message, '{') || mb_strlen($message) > 200) {
            return $lead.'. Please try again in a moment; if it keeps happening, contact support from the Support page.';
        }

        return $lead.': '.$message;
    }
}
