<?php

namespace Tests\Feature;

use Native\Desktop\Facades\Shell;
use Tests\TestCase;

class ExternalLinksTest extends TestCase
{
    public function test_allowed_external_links_open_in_the_os_browser(): void
    {
        Shell::fake();

        $this->postJson(route('desktop.open-external'), [
            'url' => 'https://github.com/drlight17/roundcube-desktop',
        ])->assertNoContent();

        Shell::assertOpenedExternal('https://github.com/drlight17/roundcube-desktop');
    }

    public function test_untrusted_external_hosts_are_rejected(): void
    {
        Shell::fake();

        $this->postJson(route('desktop.open-external'), [
            'url' => 'https://example.com',
        ])->assertUnprocessable();
    }
}
