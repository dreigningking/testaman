<?php

namespace Database\Seeders;

use App\Models\Currency;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use Illuminate\Database\Seeder;
use RuntimeException;

class SubscriptionPlanPriceSeeder extends Seeder
{
    private const PAID_PLAN_PRICES_MINOR = [
        'USD' => ['starter' => 499, 'growth' => 799],
        'NGN' => ['starter' => 499999, 'growth' => 799999],
    ];

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $freePlan = SubscriptionPlan::query()->where('slug', 'free')->firstOrFail();
        $paidPlans = SubscriptionPlan::query()
            ->whereIn('slug', ['starter', 'growth'])
            ->get()
            ->keyBy('slug');
        $currencies = Currency::query()->get()->keyBy('currency_code');

        foreach ($currencies as $currency) {
            SubscriptionPlanPrice::query()->updateOrCreate(
                [
                    'subscription_plan_id' => $freePlan->id,
                    'currency_id' => $currency->id,
                ],
                [
                    'amount_minor' => 0,
                    'provider_plan_id' => null,
                    'is_active' => true,
                ],
            );
        }

        foreach (self::PAID_PLAN_PRICES_MINOR as $currencyCode => $planAmounts) {
            $currency = $currencies->get($currencyCode);
            if (! $currency) {
                throw new RuntimeException("The {$currencyCode} currency must be seeded before plan prices.");
            }

            foreach ($planAmounts as $slug => $amountMinor) {
                if (! is_numeric($amountMinor) || (int) $amountMinor < 1) {
                    continue;
                }

                $plan = $paidPlans->get($slug);
                if (! $plan) {
                    throw new RuntimeException("The {$slug} subscription plan must be seeded before plan prices.");
                }

                $price = SubscriptionPlanPrice::query()->firstOrNew([
                    'subscription_plan_id' => $plan->id,
                    'currency_id' => $currency->id,
                ]);
                $amountMinor = (int) $amountMinor;
                $priceChanged = $price->exists && $price->amount_minor !== $amountMinor;
                $price->amount_minor = $amountMinor;
                $price->is_active = true;
                if (! $price->exists || $priceChanged) {
                    $price->provider_plan_id = null;
                }
                $price->save();
            }
        }
    }
}
