import React from 'react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Ban, Building2, ShieldCheck, UserPlus, Users, Trash2 } from 'lucide-react';

type OrganizationRole = 'ADMIN' | 'PROJECT_MANAGER' | 'FINANCE_MANAGER' | 'MEMBER';

interface Member {
    id: number;
    user_id: number;
    role: OrganizationRole;
    joined_at: string;
    user: { name: string; email: string };
}

interface Invitation {
    id: number;
    email: string;
    role: OrganizationRole;
    created_at: string;
    invited_by?: { name: string };
}

interface Props {
    organization: { id: number; name: string; created_by_id: number };
    members: Member[];
    invitations: Invitation[];
    userRole: OrganizationRole;
    recoveryMode: boolean;
}

const roles: OrganizationRole[] = ['ADMIN', 'PROJECT_MANAGER', 'FINANCE_MANAGER', 'MEMBER'];

export default function Members({ organization, members, invitations, userRole, recoveryMode }: Props) {
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;
    const actionError = pageErrors.member || pageErrors.role || pageErrors.invitation;
    const { data, setData, post, processing, errors, reset } = useForm<{
        email: string;
        role: OrganizationRole;
    }>({
        email: '',
        role: 'MEMBER',
    });

    const submitInvite = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('organizations.members.invite', organization.id), {
            onSuccess: () => reset(),
        });
    };

    return (
        <AuthenticatedLayout>
            <Head title={`${organization.name} - Members`} />
            <div className="mx-auto max-w-5xl space-y-8">
                <header className="flex items-center gap-3">
                    <Building2 className="h-7 w-7 text-indigo-400" />
                    <div>
                        <h1 className="text-2xl font-extrabold text-white">{organization.name} members</h1>
                        <p className="text-sm text-slate-400">Manage organization access and responsibilities.</p>
                    </div>
                </header>

                {recoveryMode && (
                    <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200">
                        Subscription access is restricted. You can remove organization members to return to the Free plan limits; inviting members and changing roles are unavailable until access is restored.
                    </div>
                )}

                {actionError && (
                    <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-200">
                        {actionError}
                    </div>
                )}

                {userRole === 'ADMIN' && !recoveryMode && (
                    <form onSubmit={submitInvite} className="flex flex-col gap-3 rounded-2xl border border-slate-800 bg-slate-900/60 p-5 sm:flex-row sm:items-end">
                        <div className="flex-1">
                            <label htmlFor="organization-invite-email" className="mb-1 block text-xs font-semibold text-slate-300">Email address</label>
                            <input
                                id="organization-invite-email"
                                type="email"
                                value={data.email}
                                onChange={(event) => setData('email', event.target.value)}
                                required
                                className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-100"
                            />
                            {errors.email && <p className="mt-1 text-xs text-rose-400">{errors.email}</p>}
                        </div>
                        <div>
                            <label htmlFor="organization-invite-role" className="mb-1 block text-xs font-semibold text-slate-300">Organization role</label>
                            <select
                                id="organization-invite-role"
                                value={data.role}
                                onChange={(event) => setData('role', event.target.value as OrganizationRole)}
                                className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-100"
                            >
                                {roles.map((role) => <option key={role} value={role}>{role.replace('_', ' ')}</option>)}
                            </select>
                        </div>
                        <button
                            type="submit"
                            disabled={processing}
                            className="inline-flex items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                        >
                            <UserPlus className="h-4 w-4" />
                            {processing ? 'Sending…' : 'Invite member'}
                        </button>
                    </form>
                )}

                <section className="overflow-hidden rounded-2xl border border-slate-800 bg-slate-900/60">
                    <h2 className="flex items-center gap-2 border-b border-slate-800 px-5 py-4 text-sm font-bold text-white">
                        <Users className="h-4 w-4 text-indigo-400" />
                        Members ({members.length})
                    </h2>
                    <div className="divide-y divide-slate-800">
                        {members.map((member) => (
                            <div key={member.id} className="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-semibold text-white">{member.user.name}</p>
                                    <p className="truncate text-xs text-slate-400">{member.user.email}</p>
                                </div>
                                {userRole === 'ADMIN' && member.user_id !== organization.created_by_id ? (
                                    <div className="flex items-center gap-2">
                                        {!recoveryMode && (
                                            <select
                                                aria-label={`Role for ${member.user.name}`}
                                                value={member.role}
                                                onChange={(event) => router.patch(
                                                    route('organizations.members.role', [organization.id, member.id]),
                                                    { role: event.target.value },
                                                    { preserveScroll: true },
                                                )}
                                                className="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-2 text-xs text-slate-200"
                                            >
                                                {roles.map((role) => <option key={role} value={role}>{role.replace('_', ' ')}</option>)}
                                            </select>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() => {
                                                if (confirm(`Remove ${member.user.name} from this organization?`)) {
                                                    router.delete(route('organizations.members.destroy', [organization.id, member.id]));
                                                }
                                            }}
                                            aria-label={`Remove ${member.user.name}`}
                                            className="rounded-lg p-2 text-slate-400 hover:bg-rose-500/10 hover:text-rose-300"
                                        >
                                            <Trash2 className="h-4 w-4" />
                                        </button>
                                    </div>
                                ) : (
                                    <span className="inline-flex items-center gap-1.5 rounded-lg border border-indigo-500/20 bg-indigo-500/10 px-2.5 py-1.5 text-[10px] font-bold uppercase text-indigo-300">
                                        {member.user_id === organization.created_by_id && <ShieldCheck className="h-3.5 w-3.5" />}
                                        {member.role.replace('_', ' ')}
                                    </span>
                                )}
                            </div>
                        ))}
                    </div>
                </section>

                {invitations.length > 0 && (
                    <section className="overflow-hidden rounded-2xl border border-slate-800 bg-slate-900/60">
                        <h2 className="border-b border-slate-800 px-5 py-4 text-sm font-bold text-white">
                            Pending invitations ({invitations.length})
                        </h2>
                        <div className="divide-y divide-slate-800">
                            {invitations.map((invitation) => (
                                <div key={invitation.id} className="flex flex-wrap items-center gap-2 px-5 py-4 text-xs">
                                    <span className="min-w-0 flex-1 truncate text-slate-200">{invitation.email}</span>
                                    <span className="text-indigo-300">{invitation.role.replace('_', ' ')}</span>
                                    <span className="text-slate-500">Invited by {invitation.invited_by?.name ?? 'an admin'}</span>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            if (confirm(`Revoke the invitation for ${invitation.email}?`)) {
                                                router.delete(
                                                    route('organizations.invitations.destroy', [organization.id, invitation.id]),
                                                    { preserveScroll: true },
                                                );
                                            }
                                        }}
                                        aria-label={`Revoke invitation for ${invitation.email}`}
                                        className="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-rose-300 hover:bg-rose-500/10"
                                    >
                                        <Ban className="h-3.5 w-3.5" />
                                        Revoke
                                    </button>
                                </div>
                            ))}
                        </div>
                    </section>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
