import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import { Head, Link, useForm } from '@inertiajs/react';
import { FormEvent } from 'react';
import { CheckCircle2, Code2, FolderKanban, ShieldCheck, UserCheck, XCircle } from 'lucide-react';

interface Invitation {
    token: string;
    email: string;
    role: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    status: 'PENDING' | 'ACCEPTED' | 'DECLINED' | 'EXPIRED' | 'REVOKED' | 'INVALID' | string;
    expires_at: string | null;
    project: {
        name: string;
        organization: string | null;
    };
    invited_by: { name: string };
}

interface Props {
    invitation: Invitation;
    currentUser: { name: string | null; email: string } | null;
    isInvitee: boolean;
    existingAccount: boolean;
    successMessage?: string | null;
    errors: Record<string, string>;
}

export default function Accept({
    invitation,
    currentUser,
    isInvitee,
    existingAccount,
    successMessage,
    errors,
}: Props) {
    const acceptForm = useForm({ project_invitation_token: invitation.token });
    const declineForm = useForm({ project_invitation_token: invitation.token });
    const logoutForm = useForm({ project_invitation_token: invitation.token });
    const registrationForm = useForm({
        name: '',
        email: invitation.email,
        password: '',
        password_confirmation: '',
        project_invitation_token: invitation.token,
    });

    const accept = (event: FormEvent) => {
        event.preventDefault();
        acceptForm.post(route('project-invitations.accept', invitation.token));
    };

    const decline = (event: FormEvent) => {
        event.preventDefault();
        declineForm.post(route('project-invitations.decline', invitation.token));
    };

    const register = (event: FormEvent) => {
        event.preventDefault();
        registrationForm.post(route('register'));
    };

    const logout = (event: FormEvent) => {
        event.preventDefault();
        logoutForm.post(route('logout'));
    };

    const isPending = invitation.status === 'PENDING';
    const showDashboardButton = !isPending;
    const roleLabel = invitation.role.toLowerCase();

    return (
        <div className="flex min-h-screen items-center justify-center bg-slate-950 p-4 text-slate-100">
            <Head title={`Invitation to ${invitation.project.name}`} />
            <div className="w-full max-w-lg space-y-6 rounded-3xl border border-slate-800 bg-slate-900 p-8 shadow-2xl">
                <div className="text-center">
                    <div className="mx-auto flex h-16 w-16 items-center justify-center rounded-3xl border border-indigo-500/20 bg-indigo-500/10 text-indigo-300">
                        <FolderKanban className="h-8 w-8" />
                    </div>
                    <p className="mt-5 text-xs font-bold uppercase tracking-wider text-indigo-300">
                        Project invitation
                    </p>
                    <h1 className="mt-2 text-2xl font-extrabold text-white">
                        Join {invitation.project.name}
                    </h1>
                    {invitation.project.organization && (
                        <p className="mt-1 text-sm text-slate-400">
                            Part of {invitation.project.organization}
                        </p>
                    )}
                    <p className="mt-3 text-sm text-slate-400">
                        {invitation.invited_by.name} invited {invitation.email} to join as a {roleLabel}.
                    </p>
                </div>

                <div className="flex items-center justify-center gap-2 rounded-2xl border border-slate-800 bg-slate-950/80 p-4">
                    {invitation.role === 'ADMIN' && <ShieldCheck className="h-5 w-5 text-purple-400" />}
                    {invitation.role === 'DEVELOPER' && <Code2 className="h-5 w-5 text-amber-400" />}
                    {invitation.role === 'TESTER' && <UserCheck className="h-5 w-5 text-indigo-400" />}
                    <span className="text-sm font-extrabold text-white">{invitation.role}</span>
                </div>

                {successMessage && (
                    <p className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm text-emerald-300">
                        {successMessage}
                    </p>
                )}

                {invitation.status === 'EXPIRED' && (
                    <p className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200">
                        This invitation has expired. Ask a project administrator to send a new one.
                    </p>
                )}

                {invitation.status === 'ACCEPTED' && (
                    <p className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-sm text-emerald-200">
                        This invitation has already been accepted.
                    </p>
                )}

                {invitation.status === 'DECLINED' && (
                    <p className="rounded-xl border border-slate-700 bg-slate-950/60 p-4 text-sm text-slate-300">
                        You declined this invitation.
                    </p>
                )}

                {invitation.status === 'REVOKED' && (
                    <p className="rounded-xl border border-slate-700 bg-slate-950/60 p-4 text-sm text-slate-300">
                        This invitation was withdrawn by a project administrator.
                    </p>
                )}

                {invitation.status === 'INVALID' && (
                    <p className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm text-amber-200">
                        This invitation is no longer valid because the organization has no available member seats.
                    </p>
                )}

                {showDashboardButton && (
                    <Link
                        href={route('dashboard')}
                        className="inline-flex w-full items-center justify-center rounded-xl border border-slate-700 px-4 py-3 text-sm font-bold text-slate-200 transition hover:border-indigo-500/50 hover:text-white"
                    >
                        Go to dashboard
                    </Link>
                )}

                {isPending && isInvitee && (
                    <div className="space-y-4">
                        <p className="text-center text-sm text-slate-300">
                            Welcome, <span className="font-semibold text-white">{currentUser?.name}</span>. You are signed in as{' '}
                            {currentUser?.email}.
                        </p>
                        <InputError message={errors.invitation} />
                        <div className="grid gap-3 sm:grid-cols-2">
                            <form onSubmit={accept}>
                                <PrimaryButton disabled={acceptForm.processing} className="w-full justify-center bg-indigo-600 hover:bg-indigo-500">
                                    <CheckCircle2 className="mr-2 h-4 w-4" />
                                    {acceptForm.processing ? 'Joining…' : 'Accept invitation'}
                                </PrimaryButton>
                            </form>
                            <form onSubmit={decline}>
                                <button
                                    type="submit"
                                    disabled={declineForm.processing}
                                    className="inline-flex w-full items-center justify-center rounded-md border border-slate-700 px-4 py-2 text-sm font-medium text-slate-300 transition hover:border-rose-500/50 hover:text-rose-300 disabled:opacity-50"
                                >
                                    <XCircle className="mr-2 h-4 w-4" />
                                    {declineForm.processing ? 'Declining…' : 'Decline'}
                                </button>
                            </form>
                        </div>
                    </div>
                )}

                {isPending && currentUser && !isInvitee && (
                    <div className="space-y-4">
                        <p className="text-sm text-amber-200">
                            You are signed in as {currentUser.email}. This invitation was sent to a different email address.
                            Sign out to continue with the invited account.
                        </p>
                        <InputError message={errors.invitation} />
                        <form onSubmit={logout}>
                            <PrimaryButton disabled={logoutForm.processing} className="w-full justify-center">
                                {logoutForm.processing ? 'Signing out…' : 'Sign out and continue'}
                            </PrimaryButton>
                        </form>
                    </div>
                )}

                {isPending && !currentUser && existingAccount && (
                    <div className="space-y-4 text-center">
                        <p className="text-sm text-slate-300">
                            Sign in with the invited email address to accept or decline this invitation.
                        </p>
                        <Link
                            href={route('login', { project_invitation_token: invitation.token })}
                            className="inline-flex w-full items-center justify-center rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white transition hover:bg-indigo-500"
                        >
                            Log in to continue
                        </Link>
                    </div>
                )}

                {isPending && !currentUser && !existingAccount && (
                    <form onSubmit={register} className="space-y-4 border-t border-slate-800 pt-5">
                        <p className="text-sm text-slate-300">
                            Create an account with the invited email to accept or decline.
                        </p>
                        <div>
                            <InputLabel htmlFor="name" value="Your name" />
                            <TextInput
                                id="name"
                                value={registrationForm.data.name}
                                onChange={(event) => registrationForm.setData('name', event.target.value)}
                                autoComplete="name"
                                required
                                className="mt-1 block w-full"
                            />
                            <InputError message={registrationForm.errors.name} className="mt-2" />
                        </div>
                        <div>
                            <InputLabel htmlFor="email" value="Invited email" />
                            <TextInput
                                id="email"
                                type="email"
                                value={registrationForm.data.email}
                                readOnly
                                className="mt-1 block w-full cursor-not-allowed opacity-75"
                            />
                            <InputError message={registrationForm.errors.email} className="mt-2" />
                        </div>
                        <div>
                            <InputLabel htmlFor="password" value="Password" />
                            <TextInput
                                id="password"
                                type="password"
                                value={registrationForm.data.password}
                                onChange={(event) => registrationForm.setData('password', event.target.value)}
                                autoComplete="new-password"
                                required
                                className="mt-1 block w-full"
                            />
                            <InputError message={registrationForm.errors.password} className="mt-2" />
                        </div>
                        <div>
                            <InputLabel htmlFor="password_confirmation" value="Confirm password" />
                            <TextInput
                                id="password_confirmation"
                                type="password"
                                value={registrationForm.data.password_confirmation}
                                onChange={(event) => registrationForm.setData('password_confirmation', event.target.value)}
                                autoComplete="new-password"
                                required
                                className="mt-1 block w-full"
                            />
                            <InputError message={registrationForm.errors.password_confirmation} className="mt-2" />
                            <InputError message={registrationForm.errors.project_invitation_token} className="mt-2" />
                        </div>
                        <PrimaryButton disabled={registrationForm.processing} className="w-full justify-center">
                            {registrationForm.processing ? 'Creating account…' : 'Create account'}
                        </PrimaryButton>
                        <p className="text-center text-xs text-slate-500">
                            Already have an account?{' '}
                            <Link
                                href={route('login', { project_invitation_token: invitation.token })}
                                className="font-semibold text-indigo-300 hover:text-indigo-200"
                            >
                                Log in
                            </Link>
                        </p>
                    </form>
                )}

                <p className="text-center text-xs text-slate-500">
                    {invitation.expires_at
                        ? `Invitation expires ${new Date(invitation.expires_at).toLocaleString()}.`
                        : 'This invitation does not have an expiration date.'}
                </p>
            </div>
        </div>
    );
}
