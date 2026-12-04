<?php

namespace Tests\Feature;

use Tests\TestCase;

class LanguageSyncTest extends TestCase
{
    public function test_default_dashboard_renders_in_indonesian(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('<html lang="id">', false)
            ->assertSee('Stasiun Kota')
            ->assertSee('Rentang Prakiraan')
            ->assertSee('Simulasi API Down')
            ->assertSee('Detail Prakiraan Harian')
            ->assertSee('window.__I18N__', false)
            ->assertSee('/lang/id', false)
            ->assertSee('/lang/en', false);
    }

    public function test_query_param_lang_en_renders_english_and_sets_plain_shared_cookie(): void
    {
        $response = $this->get('/?lang=en');

        $response->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertSee('City Station')
            ->assertSee('Forecast Range')
            ->assertSee('Simulate API Down')
            ->assertSee('Daily Forecast Details')
            ->assertSee('Copy cURL')
            ->assertPlainCookie('mukrim_lang', 'en');

        $cookie = $response->getCookie('mukrim_lang', false);
        $this->assertNotNull($cookie);
        $this->assertSame('en', $cookie->getValue());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertFalse($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
    }

    public function test_shared_cookie_uses_root_domain_on_mukrim_subdomain(): void
    {
        $response = $this->get('https://weather.mukrim.my.id/?lang=en');

        $response->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertPlainCookie('mukrim_lang', 'en');

        $cookie = $response->getCookie('mukrim_lang', false);
        $this->assertNotNull($cookie);
        $this->assertSame('.mukrim.my.id', $cookie->getDomain());
        $this->assertTrue($cookie->isSecure());
        $this->assertFalse($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
    }

    public function test_unencrypted_mukrim_lang_cookie_renders_english_automatically(): void
    {
        $response = $this->withUnencryptedCookie('mukrim_lang', 'en')->get('/');

        $response->assertOk()
            ->assertSee('<html lang="en">', false)
            ->assertSee('City Station')
            ->assertSee('Simulate API Down')
            ->assertSee('Data Source &amp; Cache Status', false);
    }

    public function test_lang_switch_route_switches_back_to_id_sets_cookie_and_strips_lang_query_param(): void
    {
        $response = $this->withUnencryptedCookie('mukrim_lang', 'en')
            ->from('/?lang=en&city=jakarta')
            ->get('/lang/id');

        $response->assertRedirect('/?city=jakarta')
            ->assertPlainCookie('mukrim_lang', 'id');

        $cookie = $response->getCookie('mukrim_lang', false);
        $this->assertNotNull($cookie);
        $this->assertSame('id', $cookie->getValue());

        $followUp = $this->withUnencryptedCookie('mukrim_lang', 'id')->get('/');
        $followUp->assertOk()
            ->assertSee('<html lang="id">', false)
            ->assertSee('Stasiun Kota')
            ->assertSee('Simulasi API Down');
    }

    public function test_lang_switch_route_rejects_unsupported_locale(): void
    {
        $this->get('/lang/fr')->assertNotFound();
    }
}
