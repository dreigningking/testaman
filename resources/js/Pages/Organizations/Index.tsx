import React, { useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Building2, Edit3, FolderKanban, Plus, Trash2, Users, X } from 'lucide-react';

interface Organization {
    id: number;
    name: string;
    country: string | null;
    logo?: string | null;
    role: string;
    projects_count: number;
    members_count: number;
    subscription: {
        status: string;
        plan_name: string;
        project_limit: number;
        member_limit: number;
    } | null;
}

interface SubscriptionPlan {
    id: number;
    name: string;
    description: string | null;
    project_limit: number;
    member_limit: number;
    is_free: boolean;
    prices: {
        currency_code: string;
        currency_symbol: string | null;
        minor_unit_exponent: number;
        amount_minor: number;
        payment_gateway: 'paystack' | 'flutterwave' | 'unsupported';
        auto_renew_supported: boolean;
        configured: boolean;
    }[];
}

interface Country {
    id: number;
    name: string;
    currency_code: string;
    currency_symbol: string | null;
}

interface Props {
    organizations: Organization[];
    countries: Country[];
    plans: SubscriptionPlan[];
    freeOrganizationAvailable: boolean;
}

const formatPrice = (amountMinor: number, currency: string, exponent: number) =>
    new Intl.NumberFormat(undefined, {
        style: 'currency',
        currency,
        minimumFractionDigits: exponent,
        maximumFractionDigits: exponent,
    }).format(amountMinor / (10 ** exponent));

const resolvePlanPrice = (plan: SubscriptionPlan, currencyCode?: string) => {
    if (!currencyCode) {
        return undefined;
    }

    return plan.prices.find((price) => price.currency_code === currencyCode)
        ?? (!plan.is_free ? plan.prices.find((price) => price.currency_code === 'USD') : undefined);
};

export default function Index({ organizations, countries, plans, freeOrganizationAvailable }: Props) {
    const [editingOrganization, setEditingOrganization] = useState<Organization | null>(null);
    const editForm = useForm<{ name: string; logo: string }>({
        name: '',
        logo: '',
    });

    const { data, setData, post, processing, errors } = useForm<{
        name: string;
        logo: string;
        country_id: number | '';
        subscription_plan_id: number | '';
        auto_renew: boolean;
    }>({
        name: '',
        logo: '',
        country_id: '',
        subscription_plan_id: plans.find((plan) => plan.is_free && freeOrganizationAvailable)?.id ?? plans[0]?.id ?? '',
        auto_renew: true,
    });
    const selectedPlan = plans.find((plan) => plan.id === Number(data.subscription_plan_id));
    const selectedCountry = countries.find((country) => country.id === Number(data.country_id));
    const selectedPrice = selectedPlan ? resolvePlanPrice(selectedPlan, selectedCountry?.currency_code) : undefined;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('organizations.store'));
    };

    const submitEditOrganization = (event: React.FormEvent) => {
        event.preventDefault();
        if (!editingOrganization) {
            return;
        }
        editForm.put(route('organizations.update', editingOrganization.id), {
            onSuccess: () => {
                setEditingOrganization(null);
                editForm.reset();
            },
        });
    };

    return (
        <AuthenticatedLayout>
            <Head title="Organizations" />

            <div className="mx-auto max-w-5xl space-y-8">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-extrabold text-white">
                            <Building2 className="h-7 w-7 text-indigo-400" />
                            Organizations
                        </h1>
                        <p className="mt-1 text-sm text-slate-400">
                            Organizations hold projects, teams, and subscriptions.
                        </p>
                    </div>
                </div>

                {organizations.length > 0 ? (
                    <div className="grid gap-4 md:grid-cols-2">
                        {organizations.map((organization) => (
                            <div
                                key={organization.id}
                                className="rounded-2xl border border-slate-800 bg-slate-900/70 p-6"
                            >
                                <Link
                                    href={organization.subscription && ['active', 'past_due'].includes(organization.subscription.status)
                                        ? route('projects.index', { organization_id: organization.id })
                                        : route('organizations.subscription.show', organization.id)}
                                    className="block rounded-xl transition hover:opacity-90"
                                >
                                    <div className="flex items-center gap-4">
                                        {organization.logo ? (
                                            <img src={organization.logo} alt="" className="h-12 w-12 rounded-xl object-cover" />
                                        ) : (
                                            <div className="flex h-12 w-12 items-center justify-center rounded-xl bg-indigo-500/10 text-indigo-300">
                                                <Building2 className="h-6 w-6" />
                                            </div>
                                        )}
                                        <div className="min-w-0 flex-1">
                                            <h2 className="truncate text-base font-bold text-white">{organization.name}</h2>
                                            <p className="text-xs uppercase tracking-wide text-indigo-300">{organization.role}</p>
                                            <p className="text-xs text-slate-400">{organization.country ?? 'Country not set'}</p>
                                        </div>
                                    </div>
                                    <div className="mt-5 flex gap-5 border-t border-slate-800 pt-4 text-xs text-slate-400">
                                        <span className="flex items-center gap-2"><FolderKanban className="h-4 w-4" />{organization.projects_count} projects</span>
                                        <span className="flex items-center gap-2"><Users className="h-4 w-4" />{organization.members_count} members</span>
                                    </div>
                                </Link>
                                <div className="mt-4 border-t border-slate-800 pt-3">
                                    <div className="mb-3 flex flex-wrap items-center justify-between gap-2 text-xs">
                                        <span className="text-slate-400">
                                            {organization.subscription?.plan_name ?? 'No plan'} · {organization.projects_count}/
                                            {organization.subscription?.project_limit ?? 0} projects · {organization.members_count}/
                                            {organization.subscription?.member_limit ?? 0} members
                                        </span>
                                        <span className={organization.subscription?.status === 'expired' || organization.subscription?.status === 'recovery_required'
                                            ? 'font-semibold text-amber-300'
                                            : 'font-semibold text-emerald-300'}>
                                            {organization.subscription?.status === 'recovery_required'
                                                ? 'Free plan recovery required'
                                                : organization.subscription?.status === 'expired'
                                                    ? 'Subscription expired'
                                                    : organization.subscription?.status ?? 'Subscription pending'}
                                        </span>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                                        <Link
                                            href={route('organizations.subscription.show', organization.id)}
                                            className="text-xs font-semibold text-indigo-300 hover:text-indigo-200"
                                        >
                                            View subscription and usage
                                        </Link>
                                        <Link
                                            href={route('organizations.members.index', organization.id)}
                                            className="text-xs font-semibold text-indigo-300 hover:text-indigo-200"
                                        >
                                            Manage organization members
                                        </Link>
                                        {organization.role === 'ADMIN' && (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setEditingOrganization(organization);
                                                        editForm.setData({
                                                            name: organization.name,
                                                            logo: organization.logo ?? '',
                                                        });
                                                    }}
                                                    className="inline-flex items-center gap-1 text-xs font-semibold text-slate-300 hover:text-white"
                                                >
                                                    <Edit3 className="h-3.5 w-3.5" />
                                                    Edit
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        if (confirm(`Delete "${organization.name}" and all of its projects? This cannot be undone.`)) {
                                                            router.delete(route('organizations.destroy', organization.id));
                                                        }
                                                    }}
                                                    className="inline-flex items-center gap-1 text-xs font-semibold text-rose-400 hover:text-rose-300"
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                    Delete
                                                </button>
                                            </>
                                        )}
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>
                ) : (
                    <div className="rounded-2xl border border-dashed border-slate-700 bg-slate-900/50 p-8 text-center">
                        <p className="font-semibold text-white">Create your first organization</p>
                        <p className="mt-2 text-sm text-slate-400">You’ll manage projects and invite teams from an organization.</p>
                    </div>
                )}

                <form onSubmit={submit} className="space-y-5 rounded-2xl border border-slate-800 bg-slate-900/60 p-6">
                        <h2 className="flex items-center gap-2 text-base font-bold text-white">
                            <Plus className="h-5 w-5 text-indigo-400" />
                            Create organization and choose a plan
                        </h2>
                        <div>
                            <label htmlFor="organization-country" className="mb-1 block text-xs font-semibold text-slate-300">
                                Organization country and billing currency
                            </label>
                            <select
                                id="organization-country"
                                value={data.country_id}
                                onChange={(event) => {
                                    const countryId = event.target.value ? Number(event.target.value) : '';
                                    const country = countries.find((item) => item.id === Number(countryId));
                                    const firstAvailablePlan = plans.find((plan) => {
                                        const resolvedPrice = resolvePlanPrice(plan, country?.currency_code);
                                        return Boolean(resolvedPrice?.configured) && (!plan.is_free || freeOrganizationAvailable);
                                    });
                                    const resolvedPrice = firstAvailablePlan
                                        ? resolvePlanPrice(firstAvailablePlan, country?.currency_code)
                                        : undefined;

                                    setData((previous) => ({
                                        ...previous,
                                        country_id: countryId,
                                        subscription_plan_id: firstAvailablePlan ? firstAvailablePlan.id : previous.subscription_plan_id,
                                        auto_renew: firstAvailablePlan
                                            ? Boolean(!firstAvailablePlan.is_free && resolvedPrice?.auto_renew_supported)
                                            : previous.auto_renew,
                                    }));
                                }}
                                required
                                className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-100"
                            >
                                <option value="">Select a country</option>
                                {countries.map((country) => (
                                    <option key={country.id} value={country.id}>
                                        {country.name} ({country.currency_code})
                                    </option>
                                ))}
                            </select>
                            {errors.country_id && <p className="mt-1 text-xs text-rose-400">{errors.country_id}</p>}
                            <p className="mt-1 text-xs text-slate-500">
                                Subscription prices are billed in the selected country’s currency.
                            </p>
                        </div>
                        <div className="grid gap-3 md:grid-cols-3">
                            {plans.map((plan) => {
                                const price = resolvePlanPrice(plan, selectedCountry?.currency_code);
                                const disabled = !price?.configured || (plan.is_free && !freeOrganizationAvailable);
                                const selected = Number(data.subscription_plan_id) === plan.id;

                                return (
                                    <label
                                        key={plan.id}
                                        className={`cursor-pointer rounded-2xl border p-4 transition ${
                                            selected ? 'border-indigo-500 bg-indigo-500/10' : 'border-slate-700 bg-slate-950/60'
                                        } ${disabled ? 'opacity-50' : 'hover:border-indigo-500/60'}`}
                                    >
                                        <input
                                            type="radio"
                                            name="subscription_plan_id"
                                            value={plan.id}
                                            checked={selected}
                                            disabled={disabled}
                                            onChange={() => {
                                                setData((previous) => ({
                                                    ...previous,
                                                    subscription_plan_id: plan.id,
                                                    auto_renew: Boolean(!plan.is_free && price?.auto_renew_supported),
                                                }));
                                            }}
                                            className="sr-only"
                                        />
                                        <div className="flex items-start justify-between gap-2">
                                            <span className="font-bold text-white">{plan.name}</span>
                                            <span className="text-xs font-semibold text-indigo-300">
                                                {plan.is_free
                                                    ? 'Free'
                                                    : price
                                                        ? `${formatPrice(price.amount_minor, price.currency_code, price.minor_unit_exponent)}/mo`
                                                        : selectedCountry
                                                            ? 'Unavailable'
                                                            : 'Choose a country'}
                                            </span>
                                        </div>
                                        <p className="mt-2 text-xs text-slate-400">{plan.description}</p>
                                        <div className="mt-3 flex flex-wrap gap-3 text-[11px] text-slate-300">
                                            <span>{plan.project_limit} projects</span>
                                            <span>{plan.member_limit} organization members</span>
                                        </div>
                                        {plan.is_free && !freeOrganizationAvailable && (
                                            <p className="mt-3 text-[11px] text-amber-300">Already claimed for your account.</p>
                                        )}
                                        {selectedCountry && !price && !plan.is_free && (
                                            <p className="mt-3 text-[11px] text-amber-300">No price is configured for {selectedCountry.currency_code}.</p>
                                        )}
                                        {price && !price.configured && !plan.is_free && (
                                            <p className="mt-3 text-[11px] text-amber-300">
                                                Online checkout is currently unavailable for this region. Please contact support.
                                            </p>
                                        )}
                                    </label>
                                );
                            })}
                        </div>
                        {errors.subscription_plan_id && <p className="text-xs text-rose-400">{errors.subscription_plan_id}</p>}
                        {selectedPlan && !selectedPlan.is_free && selectedPrice?.auto_renew_supported && (
                            <label className="flex items-start gap-3 rounded-xl border border-slate-700 bg-slate-950/60 p-4 text-sm text-slate-300">
                                <input
                                    type="checkbox"
                                    checked={data.auto_renew}
                                    onChange={(event) => setData('auto_renew', event.target.checked)}
                                    className="mt-1 h-4 w-4 rounded border-slate-600 bg-slate-900 text-indigo-500 focus:ring-indigo-500"
                                />
                                <span>
                                    <span className="block font-semibold text-white">Automatically renew this subscription</span>
                                    If the payment provider returns a reusable card authorization, we’ll charge it when this subscription is due.
                                </span>
                            </label>
                        )}
                        {selectedPlan && !selectedPlan.is_free && selectedPrice && !selectedPrice.auto_renew_supported && (
                            <p className="text-xs text-slate-400">
                                Automatic renewal is unavailable for this payment provider and currency.
                            </p>
                        )}
                        {errors.auto_renew && <p className="text-xs text-rose-400">{errors.auto_renew}</p>}
                        <div>
                            <label htmlFor="organization-name" className="mb-1 block text-xs font-semibold text-slate-300">Organization name</label>
                            <input
                                id="organization-name"
                                value={data.name}
                                onChange={(event) => setData('name', event.target.value)}
                                required
                                maxLength={255}
                                className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-100"
                            />
                            {errors.name && <p className="mt-1 text-xs text-rose-400">{errors.name}</p>}
                        </div>
                        <div>
                            <label htmlFor="organization-logo" className="mb-1 block text-xs font-semibold text-slate-300">Logo URL (optional)</label>
                            <input
                                id="organization-logo"
                                type="url"
                                value={data.logo}
                                onChange={(event) => setData('logo', event.target.value)}
                                placeholder="https://example.com/logo.png"
                                className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-100"
                            />
                            {errors.logo && <p className="mt-1 text-xs text-rose-400">{errors.logo}</p>}
                        </div>
                        <button
                            type="submit"
                            disabled={processing
                                || !selectedCountry
                                || !selectedPlan
                                || !selectedPrice?.configured
                                || (selectedPlan.is_free && !freeOrganizationAvailable)}
                            className="inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                        >
                            <Plus className="h-4 w-4" />
                            {processing ? 'Continuing…' : selectedPlan?.is_free ? 'Create free organization' : 'Create organization and continue to checkout'}
                        </button>
                    </form>
            </div>

            {editingOrganization && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm">
                    <div className="w-full max-w-md space-y-4 rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-slate-800 pb-3">
                            <h2 className="text-base font-bold text-white">Edit organization</h2>
                            <button
                                type="button"
                                onClick={() => setEditingOrganization(null)}
                                className="text-slate-400 hover:text-white"
                            >
                                <X className="h-5 w-5" />
                            </button>
                        </div>
                        <form onSubmit={submitEditOrganization} className="space-y-4">
                            <div>
                                <label htmlFor="edit-org-name" className="mb-1 block text-xs font-semibold text-slate-300">
                                    Organization name
                                </label>
                                <input
                                    id="edit-org-name"
                                    value={editForm.data.name}
                                    onChange={(event) => editForm.setData('name', event.target.value)}
                                    required
                                    maxLength={255}
                                    className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-100"
                                />
                                {editForm.errors.name && <p className="mt-1 text-xs text-rose-400">{editForm.errors.name}</p>}
                            </div>
                            <div>
                                <label htmlFor="edit-org-logo" className="mb-1 block text-xs font-semibold text-slate-300">
                                    Logo URL (optional)
                                </label>
                                <input
                                    id="edit-org-logo"
                                    type="url"
                                    value={editForm.data.logo}
                                    onChange={(event) => editForm.setData('logo', event.target.value)}
                                    placeholder="https://example.com/logo.png"
                                    className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-100"
                                />
                                {editForm.errors.logo && <p className="mt-1 text-xs text-rose-400">{editForm.errors.logo}</p>}
                            </div>
                            <div className="flex justify-end gap-2 border-t border-slate-800 pt-3">
                                <button
                                    type="button"
                                    onClick={() => setEditingOrganization(null)}
                                    className="rounded-xl px-4 py-2 text-xs font-medium text-slate-400 hover:text-white"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={editForm.processing}
                                    className="rounded-xl bg-indigo-600 px-5 py-2 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                                >
                                    {editForm.processing ? 'Saving…' : 'Save changes'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
