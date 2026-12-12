<?php

namespace Tests\Unit;

use App\Models\Account;
use App\Services\Roundcube\RoundcubeManager;
use App\Services\Roundcube\RoundcubeServer;
use Mockery;
use Tests\TestCase;

class RoundcubeManagerTest extends TestCase
{
    public function test_urls_carry_the_account_id_for_the_preview_watermark(): void
    {
        $account = new Account([
            'name' => 'Work',
            'desktop_token' => 'token-abc',
        ]);
        $account->forceFill(['id' => 12]);

        $server = Mockery::mock(RoundcubeServer::class);
        $server->shouldReceive('ensureRunning')->andReturn(4567);

        $manager = new RoundcubeManager($server);

        $url = $manager->url($account, ['_task' => 'mail']);

        $this->assertStringContainsString('_desktop_token=token-abc', $url);
        $this->assertStringContainsString('_desktop_account_id=12', $url);
        $this->assertStringContainsString('_task=mail', $url);

        $messageUrl = $manager->messageUrl($account, 9);

        $this->assertStringContainsString('_desktop_account_id=12', $messageUrl);
        $this->assertStringContainsString('_uid=9', $messageUrl);
    }
}
