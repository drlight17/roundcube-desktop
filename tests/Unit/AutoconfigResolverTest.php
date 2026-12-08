<?php

namespace Tests\Unit;

use App\Services\Mail\AutoconfigResolver;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AutoconfigResolverTest extends TestCase
{
    public function test_it_parses_thunderbird_autoconfig_xml(): void
    {
        Http::fake([
            'https://autoconfig.thunderbird.net/v1.1/example.com' => Http::response($this->xml(), 200),
        ]);

        $result = (new AutoconfigResolver())->resolve('user@example.com');

        $this->assertTrue($result['found']);
        $this->assertSame('ispdb', $result['source']);
        $this->assertSame('imap.example.com', $result['imap']['host']);
        $this->assertSame(993, $result['imap']['port']);
        $this->assertSame('ssl', $result['imap']['encryption']);
        $this->assertSame('user@example.com', $result['imap']['username']);
        $this->assertSame('smtp.example.com', $result['smtp']['host']);
        $this->assertSame(587, $result['smtp']['port']);
        $this->assertSame('starttls', $result['smtp']['encryption']);
    }

    public function test_invalid_domains_return_not_found(): void
    {
        Http::fake();

        $result = (new AutoconfigResolver())->resolve('user@localhost');

        $this->assertFalse($result['found']);
    }

    private function xml(): string
    {
        return <<<'XML'
<?xml version="1.0"?>
<clientConfig version="1.1">
  <emailProvider id="example.com">
    <displayName>Example Mail</displayName>
    <incomingServer type="imap">
      <hostname>imap.example.com</hostname>
      <port>993</port>
      <socketType>SSL</socketType>
      <username>%EMAILADDRESS%</username>
    </incomingServer>
    <outgoingServer type="smtp">
      <hostname>smtp.example.com</hostname>
      <port>587</port>
      <socketType>STARTTLS</socketType>
      <username>%EMAILADDRESS%</username>
    </outgoingServer>
  </emailProvider>
</clientConfig>
XML;
    }
}
