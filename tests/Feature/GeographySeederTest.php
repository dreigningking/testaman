<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Currency;
use Database\Seeders\GeographySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GeographySeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_geography_seeder_extracts_currencies_and_populates_country_json_and_billing_fields(): void
    {
        $this->seed(GeographySeeder::class);
        $this->seed(GeographySeeder::class);

        $this->assertDatabaseCount('currencies', 154);
        $this->assertDatabaseCount('countries', 250);

        $paystackCodes = ['NGN', 'USD', 'GHS', 'ZAR', 'KES', 'XOF'];
        foreach ($paystackCodes as $code) {
            $currency = Currency::where('currency_code', $code)->firstOrFail();
            $this->assertSame('paystack', $currency->payment_gateway);
        }

        $flutterwaveCodes = ['UGX', 'TZS', 'RWF', 'XAF', 'ZMW', 'EGP', 'GBP', 'EUR', 'CAD', 'INR', 'COP'];
        foreach ($flutterwaveCodes as $code) {
            $currency = Currency::where('currency_code', $code)->firstOrFail();
            $this->assertSame('flutterwave', $currency->payment_gateway);
        }

        $jpy = Currency::where('currency_code', 'JPY')->firstOrFail();
        $this->assertSame('unsupported', $jpy->payment_gateway);
        $this->assertSame(0, $jpy->minor_unit_exponent);

        $afghanistan = Country::where('code', 'AF')->with(['defaultCurrency', 'billingCurrency'])->firstOrFail();
        $this->assertSame('Afghanistan', $afghanistan->name);
        $this->assertSame('🇦🇫', $afghanistan->flag);
        $this->assertSame('+93', $afghanistan->phone_code);
        $this->assertSame('AFN', $afghanistan->currency);
        $this->assertSame('Afghan afghani', $afghanistan->currency_name);
        $this->assertSame('؋', $afghanistan->currency_symbol);
        $this->assertSame('AFN', $afghanistan->defaultCurrency->currency_code);
        $this->assertSame('USD', $afghanistan->billingCurrency->currency_code);

        $nigeria = Country::where('code', 'NG')->with(['defaultCurrency', 'billingCurrency'])->firstOrFail();
        $this->assertSame('NGN', $nigeria->defaultCurrency->currency_code);
        $this->assertSame('NGN', $nigeria->billingCurrency->currency_code);
        $this->assertSame($nigeria->currency_id, $nigeria->billing_currency_id);

        $uk = Country::where('code', 'GB')->with(['defaultCurrency', 'billingCurrency'])->firstOrFail();
        $this->assertSame('GBP', $uk->defaultCurrency->currency_code);
        $this->assertSame('GBP', $uk->billingCurrency->currency_code);
        $this->assertSame($uk->currency_id, $uk->billing_currency_id);
    }
}
