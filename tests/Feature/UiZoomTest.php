<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\Desktop\UiZoom;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UiZoomTest extends TestCase
{
    use RefreshDatabase;

    public function test_zoom_steps_and_clamps(): void
    {
        $zoom = new UiZoom();

        Setting::set('ui_zoom', '0.9');
        $this->assertSame(1.0, $zoom->change('in'));

        Setting::set('ui_zoom', '0.5');
        $this->assertSame(0.5, $zoom->change('out'));

        Setting::set('ui_zoom', '2.0');
        $this->assertSame(2.0, $zoom->change('in'));

        Setting::set('ui_zoom', '1.3');
        $this->assertSame(1.0, $zoom->change('reset'));
    }

    public function test_zoom_endpoint_persists_the_factor(): void
    {
        $this->postJson(route('desktop.zoom'), ['direction' => 'in'])
            ->assertOk()
            ->assertJson(['zoom' => 1.1]);

        $this->assertSame('1.1', Setting::get('ui_zoom'));
    }

    public function test_zoom_is_reapplied_from_the_persisted_default(): void
    {
        Setting::set('ui_zoom', '1.4');

        $this->postJson(route('desktop.zoom.apply'))
            ->assertOk()
            ->assertJson(['zoom' => 1.4]);
    }

    public function test_invalid_zoom_direction_is_rejected(): void
    {
        $this->postJson(route('desktop.zoom'), ['direction' => 'sideways'])
            ->assertUnprocessable();
    }
}
