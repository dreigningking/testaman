import React from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Building2, FolderKanban, Plus, Users } from 'lucide-react';

interface Organization {
    id: number;
    name: string;
    logo?: string | null;
    role: string;
    projects_count: number;
    members_count: number;
}

interface Props {
    organizations: Organization[];
    canCreateOrganization: boolean;
}

export default function Index({ organizations, canCreateOrganization }: Props) {
    const { data, setData, post, processing, errors } = useForm({
        name: '',
        logo: '',
    });
    const organizationLimitError = Object.entries(errors).find(([field]) => field === 'organization')?.[1];

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('organizations.store'));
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
                    {!canCreateOrganization && (
                        <p className="rounded-xl border border-amber-500/30 bg-amber-500/10 px-4 py-2 text-xs text-amber-200">
                            Your current plan allows one organization.
                        </p>
                    )}
                </div>

                {organizations.length > 0 ? (
                    <div className="grid gap-4 md:grid-cols-2">
                        {organizations.map((organization) => (
                            <div
                                key={organization.id}
                                className="rounded-2xl border border-slate-800 bg-slate-900/70 p-6"
                            >
                                <Link
                                    href={route('projects.index', { organization_id: organization.id })}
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
                                        </div>
                                    </div>
                                    <div className="mt-5 flex gap-5 border-t border-slate-800 pt-4 text-xs text-slate-400">
                                        <span className="flex items-center gap-2"><FolderKanban className="h-4 w-4" />{organization.projects_count} projects</span>
                                        <span className="flex items-center gap-2"><Users className="h-4 w-4" />{organization.members_count} members</span>
                                    </div>
                                </Link>
                                <div className="mt-4 border-t border-slate-800 pt-3">
                                    <Link
                                        href={route('organizations.members.index', organization.id)}
                                        className="text-xs font-semibold text-indigo-300 hover:text-indigo-200"
                                    >
                                        Manage organization members
                                    </Link>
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

                {canCreateOrganization && (
                    <form onSubmit={submit} className="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/60 p-6">
                        <h2 className="flex items-center gap-2 text-base font-bold text-white">
                            <Plus className="h-5 w-5 text-indigo-400" />
                            Create organization
                        </h2>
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
                        {organizationLimitError && <p className="text-xs text-rose-400">{organizationLimitError}</p>}
                        <button
                            type="submit"
                            disabled={processing}
                            className="inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                        >
                            <Plus className="h-4 w-4" />
                            {processing ? 'Creating…' : 'Create organization'}
                        </button>
                    </form>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
