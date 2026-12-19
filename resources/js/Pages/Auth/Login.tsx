import Checkbox from '@/Components/Checkbox';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import GuestLayout from '@/Layouts/GuestLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { FormEventHandler } from 'react';
import { ShieldCheck, UserCheck, Code2, UserPlus } from 'lucide-react';

export default function Login({
    status,
    canResetPassword,
    demoLoginEnabled = false,
    invitationToken,
    invitationEmail,
    projectInvitationToken,
    projectInvitationEmail,
}: {
    status?: string;
    canResetPassword: boolean;
    demoLoginEnabled?: boolean;
    invitationToken?: string | null;
    invitationEmail?: string | null;
    projectInvitationToken?: string | null;
    projectInvitationEmail?: string | null;
}) {
    const { data, setData, post, processing, errors, reset } = useForm({
        email: invitationEmail ?? projectInvitationEmail ?? '',
        password: '',
        remember: false as boolean,
        invitation_token: invitationToken ?? '',
        project_invitation_token: projectInvitationToken ?? '',
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();

        post(route('login'), {
            onFinish: () => reset('password'),
        });
    };

    const loginAs = (email: string) => {
        router.post(route('login'), {
            email,
            password: 'password',
            remember: true,
            invitation_token: invitationToken ?? '',
            project_invitation_token: projectInvitationToken ?? '',
        });
    };

    return (
        <GuestLayout>
            <Head title="Log in" />

            <div className="space-y-6">
                {/* Header */}
                <div className="text-center space-y-1">
                    <h1 className="text-xl font-extrabold text-white">Log in to Testaman</h1>
                    <p className="text-xs text-slate-400">
                        {invitationToken || projectInvitationToken
                            ? 'Sign in to return to your invitation.'
                            : 'Multi-Project User Testing & Issue Tracking'}
                    </p>
                </div>

                {/* 1-Click Demo Accounts Banner (local environments only) */}
                {demoLoginEnabled && (
                <div className="bg-slate-950/80 border border-slate-800 rounded-2xl p-4 space-y-2">
                    <p className="text-[11px] font-bold uppercase tracking-wider text-indigo-400 text-center">
                        ⚡ Quick Demo Accounts (Password: password)
                    </p>
                    <div className="grid grid-cols-3 gap-2 pt-1">
                        <button
                            type="button"
                            onClick={() => loginAs('admin@example.com')}
                            className="flex flex-col items-center justify-center p-2 rounded-xl bg-purple-500/10 hover:bg-purple-500/20 border border-purple-500/30 text-purple-300 transition-colors"
                        >
                            <ShieldCheck className="w-4 h-4 mb-1 text-purple-400" />
                            <span className="text-[11px] font-bold">Admin</span>
                        </button>

                        <button
                            type="button"
                            onClick={() => loginAs('tester@example.com')}
                            className="flex flex-col items-center justify-center p-2 rounded-xl bg-indigo-500/10 hover:bg-indigo-500/20 border border-indigo-500/30 text-indigo-300 transition-colors"
                        >
                            <UserCheck className="w-4 h-4 mb-1 text-indigo-400" />
                            <span className="text-[11px] font-bold">Tester</span>
                        </button>

                        <button
                            type="button"
                            onClick={() => loginAs('dev@example.com')}
                            className="flex flex-col items-center justify-center p-2 rounded-xl bg-amber-500/10 hover:bg-amber-500/20 border border-amber-500/30 text-amber-300 transition-colors"
                        >
                            <Code2 className="w-4 h-4 mb-1 text-amber-400" />
                            <span className="text-[11px] font-bold">Developer</span>
                        </button>
                    </div>
                </div>
                )}

                {status && (
                    <div className="text-xs font-medium text-emerald-400 text-center">
                        {status}
                    </div>
                )}

                <form onSubmit={submit} className="space-y-4">
                    <div>
                        <InputLabel htmlFor="email" value="Email" />
                        <TextInput
                            id="email"
                            type="email"
                            name="email"
                            value={data.email}
                            className="mt-1 block w-full bg-slate-950 border-slate-800 text-slate-200"
                            autoComplete="username"
                            isFocused={true}
                            onChange={(e) => setData('email', e.target.value)}
                        />
                        <InputError message={errors.email} className="mt-2" />
                    </div>

                    <div>
                        <InputLabel htmlFor="password" value="Password" />
                        <TextInput
                            id="password"
                            type="password"
                            name="password"
                            value={data.password}
                            className="mt-1 block w-full bg-slate-950 border-slate-800 text-slate-200"
                            autoComplete="current-password"
                            onChange={(e) => setData('password', e.target.value)}
                        />
                        <InputError message={errors.password} className="mt-2" />
                    </div>

                    <div className="flex items-center justify-between text-xs">
                        <label className="flex items-center space-x-2 text-slate-400">
                            <Checkbox
                                name="remember"
                                checked={data.remember}
                                onChange={(e) =>
                                    setData('remember', (e.target.checked || false) as false)
                                }
                            />
                            <span>Remember me</span>
                        </label>

                        {canResetPassword && (
                            <Link
                                href={route('password.request')}
                                className="text-slate-400 hover:text-indigo-400 transition-colors"
                            >
                                Forgot password?
                            </Link>
                        )}
                    </div>

                    <div className="pt-2">
                        <PrimaryButton className="w-full justify-center py-2.5 bg-indigo-600 hover:bg-indigo-500" disabled={processing}>
                            Log in
                        </PrimaryButton>
                    </div>
                </form>

                {/* Don't have an account link */}
                <div className="text-center pt-2 border-t border-slate-800">
                    <p className="text-xs text-slate-400">
                        Don't have an account?{' '}
                        <Link href={route('register')} className="font-bold text-indigo-400 hover:underline">
                            Register now &rarr;
                        </Link>
                    </p>
                </div>
            </div>
        </GuestLayout>
    );
}
