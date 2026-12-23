<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Desktop\UpdateChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UpdateCheckerTest extends TestCase
{
    use RefreshDatabase;

    public function test_detects_newer_github_release(): void
    {
        config(['nativephp.version' => '0.1.0']);

        Http::fake([
            'api.github.com/*' => Http::response([[
                'tag_name' => 'v0.2.0',
                'html_url' => 'https://github.com/drlight17/roundcube-desktop/releases/tag/v0.2.0',
                'name' => '0.2.0',
                'body' => 'Fixes and improvements in this release.',
                'published_at' => '2026-12-23T10:00:00Z',
                'draft' => false,
                'prerelease' => false,
            ]]),
        ]);

        $checker = app(UpdateChecker::class);
        $result = $checker->check(true);

        $this->assertTrue($result['available']);
        $this->assertSame('0.2.0', $result['latest_version']);
        $this->assertSame('https://github.com/drlight17/roundcube-desktop/releases/tag/v0.2.0', $result['release_url']);
        $this->assertSame('Fixes and improvements in this release.', $result['release_body']);
    }

    public function test_does_not_report_update_for_same_or_older_version(): void
    {
        $checker = app(UpdateChecker::class);

        $this->assertFalse($checker->isNewer('v0.1', '0.1.0'));
        $this->assertFalse($checker->isNewer('0.0.9', '0.1.0'));
        $this->assertTrue($checker->isNewer('0.1.1', '0.1.0'));
    }

    public function test_release_notes_render_markdown_and_html(): void
    {
        $checker = app(UpdateChecker::class);
        $body = "**Bold** <b>html</b>\n\n- item\n\n[link](https://example.com)";

        $html = $checker->releaseHtml($body);
        $text = $checker->releasePlainText($body);

        $this->assertStringContainsString('<strong>Bold</strong>', $html);
        $this->assertStringContainsString('<b>html</b>', $html);
        $this->assertStringContainsString('Bold html', $text);
        $this->assertStringContainsString('• item', $text);
        $this->assertStringContainsString('link (https://example.com)', $text);
        $this->assertStringNotContainsString('<', $text);
    }

    public function test_ignores_release_marked_prerelease_on_github(): void
    {
        config(['nativephp.version' => '0.1.0']);

        Http::fake([
            'api.github.com/*' => Http::response([
                [
                    'tag_name' => 'v0.3.0',
                    'html_url' => 'https://github.com/drlight17/roundcube-desktop/releases/tag/v0.3.0',
                    'name' => '0.3.0 pre-release',
                    'body' => 'Pre-release',
                    'draft' => false,
                    'prerelease' => true,
                ],
                [
                    'tag_name' => 'v0.1.0',
                    'html_url' => 'https://github.com/drlight17/roundcube-desktop/releases/tag/v0.1.0',
                    'name' => '0.1.0',
                    'body' => 'Current stable',
                    'draft' => false,
                    'prerelease' => false,
                ],
            ]),
        ]);

        $result = app(UpdateChecker::class)->check(true);

        $this->assertFalse($result['available']);
        $this->assertFalse($result['prerelease']);
        $this->assertSame('v0.1.0', $result['latest_tag']);
    }

    public function test_no_stable_release_clears_old_available_cache(): void
    {
        config(['nativephp.version' => '0.1.0']);
        Setting::set(UpdateChecker::SETTING_KEY, json_encode([
            'checked_at' => time(),
            'available' => true,
            'latest_tag' => '0.1.1',
            'release_url' => 'https://example.test/release',
        ]));

        Http::fake([
            'api.github.com/*' => Http::response([
                [
                    'tag_name' => '0.1.1',
                    'html_url' => 'https://github.com/drlight17/roundcube-desktop/releases/tag/0.1.1',
                    'name' => 'test',
                    'prerelease' => true,
                    'draft' => false,
                ],
            ]),
        ]);

        $result = app(UpdateChecker::class)->check(true);

        $this->assertFalse($result['available']);
        $this->assertSame('', $result['latest_tag']);
    }

    public function test_about_page_shows_update_available_banner(): void
    {
        config(['nativephp.version' => '0.1.0']);
        Http::fake([
            'api.github.com/*' => Http::response([[
                'tag_name' => 'v0.2.0',
                'html_url' => 'https://github.com/drlight17/roundcube-desktop/releases/tag/v0.2.0',
                'name' => '0.2.0',
                'body' => 'Release description text',
                'draft' => false,
                'prerelease' => false,
            ]]),
        ]);

        $this->get(route('desktop.about'))
            ->assertOk()
            ->assertSee(__('app.about.update_available', ['version' => '0.2.0']))
            ->assertSee('Release description text')
            ->assertSee('https://github.com/drlight17/roundcube-desktop/releases/tag/v0.2.0');
    }
}
