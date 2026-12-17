<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Mail\MailActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class MailActivityLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_mail_activity_log_is_switchable(): void
    {
        Log::spy();
        $log = app(MailActivityLog::class);

        Setting::set('mail_activity_log', '0');
        $log->log('poll.start', ['account_id' => 1]);
        Log::shouldNotHaveReceived('info');

        Setting::set('mail_activity_log', '1');
        $log->log('poll.start', ['account_id' => 1]);
        Log::shouldHaveReceived('info')->with('[mail-activity] poll.start', ['account_id' => 1])->once();
    }

    public function test_mail_activity_log_is_sent_to_the_app_console(): void
    {
        Http::fake();
        config([
            'nativephp-internal.running' => true,
            'nativephp-internal.api_url' => 'http://127.0.0.1:4000/api/',
            'nativephp-internal.secret' => 'secret',
        ]);
        Setting::set('mail_activity_log', '1');

        app(MailActivityLog::class)->log('poll.finished', ['unread' => 2]);

        Http::assertSent(fn ($request) => $request->url() === 'http://127.0.0.1:4000/api/debug/log'
            && $request['message'] === '[mail-activity] poll.finished'
            && $request['context'] === ['unread' => 2]);
    }
}
