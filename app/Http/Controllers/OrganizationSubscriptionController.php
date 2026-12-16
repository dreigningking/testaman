<?php

namespace App\Http\Controllers;

use App\Models\Country;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Services\BillingGatewayResolver;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class OrganizationSubscriptionController extends Controller
{
    public function show(Request $request, Organization $organization): Response
    {
        $membership = $this->organizationMember($request, $organization);
        $organization->load('country.billingCurrency');
        $subscription = $organization->currentSubscription()
            ->with(['plan', 'price.currency'])
            ->first()
            ?? $organization->latestSubscription()->with(['plan', 'price.currency'])->first();
        $pendingSubscription = $organization->subscriptions()
            ->where('status', 'pending')
            ->with(['plan', 'price.currency'])
            ->latest('id')
            ->first();
        $currency = $organization->country?->billingCurrency;

        return Inertia::render('Organizations/Subscription', [
            'organization' => [
                'id' => $organization->id,
                'name' => $organization->name,
                'country_id' => $organization->country_id,
                'country_name' => $organization->country?->name,
                'currency_code' => $currency?->currency_code,
                'currency_symbol' => $currency?->currency_symbol,
                'minor_unit_exponent' => $currency?->minor_unit_exponent,
            ],
            'billingCountryLocked' => $organization->subscriptions()
                ->where('provider', '!=', 'free')
                ->whereNotNull('currency_code')
                ->exists(),
            'countries' => Country::query()
                ->where('is_active', true)
                ->with('billingCurrency')
                ->orderBy('name')
                ->get()
                ->map(fn (Country $country): array => [
                    'id' => $country->id,
                    'name' => $country->name,
                    'currency_code' => $country->billingCurrency->currency_code,
                ]),
            'subscription' => $subscription ? [
                'id' => $subscription->id,
                'status' => $subscription->status === 'pending'
                    ? 'pending'
                    : ($subscription->isEntitled() ? $subscription->status : 'expired'),
                'provider' => $subscription->provider,
                'auto_renew' => $subscription->auto_renew,
                'cancel_at_period_end' => $subscription->cancel_at_period_end,
                'current_period_end' => $subscription->current_period_end?->toIso8601String(),
                'plan' => [
                    'id' => $subscription->plan->id,
                    'name' => $subscription->plan->name,
                    'amount_minor' => $subscription->amount_minor ?? $subscription->price?->amount_minor,
                    'currency_code' => $subscription->currency_code ?? $subscription->price?->currency->currency_code,
                    'minor_unit_exponent' => $subscription->price?->currency->minor_unit_exponent
                        ?? $currency?->minor_unit_exponent,
                    'project_limit' => $subscription->plan->project_limit,
                    'member_limit' => $subscription->plan->member_limit,
                ],
            ] : null,
            'pendingPlan' => $pendingSubscription ? [
                'id' => $pendingSubscription->subscription_plan_id,
                'name' => $pendingSubscription->plan->name,
            ] : null,
            'usage' => [
                'projects' => $organization->projects()->count(),
                'members' => $organization->members()->count(),
            ],
            'plans' => SubscriptionPlan::query()
                ->where('is_active', true)
                ->with(['prices' => fn ($query) => $query
                    ->where('is_active', true)
                    ->with('currency')])
                ->orderBy('sort_order')
                ->get()
                ->map(function (SubscriptionPlan $plan) use ($currency): array {
                    $price = $currency
                        ? $plan->prices->firstWhere('currency_id', $currency->id)
                        : null;

                    return [
                        'id' => $plan->id,
                        'name' => $plan->name,
                        'slug' => $plan->slug,
                        'description' => $plan->description,
                        'amount_minor' => $price?->amount_minor,
                        'currency_code' => $price?->currency->currency_code,
                        'minor_unit_exponent' => $price?->currency->minor_unit_exponent,
                        'project_limit' => $plan->project_limit,
                        'member_limit' => $plan->member_limit,
                        'is_free' => $plan->is_free,
                        'payment_gateway' => $price?->currency->payment_gateway,
                        'configured' => $price !== null && ($plan->is_free || filled(
                            config("services.{$price->currency->payment_gateway}.secret"),
                        )),
                    ];
                }),
            'userRole' => $membership->role,
            'successMessage' => session('success'),
            'checkoutState' => $request->query('checkout'),
        ]);
    }

    public function updateBillingCountry(Request $request, Organization $organization): RedirectResponse
    {
        $this->authorizeBilling($request, $organization);
        $validated = $request->validate([
            'country_id' => ['required', 'integer', 'exists:countries,id'],
        ]);

        $country = Country::query()->with('billingCurrency')->findOrFail($validated['country_id']);
        if (! $country->is_active) {
            return back()->withErrors(['country_id' => 'Select an active country.']);
        }
        $freePrice = SubscriptionPlanPrice::query()
            ->whereHas('plan', fn ($query) => $query->where('is_free', true))
            ->where('currency_id', $country->billing_currency_id)
            ->where('is_active', true)
            ->firstOrFail();

        $countryWasSaved = DB::transaction(function () use ($organization, $country, $freePrice): bool {
            $lockedOrganization = Organization::query()
                ->whereKey($organization->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrganization->subscriptions()
                ->where('provider', '!=', 'free')
                ->whereNotNull('currency_code')
                ->exists()) {
                return false;
            }

            $lockedOrganization->update(['country_id' => $country->id]);
            $freeSubscription = $lockedOrganization->subscriptions()
                ->where('provider', 'free')
                ->where('status', 'active')
                ->latest('id')
                ->first();

            $freeSubscription?->update([
                'subscription_plan_price_id' => $freePrice->id,
                'currency_code' => $country->billingCurrency->currency_code,
                'amount_minor' => $freePrice->amount_minor,
            ]);

            return true;
        });

        if (! $countryWasSaved) {
            return back()->withErrors([
                'country_id' => 'The billing country cannot be changed after a paid subscription checkout has started.',
            ]);
        }

        return back()->with('success', 'The organization billing country has been saved.');
    }

    public function checkout(
        Request $request,
        Organization $organization,
        SubscriptionPlan $plan,
        BillingGatewayResolver $gatewayResolver,
    ): SymfonyResponse {
        $this->authorizeBilling($request, $organization);

        $organization->load('country.billingCurrency');
        if (! $organization->country) {
            return back()->withErrors(['country_id' => 'Choose a billing country before selecting a subscription plan.']);
        }

        if (! $plan->is_active || $plan->is_free) {
            return back()->withErrors(['plan' => 'Select an available paid plan.']);
        }

        $price = $plan->prices()
            ->where('currency_id', $organization->country->billing_currency_id)
            ->where('is_active', true)
            ->with('currency')
            ->first();
        if (! $price) {
            return back()->withErrors(['plan' => 'This plan has no configured price in the organization’s billing currency.']);
        }

        if (! filled(config("services.{$price->currency->payment_gateway}.secret"))) {
            return back()->withErrors([
                'billing' => 'Configure the payment gateway credentials before starting checkout.',
            ]);
        }

        $gateway = $gatewayResolver->forCurrency($organization->country->billingCurrency);
        $currentSubscription = $organization->currentSubscription()->first();
        if ($currentSubscription && $currentSubscription->provider !== 'free' && $currentSubscription->isEntitled()) {
            if ($currentSubscription->cancel_at_period_end) {
                return back()->withErrors([
                    'plan' => 'Resume auto-renewal before changing this organization’s plan.',
                ]);
            }

            if ($currentSubscription->subscription_plan_id === $plan->id) {
                return back()->withErrors(['plan' => 'This organization is already subscribed to that plan.']);
            }

            if ($currentSubscription->provider !== $organization->country->billingCurrency->payment_gateway) {
                return back()->withErrors(['billing' => 'The active subscription provider does not match the organization’s billing currency.']);
            }

            try {
                $gateway->changeSubscriptionPlan($currentSubscription, $price);
            } catch (HttpClientException|RuntimeException $exception) {
                Log::warning('Organization subscription plan could not be changed.', [
                    'organization_id' => $organization->id,
                    'subscription_id' => $currentSubscription->id,
                    'plan_id' => $plan->id,
                    'exception' => $exception::class,
                ]);

                return back()->withErrors(['billing' => 'The plan could not be changed. Please try again or contact support.']);
            }

            return back()->with(
                'success',
                'Your plan change is being processed. Limits will update after the payment provider confirms the change.',
            );
        }

        $subscription = DB::transaction(function () use ($organization, $plan, $price): OrganizationSubscription|string {
            $lockedOrganization = Organization::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
            if ($lockedOrganization->country_id !== $organization->country_id) {
                return 'country_changed';
            }

            $pendingSubscription = $lockedOrganization->subscriptions()
                ->where('status', 'pending')
                ->latest('id')
                ->first();

            if ($pendingSubscription) {
                if ($pendingSubscription->subscription_plan_price_id !== $price->id) {
                    return 'pending_plan';
                }

                if ($pendingSubscription->checkout_reference !== null
                    && ! $pendingSubscription->checkout_expires_at?->isFuture()) {
                    $pendingSubscription->increment('checkout_attempt');
                }

                return $pendingSubscription->fresh('plan');
            }

            return $lockedOrganization->subscriptions()->create([
                'subscription_plan_id' => $plan->id,
                'subscription_plan_price_id' => $price->id,
                'currency_code' => $price->currency->currency_code,
                'amount_minor' => $price->amount_minor,
                'provider' => $price->currency->payment_gateway,
                'status' => 'pending',
                'checkout_attempt' => 1,
            ])->load('plan');
        });

        if ($subscription === 'pending_plan') {
            return back()->withErrors([
                'plan' => 'Finish or let the current checkout expire before selecting a different plan.',
            ]);
        }

        if ($subscription === 'country_changed') {
            return back()->withErrors([
                'country_id' => 'The billing country changed while checkout was starting. Review the prices and try again.',
            ]);
        }

        try {
            $checkoutUrl = $gateway->createCheckoutSession(
                $organization,
                $subscription,
                $request->user()->email,
            );
        } catch (HttpClientException|RuntimeException $exception) {
            Log::warning('Organization subscription checkout could not be started.', [
                'organization_id' => $organization->id,
                'subscription_id' => $subscription->id,
                'exception' => $exception::class,
            ]);

            return back()->withErrors([
                'billing' => 'Checkout could not be started. Please try again or contact support.',
            ]);
        }

        return Inertia::location($checkoutUrl);
    }

    public function cancelAutoRenewal(
        Request $request,
        Organization $organization,
        BillingGatewayResolver $gatewayResolver,
    ): RedirectResponse {
        $this->authorizeBilling($request, $organization);
        $subscription = $organization->currentSubscription()->first();

        if (! $subscription || $subscription->provider === 'free' || ! $subscription->isEntitled()) {
            return back()->withErrors(['billing' => 'There is no active paid subscription to cancel.']);
        }

        try {
            $gatewayResolver->forProvider($subscription->provider)->setAutoRenew($subscription, false);
        } catch (HttpClientException|RuntimeException $exception) {
            Log::warning('Organization subscription auto-renewal could not be canceled.', [
                'organization_id' => $organization->id,
                'subscription_id' => $subscription->id,
                'exception' => $exception::class,
            ]);

            return back()->withErrors(['billing' => 'Auto-renewal could not be changed. Please try again.']);
        }

        $subscription->update([
            'auto_renew' => false,
            'cancel_at_period_end' => true,
            'canceled_at' => now(),
        ]);

        return back()->with('success', 'Auto-renewal is off. Your organization keeps access until the current period ends.');
    }

    public function resumeAutoRenewal(
        Request $request,
        Organization $organization,
        BillingGatewayResolver $gatewayResolver,
    ): RedirectResponse {
        $this->authorizeBilling($request, $organization);
        $subscription = $organization->currentSubscription()->first();

        if (! $subscription
            || $subscription->provider === 'free'
            || ! $subscription->cancel_at_period_end
            || ! $subscription->isEntitled()) {
            return back()->withErrors(['billing' => 'There is no cancellable subscription to resume.']);
        }

        try {
            $gatewayResolver->forProvider($subscription->provider)->setAutoRenew($subscription, true);
        } catch (HttpClientException|RuntimeException $exception) {
            Log::warning('Organization subscription auto-renewal could not be resumed.', [
                'organization_id' => $organization->id,
                'subscription_id' => $subscription->id,
                'exception' => $exception::class,
            ]);

            return back()->withErrors(['billing' => 'Auto-renewal could not be changed. Please try again.']);
        }

        $subscription->update([
            'auto_renew' => true,
            'cancel_at_period_end' => false,
            'canceled_at' => null,
        ]);

        return back()->with('success', 'Auto-renewal has been resumed.');
    }

    public function billingPortal(
        Request $request,
        Organization $organization,
        BillingGatewayResolver $gatewayResolver,
    ): SymfonyResponse {
        $this->authorizeBilling($request, $organization);
        $provider = $organization->currentSubscription()->value('provider');

        if (! $provider || $provider === 'free') {
            return back()->withErrors(['billing' => 'There is no active paid billing account.']);
        }

        try {
            return Inertia::location(
                $gatewayResolver->forProvider($provider)->createBillingPortalSession($organization),
            );
        } catch (HttpClientException|RuntimeException $exception) {
            Log::warning('Organization billing portal could not be opened.', [
                'organization_id' => $organization->id,
                'exception' => $exception::class,
            ]);

            return back()->withErrors(['billing' => 'The billing portal could not be opened. Please try again.']);
        }
    }

    private function authorizeBilling(Request $request, Organization $organization): OrganizationMember
    {
        $membership = $this->organizationMember($request, $organization);

        if (! in_array($membership->role, ['ADMIN', 'FINANCE_MANAGER'], true)) {
            abort(403, 'Only organization admins and finance managers can manage billing.');
        }

        return $membership;
    }

    private function organizationMember(Request $request, Organization $organization): OrganizationMember
    {
        return OrganizationMember::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
    }
}
