<?php

namespace App\Support;

use App\Mail\SsoClaimCodeMail;
use App\Notifications\StepUpCode;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Laravel\Jetstream\Mail\TeamInvitation;

/**
 * EA-3 (E-08): when the mailer only writes email to the application log (MAIL_MAILER=log, or a log mailer as the
 * default), mail that carries a secret (a one-time code, a reset or sign-up link) must not land in that log: the
 * server-logs workflow tails it into GitHub Actions output. Such messages keep their subject and recipient, and their
 * body is replaced by a line saying it was hidden. Every other message is untouched.
 */
final class MailSafety
{
    /** Messages whose body holds a secret. Matched on the notification or mailable class. */
    public const SENSITIVE = [
        StepUpCode::class,
        SsoClaimCodeMail::class,
        ResetPassword::class,
        VerifyEmail::class,
        TeamInvitation::class,
    ];

    public const HIDDEN = 'The body of this message is hidden: this server\'s mailer only writes email to its log, and the message held a one-time code or a private link.';

    public static function listen(): void
    {
        Event::listen(MessageSending::class, static function (MessageSending $event): void {
            if (! self::writesToLog()) {
                return;
            }

            $class = $event->data['__laravel_notification'] ?? $event->data['__laravel_mailable'] ?? null;

            if (! is_string($class) || ! self::sensitive($class)) {
                return;
            }

            $event->message->text(self::HIDDEN);
            $event->message->html(null);
        });
    }

    /** Whether the default mailer writes to the log instead of sending. */
    public static function writesToLog(): bool
    {
        $mailer = (string) config('mail.default');

        return $mailer === 'log' || config("mail.mailers.{$mailer}.transport") === 'log';
    }

    private static function sensitive(string $class): bool
    {
        foreach (self::SENSITIVE as $sensitive) {
            if ($class === $sensitive || is_subclass_of($class, $sensitive)) {
                return true;
            }
        }

        return false;
    }
}
