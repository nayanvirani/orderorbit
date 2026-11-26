<?php

namespace App\Support;

use Illuminate\Support\Facades\Session;

/**
 * Growvia's own captcha for public forms (no third-party service, so no cookies or tracking for
 * visitors): a small sum shown with the form, the answer kept only on the server (hashed in the
 * session), usable once, and only between 3 seconds and 2 hours after the form was shown (bots
 * post instantly; old pages can't be replayed).
 */
class Captcha
{
    public const MIN_SECONDS = 3;

    public const MAX_SECONDS = 7200;

    /** A new question for the form ("What is 7 + 4?"); replaces the previous one. */
    public static function question(string $form): string
    {
        $a = random_int(2, 9);
        $b = random_int(1, 9);
        Session::put("captcha.{$form}", ['answer' => hash('sha256', (string) ($a + $b).config('app.key')), 'at' => time()]);

        return "What is {$a} + {$b}?";
    }

    /** Null when the answer is right and in time, else what to tell the person. The question is used up either way. */
    public static function check(string $form, mixed $answer): ?string
    {
        $saved = Session::pull("captcha.{$form}");
        if (! is_array($saved) || empty($saved['answer'])) {
            return 'The check expired. Please answer the new question.';
        }
        $age = time() - (int) $saved['at'];
        if ($age < self::MIN_SECONDS || $age > self::MAX_SECONDS) {
            return 'Please answer the new question and send again.';
        }
        $given = trim((string) $answer);
        if (! preg_match('/^\d{1,3}$/', $given) || ! hash_equals($saved['answer'], hash('sha256', $given.config('app.key')))) {
            return 'That answer isn\'t right. Please try the new question.';
        }

        return null;
    }
}
