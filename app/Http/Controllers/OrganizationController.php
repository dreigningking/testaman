<?php

namespace App\Http\Controllers;

use App\Models\Country;
use App\Models\Currency;
use App\Models\IssueAttachment;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\TestSubmissionAttachment;
use App\Models\User;
use App\Services\BillingGatewayResolver;
use App\Services\SubscriptionExpiryService;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class OrganizationController extends Controller
{
    public function index(
        Request $request,
        BillingGatewayResolver $gatewayResolver,
        SubscriptionExpiryService $expiryService,
    ): Response {
        $memberships = OrganizationMember::with(['organization' => fn ($query) => $query
            ->withCount(['projects', 'members'])
            ->with(['country', 'currentSubscription.plan', 'latestSubscription.plan'])])
            ->where('user_id', $request->user()->id)
            ->latest('updated_at')
            ->get();

        $memberships->each(function (OrganizationMember $membership) use ($expiryService): void {
            $organization = $membership->organization;
            $subscription = $organization->currentSubscription;
            if ($subscription && $subscription->provider !== 'free' && $subscription->current_period_end?->isPast()) {
                $expiryService->synchronizeOrganization($organization);
                $organization->unsetRelation('currentSubscription');
                $organization->unsetRelation('latestSubscription');
            }
        });

        return Inertia::render('Organizations/Index', [
            'organizations' => $memberships->map(function (OrganizationMember $membership): array {
                $organization = $membership->organization;
                $subscription = $organization->currentSubscription ?? $organization->latestSubscription;

                return [
                    'id' => $organization->id,
                    'name' => $organization->name,
                    'country' => $organization->country?->name,
                    'logo' => $organization->logo,
                    'role' => $membership->role,
                    'projects_count' => $organization->projects_count,
                    'members_count' => $organization->members_count,
                    'subscription' => $subscription ? [
                        'status' => $subscription->status === 'pending'
                            ? 'pending'
                            : ($organization->hasActiveSubscription()
                                ? $subscription->status
                                : ($organization->isInSubscriptionRecovery() ? 'recovery_required' : 'expired')),
                        'plan_name' => $subscription->plan->name,
                        'project_limit' => $subscription->plan->project_limit,
                        'member_limit' => $subscription->plan->member_limit,
                    ] : null,
                ];
            }),
            'countries' => Country::query()
                ->where('is_active', true)
                ->with('billingCurrency')
                ->orderBy('name')
                ->get()
                ->map(fn (Country $country): array => [
                    'id' => $country->id,
                    'name' => $country->name,
                    'currency_code' => $country->billingCurrency->currency_code,
                    'currency_symbol' => $country->billingCurrency->currency_symbol,
                ]),
            'plans' => SubscriptionPlan::query()
                ->where('is_active', true)
                ->with(['prices' => fn ($query) => $query
                    ->where('is_active', true)
                    ->with('currency')])
                ->orderBy('sort_order')
                ->get()
                ->map(fn (SubscriptionPlan $plan): array => [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'description' => $plan->description,
                    'project_limit' => $plan->project_limit,
                    'member_limit' => $plan->member_limit,
                    'is_free' => $plan->is_free,
                    'prices' => $plan->prices->map(fn (SubscriptionPlanPrice $price): array => [
                        'currency_code' => $price->currency->currency_code,
                        'currency_symbol' => $price->currency->currency_symbol,
                        'minor_unit_exponent' => $price->currency->minor_unit_exponent,
                        'amount_minor' => $price->amount_minor,
                        'payment_gateway' => $price->currency->payment_gateway,
                        'auto_renew_supported' => ! $plan->is_free
                            && $gatewayResolver
                                ->forCurrency($price->currency)
                                ->supportsAutomaticRenewalCurrency($price->currency->currency_code),
                        'configured' => $plan->is_free || filled(
                            config("services.{$price->currency->payment_gateway}.secret"),
                        ),
                    ])->values(),
                ]),
            'freeOrganizationAvailable' => $request->user()->free_organization_claimed_at === null,
        ]);
    }

    public function store(Request $request, BillingGatewayResolver $gatewayResolver): SymfonyResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'logo' => ['nullable', 'url', 'max:2048'],
            'country_id' => ['required', 'integer', 'exists:countries,id'],
            'subscription_plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
            'auto_renew' => ['sometimes', 'boolean'],
        ]);
        $country = Country::query()
            ->with('billingCurrency')
            ->findOrFail($validated['country_id']);
        if (! $country->is_active) {
            return back()->withErrors(['country_id' => 'Select an active country.']);
        }
        $plan = SubscriptionPlan::whereKey($validated['subscription_plan_id'])
            ->where('is_active', true)
            ->firstOrFail();
        $price = SubscriptionPlanPrice::query()
            ->where('subscription_plan_id', $plan->id)
            ->where('currency_id', $country->billing_currency_id)
            ->where('is_active', true)
            ->with('currency')
            ->first();

        if (! $price && ! $plan->is_free) {
            $usdCurrencyId = Currency::query()
                ->where('currency_code', 'USD')
                ->value('id');

            if ($usdCurrencyId) {
                $price = SubscriptionPlanPrice::query()
                    ->where('subscription_plan_id', $plan->id)
                    ->where('currency_id', $usdCurrencyId)
                    ->where('is_active', true)
                    ->with('currency')
                    ->first();
            }
        }

        if (! $price) {
            return back()->withErrors([
                'subscription_plan_id' => 'This plan is not available in the selected country’s currency.',
            ]);
        }

        $billingCurrency = $price->currency;

        if ($plan->is_free && $request->user()->free_organization_claimed_at !== null) {
            return back()->withErrors([
                'subscription_plan_id' => 'The free organization plan can only be claimed once per user.',
            ]);
        }

        if (! $plan->is_free && ! filled(config("services.{$billingCurrency->payment_gateway}.secret"))) {
            return back()->withErrors([
                'subscription_plan_id' => 'Configure the payment gateway credentials before starting checkout.',
            ]);
        }

        $autoRenew = ! $plan->is_free && (bool) ($validated['auto_renew'] ?? false);
        $gateway = $gatewayResolver->forCurrency($billingCurrency);
        if ($autoRenew && ! $gateway->supportsAutomaticRenewalCurrency($billingCurrency->currency_code)) {
            return back()->withErrors([
                'auto_renew' => 'Automatic renewal is not available in this billing currency.',
            ]);
        }

        [$organization, $subscription] = DB::transaction(function () use ($request, $validated, $plan, $country, $price, $billingCurrency, $autoRenew): array {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            if ($plan->is_free && $user->free_organization_claimed_at !== null) {
                return [null, null];
            }

            $organization = Organization::create([
                'name' => $validated['name'],
                'logo' => $validated['logo'] ?? null,
                'created_by_id' => $request->user()->id,
                'country_id' => $country->id,
            ]);

            OrganizationMember::create([
                'organization_id' => $organization->id,
                'user_id' => $request->user()->id,
                'role' => 'ADMIN',
            ]);

            $subscription = $organization->subscriptions()->create([
                'subscription_plan_id' => $plan->id,
                'subscription_plan_price_id' => $price->id,
                'currency_code' => $billingCurrency->currency_code,
                'amount_minor' => $price->amount_minor,
                'provider' => $plan->is_free ? 'free' : $billingCurrency->payment_gateway,
                'status' => $plan->is_free ? 'active' : 'pending',
                'current_period_start' => $plan->is_free ? now() : null,
                'auto_renew' => false,
                'billing_email' => $autoRenew ? $request->user()->email : null,
                'auto_renew_consent_at' => $autoRenew ? now() : null,
            ]);

            if ($plan->is_free) {
                $user->update(['free_organization_claimed_at' => now()]);
            }

            return [$organization, $subscription];
        });

        if (! $organization) {
            return redirect()->back()->withErrors([
                'subscription_plan_id' => 'The free organization plan can only be claimed once per user.',
            ]);
        }

        if (! $plan->is_free) {
            try {
                $checkoutUrl = $gateway->createCheckoutSession(
                    $organization,
                    $subscription->load('plan'),
                    $request->user()->email,
                );
            } catch (HttpClientException|RuntimeException $exception) {
                Log::warning('New organization subscription checkout could not be started.', [
                    'organization_id' => $organization->id,
                    'subscription_id' => $subscription->id,
                    'exception' => $exception::class,
                ]);

                return redirect()->route('organizations.subscription.show', $organization->id)
                    ->withErrors(['billing' => 'Checkout could not be started. Please try again or contact support.']);
            }

            return Inertia::location($checkoutUrl);
        }

        return redirect()->route('projects.index', ['organization_id' => $organization->id])
            ->with('success', 'Organization created successfully.');
    }

    public function update(Request $request, Organization $organization): RedirectResponse
    {
        $this->authorizeOrganizationAdmin($request, $organization);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'logo' => ['nullable', 'url:http,https', 'max:2048'],
        ]);

        $organization->update([
            'name' => $validated['name'],
            'logo' => $validated['logo'] ?: null,
        ]);

        return redirect()->back()->with('success', 'Organization updated successfully.');
    }

    public function destroy(Request $request, Organization $organization): RedirectResponse
    {
        $this->authorizeOrganizationAdmin($request, $organization);

        DB::transaction(function () use ($organization): void {
            $projectIds = $organization->projects()->pluck('id');
            $submissionPaths = TestSubmissionAttachment::query()
                ->whereHas('submission', fn ($query) => $query->whereIn('project_id', $projectIds))
                ->pluck('file_path')
                ->all();
            $issuePaths = IssueAttachment::query()
                ->whereHas('issue', fn ($query) => $query->whereIn('project_id', $projectIds))
                ->pluck('file_url')
                ->all();
            $paths = array_values(array_filter([...$submissionPaths, ...$issuePaths]));

            $organization->delete();

            if ($paths !== []) {
                DB::afterCommit(function () use ($paths): void {
                    Storage::disk('local')->delete($paths);
                });
            }
        });

        return redirect()->route('organizations.index')->with('success', 'Organization deleted successfully.');
    }

    private function authorizeOrganizationAdmin(Request $request, Organization $organization): void
    {
        $isAdmin = OrganizationMember::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $request->user()->id)
            ->where('role', 'ADMIN')
            ->exists();

        if (! $isAdmin) {
            abort(403, 'Only organization admins can manage organization settings.');
        }
    }
}
