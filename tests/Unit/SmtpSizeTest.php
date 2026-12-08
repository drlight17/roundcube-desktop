<?php

namespace Tests\Unit;

use App\Services\Mail\SmtpConnectionTester;
use Tests\TestCase;

class SmtpSizeTest extends TestCase
{
    public function test_it_parses_the_size_capability(): void
    {
        $response = "250-smtp.example.com\r\n250-SIZE 35882577\r\n250-8BITMIME\r\n250 HELP";

        $this->assertSame(35882577, SmtpConnectionTester::parseMaxMessageSize($response));
    }

    public function test_missing_or_zero_size_returns_null(): void
    {
        $this->assertNull(SmtpConnectionTester::parseMaxMessageSize("250-smtp.example.com\r\n250 HELP"));
        $this->assertNull(SmtpConnectionTester::parseMaxMessageSize("250-SIZE 0\r\n250 HELP"));
    }
}
