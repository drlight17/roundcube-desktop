<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AutoconfigTest extends TestCase
{
    public function test_autoconfig_endpoint_returns_detected_servers(): void
    {
        Http::fake([
            'https://autoconfig.thunderbird.net/v1.1/example.com' => Http::response($this->xml(), 200),
        ]);

        $this->postJson(route('desktop.accounts.autoconfig'), ['email' => 'user@example.com'])
            ->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('imap.host', 'imap.example.com')
            ->assertJsonPath('smtp.host', 'smtp.example.com');
    }

    public function test_invalid_email_is_rejected(): void
    {
        $this->postJson(route('desktop.accounts.autoconfig'), ['email' => 'not-an-email'])
            ->assertUnprocessable();
    }

    private function xml(): string
    {
        return <<<'XML'
<?xml version="1.0"?>
<clientConfig version="1.1">
  <emailProvider id="example.com">
    <incomingServer type="imap">
      <hostname>imap.example.com</hostname>
      <port>993</port>
      <socketType>SSL</socketType>
      <username>%EMAILADDRESS%</username>
    </incomingServer>
    <outgoingServer type="smtp">
      <hostname>smtp.example.com</hostname>
      <port>465</port>
      <socketType>SSL</socketType>
      <username>%EMAILADDRESS%</username>
    </outgoingServer>
  </emailProvider>
</clientConfig>
XML;
    }
}
