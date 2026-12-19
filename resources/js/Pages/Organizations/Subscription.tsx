import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Building2, CheckCircle2, Trash2, Users } from 'lucide-react';
import type { ReactNode } from 'react';

interface SubscriptionPlan {
    id: number;
    name: string;
    slug: string;
    description: string | null;
    amount_minor: number | null;
    currency_code: string | null;
    minor_unit_exponent: number | null;
    project_limit: number;
    member_limit: number;
    is_free: boolean;
    configured: boolean;
    payment_gateway: 'paystack' | 'flutterwave' | 'unsupported' | null;
    auto_renew_supported: boolean;
    can_upgrade: boolean;
    upgrade_amount_minor: number | null;
}

interface Subscription {
    id: number;
    status: string;
    provider: string;
    auto_renew: boolean;
    auto_renew_consent: boolean;
    can_auto_renew: boolean;
    cancel_at_period_end: boolean;
    current_period_end: string | null;
    can_manually_renew: boolean;
    plan: {
        id: number;
        name: string;
        amount_minor: number | null;
        currency_code: string | null;
        minor_unit_exponent: number | null;
        project_limit: number;
        member_limit: number;
    };
}

interface Props {
    organization: {
        id: number;
        name: string;
        country_id: number | null;
        country_name: string | null;
        currency_code: string | null;
        currency_symbol: string | null;
        minor_unit_exponent: number | null;
    };
    countries: { id: number; name: string; currency_code: string }[];
    billingCountryLocked: boolean;
    subscription: Subscription | null;
    pendingPlan: { id: number; name: string; is_upgrade: boolean } | null;
    usage: { projects: number; members: number };
    recoveryMode: boolean;
    freePlanRecoveryAvailable: boolean;
    freePlanLimits: { projects: number | null; members: number | null };
    recoveryProjects: { id: number; slug: string; name: string }[];
    plans: SubscriptionPlan[];
    userRole: string;
    successMessage?: string | null;
    checkoutState?: string | null;
}

const formatPrice = (amountMinor: number, currency: string, exponent: number) =>
    new Intl.NumberFormat(undefined, {
        style: 'currency',
        currency,
        minimumFractionDigits: exponent,
        maximumFractionDigits: exponent,
    }).format(amountMinor / (10 ** exponent));

export default function SubscriptionPage({
    organization,
    countries,
    billingCountryLocked,
    subscription,
    pendingPlan,
    usage,
    plans,
    userRole,
    successMessage,
    checkoutState,
    recoveryMode,
    freePlanRecoveryAvailable,
    freePlanLimits,
    recoveryProjects,
}: Props) {
    const autoRenewSupported = plans.some((plan) => plan.auto_renew_supported);
    const checkoutForm = useForm<{ auto_renew: boolean }>({
        auto_renew: subscription?.status === 'pending'
            ? subscription.auto_renew_consent
            : autoRenewSupported,
    });
    const renewalForm = useForm<Record<string, string>>({});
    const countryForm = useForm<{ country_id: number | '' }>({
        country_id: organization.country_id ?? '',
    });
    const canManageBilling = ['ADMIN', 'FINANCE_MANAGER'].includes(userRole);
    const isEntitled = ['active', 'past_due'].includes(subscription?.status ?? '');
    const isPaid = Boolean(subscription && subscription.provider !== 'free');
    const isPending = subscription?.status === 'pending';
    const hasPendingCheckout = pendingPlan !== null;
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;
    const billingError =
        Object.values(checkoutForm.errors)[0] ??
        Object.values(renewalForm.errors)[0] ??
        Object.values(countryForm.errors)[0] ??
        Object.values(pageErrors)[0];

    const openCheckout = (planId: number) => {
        checkoutForm.post(route('organizations.subscription.checkout', {
            organization: organization.id,
            plan: planId,
        }));
    };

    const updateRenewal = (resume: boolean) => {
        renewalForm.post(route(
            resume ? 'organizations.subscription.resume' : 'organizations.subscription.cancel',
            organization.id,
        ));
    };

    const updateBillingCountry = (event: React.FormEvent) => {
        event.preventDefault();
        countryForm.patch(route('organizations.subscription.country', organization.id));
    };

    return (
        <AuthenticatedLayout>
            <Head title={`${organization.name} subscription`} />
            <div className="mx-auto max-w-5xl space-y-8">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <Link href={route('organizations.index')} className="text-sm font-semibold text-indigo-300 hover:text-indigo-200">
                            Organizations
                        </Link>
                        <h1 className="mt-2 flex items-center gap-2 text-2xl font-extrabold text-white">
                            <Building2 className="h-7 w-7 text-indigo-400" />
                            {organization.name} subscription
                        </h1>
                    </div>
                    <Link
                        href={isEntitled ? route('projects.index', { organization_id: organization.id }) : route('organizations.index')}
                        className="rounded-xl border border-slate-700 px-4 py-2 text-sm font-semibold text-slate-200 hover:border-indigo-500/60"
                    >
                        {isEntitled ? 'Back to projects' : 'Organizations'}
                    </Link>
                </div>

                {successMessage && (
                    <div className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-sm text-emerald-200">
                        {successMessage}
                    </div>
                )}
                {checkoutState === 'success' && (
                    <div className="rounded-xl border border-indigo-500/30 bg-indigo-500/10 p-4 text-sm text-indigo-200">
                        Checkout is complete. Your subscription will be activated when payment confirmation is received.
                    </div>
                )}
                {checkoutState === 'confirmed' && (
                    <div className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-sm text-emerald-200">
                        Your payment was confirmed and the subscription is active.
                    </div>
                )}
                {checkoutState === 'cancelled' && (
                    <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200">
                        Payment was not completed. Your current plan is unchanged; you can select a plan and try again.
                    </div>
                )}
                {checkoutState === 'expired' && (
                    <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200">
                        The payment was confirmed after the billing period ended, so the subscription was not activated. Contact support to review the charge.
                    </div>
                )}
                {checkoutState === 'pending' && (
                    <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200">
                        Your payment provider is still processing the payment. We’ll check again automatically.
                    </div>
                )}
                {checkoutState === 'verification_pending' && (
                    <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200">
                        We couldn’t verify the payment with the payment provider yet. We’ll retry automatically.
                    </div>
                )}
                {hasPendingCheckout && (
                    <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200">
                        {pendingPlan.is_upgrade
                            ? `The upgrade to ${pendingPlan.name} is pending. Your current plan and limits stay in effect until payment is confirmed.`
                            : `Checkout for the ${pendingPlan.name} plan is pending. Your current plan stays in effect until payment is confirmed.`}
                    </div>
                )}
                {billingError && (
                    <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-200">
                        {billingError}
                    </div>
                )}

                <form onSubmit={updateBillingCountry} className="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/70 p-5">
                    <div>
                        <h2 className="text-sm font-bold text-white">Billing country</h2>
                        <p className="mt-1 text-xs text-slate-400">
                            {billingCountryLocked
                                ? 'The billing country and currency are locked after paid checkout starts.'
                                : canManageBilling
                                    ? 'Choose the country whose currency will be used for this organization’s subscription.'
                                    : 'Only organization admins and finance managers can change the billing country.'}
                        </p>
                    </div>
                    <div className="flex flex-col gap-3 sm:flex-row">
                        <select
                            value={countryForm.data.country_id}
                            onChange={(event) => countryForm.setData('country_id', event.target.value ? Number(event.target.value) : '')}
                            disabled={billingCountryLocked || !canManageBilling}
                            required
                            className="min-w-0 flex-1 rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-100 disabled:opacity-70"
                        >
                            <option value="">Select a country</option>
                            {countries.map((country) => (
                                <option key={country.id} value={country.id}>
                                    {country.name} ({country.currency_code})
                                </option>
                            ))}
                        </select>
                        {!billingCountryLocked && canManageBilling && (
                            <button
                                type="submit"
                                disabled={countryForm.processing || countryForm.data.country_id === ''}
                                className="rounded-xl border border-slate-700 px-4 py-2.5 text-sm font-semibold text-slate-200 hover:border-indigo-500/60 disabled:opacity-50"
                            >
                                Save country
                            </button>
                        )}
                    </div>
                    {countryForm.errors.country_id && <p className="text-xs text-rose-400">{countryForm.errors.country_id}</p>}
                    {organization.country_name && (
                        <p className="text-xs text-slate-400">
                            Current billing currency: {organization.currency_code}
                        </p>
                    )}
                </form>

                <section className="grid gap-4 md:grid-cols-3">
                    <div className="rounded-2xl border border-slate-800 bg-slate-900/70 p-5 md:col-span-2">
                        <div className="flex flex-wrap items-start justify-between gap-4">
                            <div>
                                <p className="text-xs font-bold uppercase tracking-wider text-slate-400">
                                    {isPending ? 'Selected plan' : subscription?.status === 'expired' ? 'Last plan' : 'Current plan'}
                                </p>
                                <h2 className="mt-2 text-xl font-extrabold text-white">{subscription?.plan.name ?? 'No subscription'}</h2>
                                {subscription && (
                                    <p className="mt-1 text-sm text-slate-400">
                                        {subscription.provider === 'free'
                                            ? 'Free plan'
                                            : subscription.plan.amount_minor !== null
                                                && (subscription.plan.currency_code ?? organization.currency_code)
                                                && (subscription.plan.minor_unit_exponent ?? organization.minor_unit_exponent) !== null
                                                ? `${formatPrice(
                                                    subscription.plan.amount_minor,
                                                    subscription.plan.currency_code ?? organization.currency_code!,
                                                    subscription.plan.minor_unit_exponent ?? organization.minor_unit_exponent!,
                                                )} per month`
                                                : 'Paid subscription'}
                                    </p>
                                )}
                            </div>
                            <span className={`rounded-full px-3 py-1 text-xs font-bold ${
                                isEntitled ? 'bg-emerald-500/10 text-emerald-300' :
                                    isPending ? 'bg-amber-500/10 text-amber-300' : 'bg-rose-500/10 text-rose-300'
                            }`}>
                                {subscription?.status ?? 'not subscribed'}
                            </span>
                        </div>
                        {subscription && (
                            <>
                                <div className="mt-5 grid gap-3 sm:grid-cols-2">
                                    <Usage label="Projects" current={usage.projects} limit={subscription.plan.project_limit} icon={<Building2 className="h-4 w-4" />} />
                                    <Usage label="Organization members" current={usage.members} limit={subscription.plan.member_limit} icon={<Users className="h-4 w-4" />} />
                                </div>
                                {subscription.current_period_end && (
                                    <p className="mt-4 text-xs text-slate-400">
                                        {subscription.auto_renew ? 'Renews' : 'Access ends'} on {new Date(subscription.current_period_end).toLocaleDateString()}.
                                    </p>
                                )}
                                {isPaid
                                    && isEntitled
                                    && subscription.auto_renew_consent
                                    && !subscription.auto_renew
                                    && !subscription.can_auto_renew && (
                                    <p className="mt-2 text-xs text-amber-300">
                                        The payment provider did not return a reusable payment authorization. Automatic renewal is off; renew manually before access ends.
                                    </p>
                                )}
                            </>
                        )}
                        {subscription && isPaid && isEntitled && canManageBilling && (
                            <div className="mt-5 flex flex-wrap gap-3">
                                {subscription.auto_renew ? (
                                    <button
                                        type="button"
                                        onClick={() => updateRenewal(false)}
                                        disabled={renewalForm.processing}
                                        className="rounded-xl border border-slate-700 px-4 py-2.5 text-sm font-semibold text-slate-200 hover:border-amber-500/50 disabled:opacity-50"
                                    >
                                        Turn off auto-renewal
                                    </button>
                                ) : subscription.can_auto_renew && subscription.current_period_end ? (
                                    <button
                                        type="button"
                                        onClick={() => updateRenewal(true)}
                                        disabled={renewalForm.processing}
                                        className="rounded-xl border border-slate-700 px-4 py-2.5 text-sm font-semibold text-slate-200 hover:border-emerald-500/50 disabled:opacity-50"
                                    >
                                        Resume auto-renewal
                                    </button>
                                ) : null}
                            </div>
                        )}
                        {isPaid && isEntitled && (
                            <p className="mt-3 text-xs text-slate-500">
                                Turning off auto-renewal keeps your organization active through the current billing period.
                            </p>
                        )}
                    </div>

                    <div className="rounded-2xl border border-slate-800 bg-slate-900/70 p-5">
                        <p className="text-xs font-bold uppercase tracking-wider text-slate-400">Billing permissions</p>
                        <p className="mt-3 text-sm font-semibold text-white">
                            {canManageBilling ? 'You can manage this organization’s billing.' : 'Only organization admins and finance managers can change billing.'}
                        </p>
                        <p className="mt-2 text-xs leading-5 text-slate-400">
                            Project assignments do not use additional member seats. Seats count organization members only; pending invitations do not reserve seats.
                        </p>
                    </div>
                </section>

                {recoveryMode && (
                    <section className="space-y-4 rounded-2xl border border-amber-500/30 bg-amber-500/10 p-5">
                        <div>
                            <h2 className="text-base font-bold text-amber-100">Subscription access is restricted</h2>
                            {freePlanRecoveryAvailable ? (
                                <p className="mt-2 text-sm text-amber-200">
                                    This organization can return to its original Free plan. Remove projects or members until usage is within {freePlanLimits.projects} projects and {freePlanLimits.members} members; normal access will then be restored.
                                </p>
                            ) : (
                                <p className="mt-2 text-sm text-amber-200">
                                    This organization does not have a Free-plan entitlement. Renew a plan to restore access.
                                </p>
                            )}
                        </div>
                        {freePlanRecoveryAvailable && userRole === 'ADMIN' && (
                            <>
                                <Link
                                    href={route('organizations.members.index', organization.id)}
                                    className="inline-flex rounded-xl border border-amber-300/30 px-4 py-2 text-sm font-semibold text-amber-100 hover:bg-amber-400/10"
                                >
                                    Remove organization members
                                </Link>
                                {recoveryProjects.length > 0 && (
                                    <div className="divide-y divide-amber-300/20 rounded-xl border border-amber-300/20">
                                        {recoveryProjects.map((project) => (
                                            <div key={project.id} className="flex items-center justify-between gap-3 px-4 py-3">
                                                <span className="truncate text-sm text-amber-50">{project.name}</span>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        if (confirm(`Remove ${project.name} from this organization?`)) {
                                                            router.delete(route('projects.destroy', project.slug));
                                                        }
                                                    }}
                                                    className="inline-flex shrink-0 items-center gap-2 rounded-lg border border-amber-300/30 px-3 py-1.5 text-xs font-semibold text-amber-100 hover:bg-amber-400/10"
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                    Remove project
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </>
                        )}
                        {freePlanRecoveryAvailable && userRole !== 'ADMIN' && (
                            <p className="text-sm text-amber-200">Ask an organization admin to remove projects or members to restore Free-plan access.</p>
                        )}
                    </section>
                )}

                {canManageBilling && (
                    <section className="space-y-4">
                        <div>
                            <h2 className="text-lg font-bold text-white">
                                {isEntitled && isPaid ? 'Manage or upgrade plan' : hasPendingCheckout ? 'Continue checkout' : 'Choose a plan'}
                            </h2>
                            <p className="mt-1 text-sm text-slate-400">
                                Plans set the maximum number of projects and organization members.
                            </p>
                            {autoRenewSupported && (!isPaid || !isEntitled || subscription?.can_manually_renew) && (
                                <label className="mt-4 flex max-w-2xl items-start gap-3 rounded-xl border border-slate-700 bg-slate-950/60 p-4 text-sm text-slate-300">
                                    <input
                                        type="checkbox"
                                        checked={checkoutForm.data.auto_renew}
                                        onChange={(event) => checkoutForm.setData('auto_renew', event.target.checked)}
                                        className="mt-1 h-4 w-4 rounded border-slate-600 bg-slate-900 text-indigo-500 focus:ring-indigo-500"
                                    />
                                    <span>
                                        <span className="block font-semibold text-white">Automatically renew this subscription</span>
                                    If the payment provider returns a reusable authorization and we verify it, we’ll use it to automatically renew this subscription. Plan upgrades keep the current renewal setting.
                                    </span>
                                </label>
                            )}
                            {!autoRenewSupported && (!isPaid || !isEntitled || subscription?.can_manually_renew) && (
                                <p className="mt-2 text-xs text-slate-400">
                                    Automatic renewal is unavailable for this payment provider and currency.
                                </p>
                            )}
                            {checkoutForm.errors.auto_renew && (
                                <p className="mt-2 text-xs text-rose-400">{checkoutForm.errors.auto_renew}</p>
                            )}
                            {isEntitled && isPaid && plans.some((plan) => plan.can_upgrade) && (
                                <p className="mt-2 text-xs text-slate-400">
                                    Mid-cycle upgrades to a higher plan are prorated for the remaining billing period and do not change the expiry date.
                                </p>
                            )}
                        </div>
                        <div className="grid gap-4 md:grid-cols-3">
                            {plans.filter((plan) => !plan.is_free).map((plan) => (
                                <article key={plan.id} className="flex flex-col rounded-2xl border border-slate-800 bg-slate-900/70 p-5">
                                    <div className="flex items-start justify-between gap-2">
                                        <h3 className="font-bold text-white">{plan.name}</h3>
                                        <span className="text-sm font-bold text-indigo-300">
                                            {plan.can_upgrade && plan.upgrade_amount_minor !== null && plan.currency_code && plan.minor_unit_exponent !== null
                                                ? `${formatPrice(plan.upgrade_amount_minor, plan.currency_code, plan.minor_unit_exponent)} due now`
                                                : plan.amount_minor !== null && plan.currency_code && plan.minor_unit_exponent !== null
                                                    ? `${formatPrice(plan.amount_minor, plan.currency_code, plan.minor_unit_exponent)}/mo`
                                                : 'Unavailable'}
                                        </span>
                                    </div>
                                    {plan.can_upgrade && (
                                        <p className="mt-2 text-xs text-emerald-300">Prorated for the time remaining; current expiry is unchanged.</p>
                                    )}
                                    <p className="mt-2 min-h-10 text-xs leading-5 text-slate-400">{plan.description}</p>
                                    <ul className="mt-4 flex-1 space-y-2 text-xs text-slate-300">
                                        <li className="flex items-center gap-2"><CheckCircle2 className="h-4 w-4 text-emerald-400" />{plan.project_limit} projects</li>
                                        <li className="flex items-center gap-2"><CheckCircle2 className="h-4 w-4 text-emerald-400" />{plan.member_limit} organization members</li>
                                    </ul>
                                    {!organization.country_id && (
                                        <p className="mt-4 text-xs text-amber-300">Choose a billing country to see available prices.</p>
                                    )}
                                    {organization.country_id && !plan.configured && (
                                        <p className="mt-4 text-xs text-amber-300">
                                            {plan.amount_minor === null
                                                ? `No price is configured for ${organization.currency_code}.`
                                                : 'Online checkout is currently unavailable for this region. Please contact support.'}
                                        </p>
                                    )}
                                    {hasPendingCheckout && plan.id !== pendingPlan.id && (
                                        <p className="mt-4 text-xs text-amber-300">
                                            Finish or let the current checkout expire before selecting a different plan.
                                        </p>
                                    )}
                                    <button
                                        type="button"
                                        onClick={() => openCheckout(plan.id)}
                                        disabled={!organization.country_id
                                            || !plan.configured
                                            || checkoutForm.processing
                                            || (isEntitled && isPaid && plan.id === subscription?.plan.id && !subscription?.can_manually_renew)
                                            || (isEntitled && isPaid && plan.id !== subscription?.plan.id && !plan.can_upgrade)
                                            || (hasPendingCheckout && plan.id !== pendingPlan.id)
                                            }
                                        className="mt-5 rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-500 disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        {hasPendingCheckout && plan.id === pendingPlan.id
                                            ? 'Continue checkout'
                                            : isEntitled && isPaid && plan.id === subscription?.plan.id && subscription?.can_manually_renew
                                                ? 'Renew this plan'
                                            : isEntitled && plan.id === subscription?.plan.id
                                            ? 'Current plan'
                                            : isEntitled && isPaid && plan.can_upgrade
                                                ? `Upgrade to ${plan.name}`
                                            : isEntitled && isPaid && plan.id !== subscription?.plan.id
                                                ? 'Unavailable for this provider'
                                            : plan.id === subscription?.plan.id
                                                ? 'Renew this plan'
                                            : isEntitled && isPaid
                                                ? 'Change to plan'
                                                : 'Select plan'}
                                    </button>
                                </article>
                            ))}
                        </div>
                    </section>
                )}
            </div>
        </AuthenticatedLayout>
    );
}

function Usage({ label, current, limit, icon }: { label: string; current: number; limit: number; icon: ReactNode }) {
    return (
        <div className="rounded-xl border border-slate-800 bg-slate-950/60 p-4">
            <div className="flex items-center justify-between gap-2 text-xs text-slate-400">
                <span className="flex items-center gap-2">{icon}{label}</span>
                <span>{current} / {limit}</span>
            </div>
            <div className="mt-3 h-1.5 overflow-hidden rounded-full bg-slate-800">
                <div
                    className="h-full rounded-full bg-indigo-500"
                    style={{ width: `${Math.min(limit > 0 ? (current / limit) * 100 : 100, 100)}%` }}
                />
            </div>
        </div>
    );
}
