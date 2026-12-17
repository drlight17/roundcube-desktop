<?php

namespace App\Services\Mail;

use App\Models\Setting;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Detailed mail check, notification and unread-counter logging. Off by default;
 * enabled from the settings page. Writes to the application log (laravel.log).
 */
class MailActivityLog
{
    public function enabled(): bool
    {
        try {
            return Setting::bool('mail_activity_log', false);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function log(string $event, array $context = []): void
    {
        if (!$this->enabled()) {
            return;
        }

        try {
            Log::info('[mail-activity] ' . $event, $context);
        } catch (Throwable) {
            // Logging must never break mail handling.
        }

        $this->toConsole($event, $context);
    }

    /**
     * Mirror the entry to the Electron app console through NativePHP's log
     * bridge (the same endpoint the framework LogWatcher uses).
     *
     * @param  array<string, mixed>  $context
     */
    protected function toConsole(string $event, array $context): void
    {
        if (!config('nativephp-internal.running')) {
            return;
        }

        try {
            $base = rtrim((string) config('nativephp-internal.api_url', 'http://localhost:4000/api/'), '/');

            \Illuminate\Support\Facades\Http::asJson()
                ->timeout(2)
                ->withHeaders(['X-NativePHP-Secret' => (string) config('nativephp-internal.secret')])
                ->post($base . '/debug/log', [
                    'level' => 'info',
                    'message' => '[mail-activity] ' . $event,
                    'context' => $context,
                ]);
        } catch (Throwable) {
            // Console output is best effort and must never break mail handling.
        }
    }
}
