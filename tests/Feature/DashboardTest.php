<?php

namespace Tests\Feature;

use Tests\TestCase;

class DashboardTest extends TestCase
{
    public function test_dashboard_page_renders_controls_cities_charts_and_api_explorer(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('Nusantara Weather API')
            ->assertSee('Makassar')
            ->assertSee('Gowa')
            ->assertSee('Jakarta')
            ->assertSee('Simulasi API Down')
            ->assertSee('Internal REST API Explorer')
            ->assertSee('/api/weather/cities', false)
            ->assertSee('/api/weather/cache/clear', false);
    }
}
