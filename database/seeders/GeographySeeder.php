<?php

namespace Database\Seeders;

use App\Models\Country;
use App\Models\Currency;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class GeographySeeder extends Seeder
{
    private const PAYSTACK_CURRENCIES = ['NGN', 'USD', 'GHS', 'ZAR', 'KES', 'XOF'];

    private const FLUTTERWAVE_CURRENCIES = [
        'UGX', 'TZS', 'RWF', 'XAF', 'ZMW', 'EGP', 'GBP', 'EUR', 'CAD', 'INR', 'COP',
    ];

    private const DEFAULT_BILLING_CURRENCY = 'USD';

    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX',
        'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    private const THREE_DECIMAL_CURRENCIES = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    public function run(): void
    {
        $path = base_path('countries.json');
        $json = file_get_contents($path);

        if ($json === false) {
            throw new \RuntimeException('Could not read countries.json');
        }

        $countries = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($countries) || ! array_is_list($countries)) {
            throw new \UnexpectedValueException('countries.json must contain a list of countries');
        }

        $now = now();
        $currencyRecords = [];
        $countryRecords = [];
        foreach ($countries as $countryData) {
            if (! is_array($countryData)) {
                throw new \UnexpectedValueException('countries.json contains an invalid country record');
            }

            $code = strtoupper(trim((string) ($countryData['iso2'] ?? '')));
            $name = trim((string) ($countryData['name'] ?? ''));

            if ($code === '' || $name === '') {
                throw new \UnexpectedValueException('countries.json country records require iso2 and name');
            }

            $currencyCode = strtoupper(trim((string) ($countryData['currency'] ?? '')));
            $currencyName = trim((string) ($countryData['currency_name'] ?? ''));
            if (! preg_match('/^[A-Z]{3}$/', $currencyCode) || $currencyName === '') {
                throw new \UnexpectedValueException("Country {$code} has invalid currency metadata");
            }

            $currencySymbol = $this->nullableString($countryData['currency_symbol'] ?? null);
            $phoneCode = trim((string) ($countryData['phonecode'] ?? ''));
            if ($phoneCode !== '' && ! str_starts_with($phoneCode, '+')) {
                $phoneCode = '+'.$phoneCode;
            }

            if (! isset($currencyRecords[$currencyCode])) {
                $currencyRecords[$currencyCode] = [
                    'currency_code' => $currencyCode,
                    'currency_name' => $currencyName,
                    'currency_symbol' => $currencySymbol,
                    'minor_unit_exponent' => $this->minorUnitExponent($currencyCode),
                    'payment_gateway' => $this->paymentGateway($currencyCode),
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $iso3 = $this->nullableString($countryData['iso3'] ?? null);

            $countryRecords[] = [
                'code' => $code,
                'name' => $name,
                'slug' => $this->nullableString($countryData['slug'] ?? null) ?? Str::slug($name),
                'flag' => $this->nullableString($countryData['emoji'] ?? null),
                'phone_code' => $phoneCode !== '' ? $phoneCode : null,
                'currency' => $currencyCode,
                'currency_name' => $currencyName,
                'currency_symbol' => $currencySymbol,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if (! isset($currencyRecords[self::DEFAULT_BILLING_CURRENCY])) {
            throw new \RuntimeException('Default billing currency USD must exist in countries.json');
        }

        foreach (array_chunk(array_values($currencyRecords), 50) as $chunk) {
            Currency::query()->upsert(
                $chunk,
                ['currency_code'],
                [
                    'currency_name',
                    'currency_symbol',
                    'minor_unit_exponent',
                    'payment_gateway',
                    'is_active',
                    'updated_at',
                ],
            );
        }

        $currencyIds = Currency::query()->pluck('id', 'currency_code')->all();

        $countryRows = array_map(function (array $countryData) use ($currencyIds): array {
            $currencyCode = $countryData['currency'];
            $billingCurrencyCode = $this->billingCurrencyCode($currencyCode);

            return [
                ...$countryData,
                'currency_id' => $currencyIds[$currencyCode],
                'billing_currency_id' => $currencyIds[$billingCurrencyCode],
            ];
        }, $countryRecords);

        foreach (array_chunk($countryRows, 25) as $chunk) {
            Country::query()->upsert(
                $chunk,
                ['code'],
                [
                    'name',
                    'slug',
                    'flag',
                    'phone_code',
                    'currency',
                    'currency_name',
                    'currency_symbol',
                    'currency_id',
                    'billing_currency_id',
                    'is_active',
                    'updated_at',
                ],
            );
        }
    }

    private function billingCurrencyCode(string $currencyCode): string
    {
        if (in_array($currencyCode, self::PAYSTACK_CURRENCIES, true)
            || in_array($currencyCode, self::FLUTTERWAVE_CURRENCIES, true)) {
            return $currencyCode;
        }

        return self::DEFAULT_BILLING_CURRENCY;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function paymentGateway(string $currencyCode): string
    {
        if (in_array($currencyCode, self::PAYSTACK_CURRENCIES, true)) {
            return 'paystack';
        }

        if (in_array($currencyCode, self::FLUTTERWAVE_CURRENCIES, true)) {
            return 'flutterwave';
        }

        return 'unsupported';
    }

    private function minorUnitExponent(string $currencyCode): int
    {
        if (in_array($currencyCode, self::ZERO_DECIMAL_CURRENCIES, true)) {
            return 0;
        }

        if (in_array($currencyCode, self::THREE_DECIMAL_CURRENCIES, true)) {
            return 3;
        }

        return $currencyCode === 'CLF' ? 4 : 2;
    }
}
