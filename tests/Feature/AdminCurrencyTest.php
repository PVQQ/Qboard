<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_supplies_the_currency_code_and_symbol_independently(): void
    {
        $admin = '/' . admin_setting('secure_path', hash('crc32b', config('app.key')));
        admin_setting(['currency' => 'CAD', 'currency_symbol' => 'CA$']);
        $this->get($admin)->assertOk()
            ->assertViewHas('currency', 'CAD')
            ->assertViewHas('currencySymbol', 'CA$')
            ->assertSee("currency_symbol: 'CA$'", false);
    }

    public function test_a_custom_currency_symbol_is_escaped_in_the_page_script(): void
    {
        $admin = '/' . admin_setting('secure_path', hash('crc32b', config('app.key')));
        admin_setting(['currency' => 'USD', 'currency_symbol' => "X'</script>"]);
        $this->get($admin)->assertOk()->assertDontSee("X'</script>", false)
            ->assertSee('\u003C\/script\u003E', false);
    }
}
