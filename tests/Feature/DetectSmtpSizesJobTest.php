<?php

namespace Tests\Feature;

use App\Jobs\DetectSmtpSizesJob;
use App\Models\Account;
use App\Services\Mail\SmtpConnectionTester;
use App\Services\Roundcube\RoundcubeConfigWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class DetectSmtpSizesJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_fills_missing_smtp_message_sizes(): void
    {
        $account = Account::create([
            'name' => 'Work',
            'email' => 'work@example.com',
            'imap_host' => 'imap.example.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'imap_username' => 'work@example.com',
            'imap_password' => 'secret',
            'imap_verify_tls' => true,
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'smtp_username' => 'work@example.com',
            'smtp_password' => 'secret',
            'smtp_verify_tls' => true,
        ]);

        $tester = Mockery::mock(SmtpConnectionTester::class);
        $tester->shouldReceive('detectMaxMessageSize')->once()->andReturn(35882577);

        $writer = Mockery::mock(RoundcubeConfigWriter::class);
        $writer->shouldReceive('write')->once()->with(Mockery::on(fn ($item) => $item->is($account)));

        (new DetectSmtpSizesJob())->handle($tester, $writer);

        $this->assertSame(35882577, $account->fresh()->smtp_max_message_size);
    }
}
