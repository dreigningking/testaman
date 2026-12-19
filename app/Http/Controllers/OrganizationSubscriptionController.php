<?php

namespace App\Http\Controllers;

use App\Models\Country;
use App\Models\Currency;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Services\BillingGatewayResolver;
use App\Services\SubscriptionExpiryService;
use App\Services\SubscriptionPaymentVerificationService;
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
    public function show(
        Request $request,
        Organization $organization,
        SubscriptionPaymentVerificationService $paymentVerifier,
        BillingGatewayResolver $gatewayResolver,
        SubscriptionExpiryService $expiryService,
    ): Response {
        $membership = $this->organizationMember($request, $organization);
        $expiryService->synchronizeOrganization($organization);
        $organization->refresh();
        $checkoutState = $this->verifyCheckoutReturn($request, $organization, $paymentVerifier);
        $organization->load('country.billingCurrency');
        $subscription = $organization->currentSubscription()
            ->with(['plan', 'price.currency'])
            ->first()
            ?? $organization->latestSubscription()->with(['plan', 'price.currency'])->first();
        $pendingSubscription = $organization->subscriptions()
            ->where('status', 'pending')
            ->where(function ($query): void {
                $query->whereNull('checkout_reference')
                    ->orWhere('checkout_reference', 'not like', 'orgrenew%');
            })
            ->with(['plan', 'price.currency'])
            ->latest('id')
            ->first();
        $currency = $organization->country?->billingCurrency;
        $recoveryMode = $organization->isInSubscriptionRecovery();
        $freePlanRecoveryAvailable = $organization->subscriptions()
            ->where('provider', 'free')
            ->whereHas('plan', fn ($query) => $query->where('is_free', true))
            ->exists();
        $freePlan = SubscriptionPlan::query()->where('is_free', true)->first();
        $canManuallyRenew = $subscription !== null
            && $subscription->provider !== 'free'
            && $subscription->status !== 'pending'
            && $subscription->current_period_end !== null
            && $subscription->current_period_end->lte(now()->addDays(3));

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
                'auto_renew_consent' => $subscription->auto_renew_consent_at !== null,
                'can_auto_renew' => in_array($subscription->provider, ['paystack', 'flutterwave'], true)
                    && is_string($subscription->currency_code)
                    && is_string($subscription->provider_authorization_code)
                    && $subscription->provider_authorization_code !== ''
                    && $gatewayResolver->forProvider($subscription->provider)
                        ->supportsAutomaticRenewalCurrency($subscription->currency_code),
                'cancel_at_period_end' => $subscription->cancel_at_period_end,
                'current_period_end' => $subscription->current_period_end?->toIso8601String(),
                'can_manually_renew' => $canManuallyRenew,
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
                'is_upgrade' => $pendingSubscription->upgrade_from_subscription_id !== null,
            ] : null,
            'recoveryMode' => $recoveryMode,
            'freePlanRecoveryAvailable' => $freePlanRecoveryAvailable,
            'freePlanLimits' => [
                'projects' => $freePlan?->project_limit,
                'members' => $freePlan?->member_limit,
            ],
            'recoveryProjects' => $recoveryMode && $freePlanRecoveryAvailable && $membership->role === 'ADMIN'
                ? $organization->projects()->orderBy('name')->get(['id', 'slug', 'name'])
                : [],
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
                ->map(function (SubscriptionPlan $plan) use ($currency, $gatewayResolver, $subscription): array {
                    $price = $currency
                        ? ($plan->prices->firstWhere('currency_id', $currency->id)
                            ?? (! $plan->is_free
                                ? $plan->prices->first(fn (SubscriptionPlanPrice $item): bool => $item->currency->currency_code === 'USD')
                                : null))
                        : null;
                    $upgradeAmountMinor = $subscription
                        && $subscription->provider !== 'free'
                        && $subscription->isEntitled()
                        && ! $plan->is_free
                        && $plan->sort_order > $subscription->plan->sort_order
                        && $price
                        && $price->currency_id === $subscription->price?->currency_id
                            ? $this->proratedUpgradeAmount($subscription, $price)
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
                        'auto_renew_supported' => ! $plan->is_free && $price
                            ? $gatewayResolver->forCurrency($price->currency)
                                ->supportsAutomaticRenewalCurrency($price->currency->currency_code)
                            : false,
                        'can_upgrade' => $upgradeAmountMinor !== null && $upgradeAmountMinor > 0,
                        'upgrade_amount_minor' => $upgradeAmountMinor,
                        'configured' => $price !== null && ($plan->is_free || filled(
                            config("services.{$price->currency->payment_gateway}.secret"),
                        )),
                    ];
                }),
            'userRole' => $membership->role,
            'successMessage' => session('success'),
            'checkoutState' => $checkoutState,
        ]);
    }

    private function verifyCheckoutReturn(
        Request $request,
        Organization $organization,
        SubscriptionPaymentVerificationService $verifier,
    ): ?string {
        $checkoutState = $request->query('checkout');
        $reference = $request->query('reference')
            ?? $request->query('trxref')
            ?? $request->query('tx_ref');

        if (! is_string($reference) || $reference === '') {
            if (in_array($checkoutState, ['return', 'success'], true)
                && $organization->subscriptions()
                    ->whereIn('provider', ['paystack', 'flutterwave'])
                    ->where('status', 'pending')
                    ->exists()) {
                return 'pending';
            }

            return $checkoutState === 'return' ? 'pending' : $checkoutState;
        }

        $subscription = $organization->subscriptions()
            ->whereIn('provider', ['paystack', 'flutterwave'])
            ->where('checkout_reference', $reference)
            ->first();

        if (! $subscription) {
            return 'verification_pending';
        }

        if ($subscription->status === 'active') {
            return 'confirmed';
        }

        if ($subscription->status === 'cancelled') {
            return 'cancelled';
        }

        if ($subscription->status !== 'pending') {
            return 'verification_pending';
        }

        try {
            $transactionId = $request->query('transaction_id');
            $transactionId = is_scalar($transactionId)
                && ctype_digit((string) $transactionId)
                ? (string) $transactionId
                : null;

            return match ($verifier->verify($subscription, $transactionId)) {
                'success' => 'confirmed',
                'cancelled' => 'cancelled',
                'expired' => 'expired',
                default => 'pending',
            };
        } catch (HttpClientException|RuntimeException $exception) {
            Log::warning('Organization subscription checkout return could not be verified.', [
                'organization_id' => $organization->id,
                'subscription_id' => $subscription->id,
                'exception' => $exception::class,
            ]);

            return 'verification_pending';
        }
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
        $validated = $request->validate([
            'auto_renew' => ['sometimes', 'boolean'],
        ]);
        $autoRenew = (bool) ($validated['auto_renew'] ?? false);

        $organization->load('country.billingCurrency');
        if (! $organization->country) {
            return back()->withErrors(['country_id' => 'Choose a billing country before selecting a subscription plan.']);
        }

        if (! $plan->is_active || $plan->is_free) {
            return back()->withErrors(['plan' => 'Select an available paid plan.']);
        }

        $price = $this->resolvePlanPrice($plan, $organization->country->billing_currency_id);
        if (! $price) {
            return back()->withErrors(['plan' => 'This plan has no configured price in the organization’s billing currency.']);
        }

        if (! filled(config("services.{$price->currency->payment_gateway}.secret"))) {
            return back()->withErrors([
                'billing' => 'Configure the payment gateway credentials before starting checkout.',
            ]);
        }

        $gateway = $gatewayResolver->forCurrency($price->currency);
        if ($autoRenew && ! $gateway->supportsAutomaticRenewalCurrency($price->currency->currency_code)) {
            return back()->withErrors([
                'auto_renew' => 'Automatic renewal is not available in this billing currency.',
            ]);
        }

        $currentSubscription = $organization->currentSubscription()
            ->with(['plan', 'price'])
            ->first();
        if ($currentSubscription && $currentSubscription->provider !== 'free' && $currentSubscription->isEntitled()) {
            if ($currentSubscription->provider !== $price->currency->payment_gateway) {
                return back()->withErrors(['billing' => 'The active subscription provider does not match the organization’s billing currency.']);
            }

            if ($currentSubscription->subscription_plan_id === $plan->id) {
                if (! $currentSubscription->current_period_end
                    || $currentSubscription->current_period_end->gt(now()->addDays(3))) {
                    return back()->withErrors([
                        'plan' => 'Manual renewal is available during the final three days of the billing period.',
                    ]);
                }

                if ($currentSubscription->renewalAttempts()->where('status', 'pending')->exists()) {
                    return back()->withErrors([
                        'billing' => 'A renewal payment is still being verified. Wait for its result before starting another payment.',
                    ]);
                }
            } else {
                $pendingUpgrade = $currentSubscription->upgradeAttempts()
                    ->where('status', 'pending')
                    ->latest('id')
                    ->first();

                if ($pendingUpgrade) {
                    if ($pendingUpgrade->subscription_plan_id !== $plan->id) {
                        return back()->withErrors([
                            'plan' => 'Finish or let the current plan upgrade checkout expire before selecting another plan.',
                        ]);
                    }

                    if ($pendingUpgrade->checkout_reference !== null
                        && ! $pendingUpgrade->checkout_expires_at?->isFuture()) {
                        $pendingUpgrade = DB::transaction(function () use ($pendingUpgrade): OrganizationSubscription {
                            $lockedUpgrade = OrganizationSubscription::whereKey($pendingUpgrade->id)
                                ->lockForUpdate()
                                ->firstOrFail();

                            if ($lockedUpgrade->checkout_reference !== null
                                && ! $lockedUpgrade->checkout_expires_at?->isFuture()) {
                                $lockedUpgrade->increment('checkout_attempt');
                                $lockedUpgrade->update([
                                    'checkout_url' => null,
                                    'checkout_expires_at' => null,
                                ]);
                            }

                            return $lockedUpgrade->fresh();
                        });
                    }

                    try {
                        $checkoutUrl = $gateway->createCheckoutSession(
                            $organization,
                            $pendingUpgrade->load(['plan', 'price.currency']),
                            $request->user()->email,
                        );
                    } catch (HttpClientException|RuntimeException $exception) {
                        Log::warning('Organization subscription upgrade checkout could not be resumed.', [
                            'organization_id' => $organization->id,
                            'subscription_id' => $pendingUpgrade->id,
                            'exception' => $exception::class,
                        ]);

                        return back()->withErrors(['billing' => 'The plan upgrade checkout could not be resumed. Please try again.']);
                    }

                    return Inertia::location($checkoutUrl);
                }

                if ($currentSubscription->plan->is_free
                    || $plan->is_free
                    || $plan->sort_order <= $currentSubscription->plan->sort_order) {
                    return back()->withErrors([
                        'plan' => 'Only upgrades to a higher-tier plan are available during an active billing period.',
                    ]);
                }

                if ($organization->subscriptions()->where('status', 'pending')->exists()) {
                    return back()->withErrors([
                        'billing' => 'A subscription payment is still being verified. Wait for its result before upgrading.',
                    ]);
                }

                $upgradeAmountMinor = $this->proratedUpgradeAmount($currentSubscription, $price);
                if ($upgradeAmountMinor === null || $upgradeAmountMinor < 1) {
                    return back()->withErrors([
                        'plan' => 'There is not enough time left in this billing period to charge for an upgrade.',
                    ]);
                }

                $upgradeAttempt = DB::transaction(function () use (
                    $organization,
                    $currentSubscription,
                    $plan,
                    $price,
                ): ?OrganizationSubscription {
                    $lockedOrganization = Organization::query()
                        ->whereKey($organization->id)
                        ->lockForUpdate()
                        ->firstOrFail();
                    $lockedSource = OrganizationSubscription::query()
                        ->with(['plan', 'price'])
                        ->whereKey($currentSubscription->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($lockedSource->organization_id !== $lockedOrganization->id
                        || $lockedSource->plan->is_free
                        || $plan->is_free
                        || $plan->sort_order <= $lockedSource->plan->sort_order
                        || ! $lockedSource->isEntitled()
                        || $lockedSource->upgradeAttempts()->where('status', 'pending')->exists()
                        || $lockedOrganization->subscriptions()->where('status', 'pending')->exists()) {
                        return null;
                    }

                    $lockedAmount = $this->proratedUpgradeAmount($lockedSource, $price);
                    if ($lockedAmount === null || $lockedAmount < 1) {
                        return null;
                    }

                    return $lockedOrganization->subscriptions()->create([
                        'subscription_plan_id' => $plan->id,
                        'subscription_plan_price_id' => $price->id,
                        'currency_code' => $price->currency->currency_code,
                        'amount_minor' => $lockedAmount,
                        'provider' => $lockedSource->provider,
                        'status' => 'pending',
                        'checkout_attempt' => 1,
                        'billing_email' => $lockedSource->auto_renew
                            ? $lockedSource->billing_email
                            : null,
                        'provider_authorization_code' => $lockedSource->provider_authorization_code,
                        'auto_renew_consent_at' => $lockedSource->auto_renew
                            ? $lockedSource->auto_renew_consent_at
                            : null,
                        'auto_renew' => $lockedSource->auto_renew,
                        'upgrade_from_subscription_id' => $lockedSource->id,
                    ]);
                });

                if (! $upgradeAttempt) {
                    return back()->withErrors([
                        'billing' => 'The subscription changed while the upgrade was starting. Review the current plan and try again.',
                    ]);
                }

                try {
                    $checkoutUrl = $gateway->createCheckoutSession(
                        $organization,
                        $upgradeAttempt->load(['plan', 'price.currency']),
                        $request->user()->email,
                    );
                } catch (HttpClientException|RuntimeException $exception) {
                    Log::warning('Organization subscription upgrade checkout could not be started.', [
                        'organization_id' => $organization->id,
                        'subscription_id' => $upgradeAttempt->id,
                        'exception' => $exception::class,
                    ]);

                    return back()->withErrors(['billing' => 'The plan upgrade could not be started. Please try again.']);
                }

                return Inertia::location($checkoutUrl);
            }
        }

        $subscription = DB::transaction(function () use ($organization, $plan, $price, $autoRenew, $request): OrganizationSubscription|string {
            $lockedOrganization = Organization::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
            if ($lockedOrganization->country_id !== $organization->country_id) {
                return 'country_changed';
            }

            if ($lockedOrganization->subscriptions()
                ->where('status', 'pending')
                ->where('checkout_reference', 'like', 'orgrenew%')
                ->exists()) {
                return 'pending_renewal';
            }

            $pendingSubscription = $lockedOrganization->subscriptions()
                ->where('status', 'pending')
                ->where(function ($query): void {
                    $query->whereNull('checkout_reference')
                        ->orWhere('checkout_reference', 'not like', 'orgrenew%');
                })
                ->latest('id')
                ->first();

            if ($pendingSubscription) {
                if ($pendingSubscription->upgrade_from_subscription_id !== null) {
                    return 'pending_upgrade';
                }

                if ($pendingSubscription->subscription_plan_price_id !== $price->id) {
                    return 'pending_plan';
                }

                if ($pendingSubscription->checkout_reference !== null
                    && ($pendingSubscription->auto_renew_consent_at !== null) !== $autoRenew) {
                    return 'pending_consent';
                }

                if ($pendingSubscription->checkout_reference !== null
                    && ! $pendingSubscription->checkout_expires_at?->isFuture()) {
                    $pendingSubscription->increment('checkout_attempt');
                    $pendingSubscription->update([
                        'checkout_url' => null,
                        'checkout_expires_at' => null,
                    ]);
                }

                $pendingSubscription->update([
                    'billing_email' => $autoRenew ? $request->user()->email : null,
                    'auto_renew_consent_at' => $autoRenew ? now() : null,
                ]);

                return $pendingSubscription->fresh('plan');
            }

            $renewalSource = $lockedOrganization->subscriptions()
                ->where('provider', '!=', 'free')
                ->where(fn ($query) => $query
                    ->whereNotNull('current_period_start')
                    ->orWhereNotNull('current_period_end'))
                ->whereIn('status', ['active', 'past_due', 'expired', 'cancelled'])
                ->latest('id')
                ->first();

            return $lockedOrganization->subscriptions()->create([
                'subscription_plan_id' => $plan->id,
                'subscription_plan_price_id' => $price->id,
                'currency_code' => $price->currency->currency_code,
                'amount_minor' => $price->amount_minor,
                'provider' => $price->currency->payment_gateway,
                'status' => 'pending',
                'checkout_attempt' => 1,
                'billing_email' => $autoRenew ? $request->user()->email : null,
                'auto_renew_consent_at' => $autoRenew ? now() : null,
                'renewal_for_subscription_id' => $renewalSource?->id,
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

        if ($subscription === 'pending_consent') {
            return back()->withErrors([
                'auto_renew' => 'Finish or let the current checkout expire before changing the automatic renewal preference.',
            ]);
        }

        if ($subscription === 'pending_renewal') {
            return back()->withErrors([
                'billing' => 'An automatic renewal payment is still being verified. Wait for its result before starting another payment.',
            ]);
        }

        if ($subscription === 'pending_upgrade') {
            return back()->withErrors([
                'billing' => 'A plan upgrade payment is still being verified. Wait for its result before starting another payment.',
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

        if ($subscription->provider_subscription_id && $subscription->provider_management_token) {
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
            || ! $subscription->isEntitled()
            || ! is_string($subscription->provider_authorization_code)
            || $subscription->provider_authorization_code === ''
            || ! is_string($subscription->currency_code)
            || ! $gatewayResolver->forProvider($subscription->provider)
                ->supportsAutomaticRenewalCurrency($subscription->currency_code)) {
            return back()->withErrors(['billing' => 'There is no cancellable subscription to resume.']);
        }

        if ($subscription->provider_subscription_id && $subscription->provider_management_token) {
            try {
                $gatewayResolver->forProvider($subscription->provider)->setAutoRenew($subscription, true);
            } catch (HttpClientException|RuntimeException $exception) {
                Log::warning('Organization subscription auto-renewal could not be resumed at gateway.', [
                    'organization_id' => $organization->id,
                    'subscription_id' => $subscription->id,
                    'exception' => $exception::class,
                ]);

                return back()->withErrors(['billing' => 'Auto-renewal could not be resumed. Please try again.']);
            }
        }

        $subscription->update([
            'auto_renew' => true,
            'cancel_at_period_end' => false,
            'canceled_at' => null,
            'auto_renew_consent_at' => now(),
        ]);

        return back()->with('success', 'Auto-renewal has been resumed.');
    }

    private function resolvePlanPrice(SubscriptionPlan $plan, int $billingCurrencyId): ?SubscriptionPlanPrice
    {
        $price = $plan->prices()
            ->where('currency_id', $billingCurrencyId)
            ->where('is_active', true)
            ->with('currency')
            ->first();

        if ($price || $plan->is_free) {
            return $price;
        }

        $usdCurrencyId = Currency::query()
            ->where('currency_code', 'USD')
            ->value('id');

        if (! $usdCurrencyId) {
            return null;
        }

        return $plan->prices()
            ->where('currency_id', $usdCurrencyId)
            ->where('is_active', true)
            ->with('currency')
            ->first();
    }

    private function proratedUpgradeAmount(
        OrganizationSubscription $subscription,
        SubscriptionPlanPrice $targetPrice,
    ): ?int {
        $subscription->loadMissing(['plan', 'price']);
        $periodStart = $subscription->current_period_start;
        $periodEnd = $subscription->current_period_end;
        $currentPriceMinor = $subscription->price?->amount_minor ?? $subscription->amount_minor;

        if (! $periodStart
            || ! $periodEnd
            || ! $periodEnd->isFuture()
            || ! is_numeric($currentPriceMinor)) {
            return null;
        }

        $periodSeconds = $periodEnd->getTimestamp() - $periodStart->getTimestamp();
        $remainingSeconds = $periodEnd->getTimestamp() - max(now()->getTimestamp(), $periodStart->getTimestamp());
        $priceDifference = (int) $targetPrice->amount_minor - (int) $currentPriceMinor;

        if ($periodSeconds <= 0 || $remainingSeconds <= 0 || $priceDifference <= 0) {
            return null;
        }

        return (int) round(
            $priceDifference * $remainingSeconds / $periodSeconds,
            0,
            PHP_ROUND_HALF_UP,
        );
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
