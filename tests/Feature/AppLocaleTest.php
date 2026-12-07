<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Desktop\AppLocale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppLocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_defaults_to_english(): void
    {
        $locale = new AppLocale();

        $this->assertSame('en', $locale->current());
        $this->assertSame('en_US', $locale->roundcubeLocale());
    }

    public function test_russian_locale_is_applied(): void
    {
        Setting::set('app_locale', 'ru');

        $locale = new AppLocale();
        $locale->apply();

        $this->assertSame('ru', $locale->current());
        $this->assertSame('ru_RU', $locale->roundcubeLocale());
        $this->assertSame('ru', app()->getLocale());
    }

    public function test_unknown_locale_falls_back_to_english(): void
    {
        Setting::set('app_locale', 'xx');

        $this->assertSame('en', (new AppLocale())->current());
    }
}
