<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Desktop\UnreadPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnreadPreferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_count_all_folders_and_show_everywhere(): void
    {
        $preferences = new UnreadPreferences();

        $this->assertSame('all', $preferences->scope());
        $this->assertTrue($preferences->countsAllFolders());
        $this->assertSame(array_keys(UnreadPreferences::PLACES), $preferences->displays());
    }

    public function test_scope_and_display_preferences_are_honored(): void
    {
        Setting::set('unread_scope', 'inbox');
        Setting::set('unread_display', json_encode(['toolbar', 'accounts']));

        $preferences = new UnreadPreferences();

        $this->assertSame('inbox', $preferences->scope());
        $this->assertFalse($preferences->countsAllFolders());
        $this->assertSame(['toolbar', 'accounts'], $preferences->displays());
        $this->assertTrue($preferences->shows('toolbar'));
        $this->assertFalse($preferences->shows('tray'));
    }

    public function test_invalid_display_json_falls_back_to_all_places(): void
    {
        Setting::set('unread_display', '{not-json');

        $this->assertSame(array_keys(UnreadPreferences::PLACES), (new UnreadPreferences())->displays());
    }
}
