import React, { useState } from 'react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { 
  Users, 
  UserPlus, 
  ShieldCheck, 
  Code2, 
  UserCheck, 
  Mail, 
  Ban,
  Trash2, 
  Clock, 
  X,
  CheckCircle2
} from 'lucide-react';

interface Member {
    id: number;
    user_id: number;
    role: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    status: string;
    joined_at: string;
    user: {
        id: number;
        name: string;
        email: string;
    };
}

interface Invitation {
    id: number;
    email: string;
    role: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    status: string;
    created_at: string;
    invited_by?: { name: string };
}

interface TesterApplication {
    id: number;
    message?: string | null;
    created_at: string;
    user: { id: number; name: string; email: string };
    project_profile: { name?: string | null; device_type: string; operating_system: string; browser?: string | null };
    tester_profile: {
        name?: string | null;
        device_type: string;
        operating_system: string;
        browser?: string | null;
        screen_width?: number | null;
        screen_height?: number | null;
    };
}

interface Props {
    project: any;
    members: Member[];
    invitations: Invitation[];
    applications?: TesterApplication[];
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
}

export default function Members({ project, members, invitations, applications = [], userRole }: Props) {
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;
    const actionError = pageErrors.application || pageErrors.invitation || pageErrors.error || pageErrors.role;
    const [inviteModalOpen, setInviteModalOpen] = useState(false);

    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({
        email: '',
        role: 'TESTER',
    });

    const openInviteModal = () => {
        reset();
        clearErrors();
        setInviteModalOpen(true);
    };

    const closeInviteModal = () => {
        setInviteModalOpen(false);
        clearErrors();
    };

    const submitInvite = (e: React.FormEvent) => {
        e.preventDefault();
        post(route('projects.members.invite', project.slug), {
            onSuccess: () => {
                setInviteModalOpen(false);
                reset();
            }
        });
    };

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`${project.name} - Team Members`} />

            <div className="space-y-8">
                {/* Header */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-extrabold text-white tracking-tight flex items-center gap-2">
                            <Users className="w-7 h-7 text-indigo-400" />
                            <span>Project Team Members</span>
                        </h1>
                        <p className="text-sm text-slate-400 mt-1">
                            Invite testers and developers to collaborate on {project.name}.
                        </p>
                    </div>

                    {userRole === 'ADMIN' && <button
                        onClick={openInviteModal}
                        className="inline-flex items-center space-x-2 bg-gradient-to-r from-indigo-500 to-indigo-600 hover:from-indigo-600 hover:to-indigo-700 text-white font-semibold text-sm px-4 py-2.5 rounded-xl shadow-lg shadow-indigo-500/25 transition-all duration-200 hover:scale-[1.02] active:scale-[0.98]"
                    >
                        <UserPlus className="w-4 h-4" />
                        <span>Invite Team Member</span>
                    </button>}
                </div>

                {actionError && (
                    <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-200">
                        {actionError}
                    </div>
                )}

                {userRole === 'ADMIN' && applications.length > 0 && (
                    <div className="bg-slate-900/60 border border-indigo-500/30 rounded-3xl overflow-hidden shadow-xl space-y-4 p-6">
                        <h2 className="text-base font-bold text-white flex items-center space-x-2">
                            <UserCheck className="w-5 h-5 text-emerald-400" />
                            <span>Pending Tester Applications ({applications.length})</span>
                        </h2>

                        <div className="divide-y divide-slate-800/60">
                            {applications.map((app) => (
                                <div key={app.id} className="py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4 text-xs">
                                    <div className="space-y-1">
                                        <p className="font-bold text-white">
                                            {app.user.name} <span className="font-mono font-normal text-slate-400">({app.user.email})</span>
                                        </p>
                                        <p className="text-slate-300">
                                            Matched Profile: <strong className="text-indigo-300">{app.project_profile.name || `${app.project_profile.device_type} · ${app.project_profile.operating_system}`}</strong>
                                        </p>
                                        <p className="text-slate-400">
                                            Tester Device: {app.tester_profile.device_type} · {app.tester_profile.operating_system}
                                            {app.tester_profile.browser ? ` · ${app.tester_profile.browser}` : ''}
                                            {app.tester_profile.screen_width && app.tester_profile.screen_height
                                                ? ` (${app.tester_profile.screen_width}×${app.tester_profile.screen_height}px)`
                                                : ''}
                                        </p>
                                        {app.message && <p className="text-slate-300 italic">“{app.message}”</p>}
                                    </div>
                                    <div className="flex items-center gap-2 shrink-0">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                router.post(
                                                    route('projects.applications.approve', [project.slug, app.id]),
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                            className="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-emerald-500"
                                        >
                                            <CheckCircle2 className="w-3.5 h-3.5" />
                                            <span>Approve</span>
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                router.post(
                                                    route('projects.applications.reject', [project.slug, app.id]),
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                            className="inline-flex items-center gap-1.5 rounded-xl border border-rose-500/30 bg-rose-500/10 px-3.5 py-2 text-xs font-semibold text-rose-300 hover:bg-rose-500/20"
                                        >
                                            <X className="w-3.5 h-3.5" />
                                            <span>Reject</span>
                                        </button>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                )}

                {/* Members Table */}
                <div className="bg-slate-900/60 border border-slate-800 rounded-3xl overflow-hidden shadow-xl space-y-4 p-6">
                    <h2 className="text-base font-bold text-white flex items-center space-x-2">
                        <span>Active Members ({members.length})</span>
                    </h2>

                    <div className="overflow-x-auto">
                        <table className="w-full text-left text-xs text-slate-300">
                            <thead className="bg-slate-950/80 text-slate-400 uppercase font-semibold text-[11px] border-b border-slate-800">
                                <tr>
                                    <th className="py-3 px-4">Member Name</th>
                                    <th className="py-3 px-4">Email</th>
                                    <th className="py-3 px-4">Project Role</th>
                                    <th className="py-3 px-4">Joined Date</th>
                                    {userRole === 'ADMIN' && <th className="py-3 px-4 text-right">Actions</th>}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-800/60">
                                {members.map((m) => (
                                    <tr key={m.id} className="hover:bg-slate-800/40 transition-colors">
                                        <td className="py-3.5 px-4 font-semibold text-white">
                                            <div className="flex items-center space-x-2">
                                                <div className="w-7 h-7 rounded-full bg-indigo-600/30 border border-indigo-500/40 text-indigo-300 font-bold text-xs flex items-center justify-center">
                                                    {m.user.name.charAt(0).toUpperCase()}
                                                </div>
                                                <span>{m.user.name}</span>
                                            </div>
                                        </td>

                                        <td className="py-3.5 px-4 text-slate-400 font-mono">{m.user.email}</td>

                                        <td className="py-3.5 px-4">
                                            <span className={`inline-flex items-center space-x-1 px-2.5 py-1 rounded-full text-[10px] font-bold tracking-wider uppercase ${
                                                m.role === 'ADMIN' ? 'bg-purple-500/10 text-purple-400 border border-purple-500/20' :
                                                m.role === 'DEVELOPER' ? 'bg-amber-500/10 text-amber-400 border border-amber-500/20' :
                                                'bg-indigo-500/10 text-indigo-400 border border-indigo-500/20'
                                            }`}>
                                                {m.role === 'ADMIN' && <ShieldCheck className="w-3 h-3" />}
                                                {m.role === 'DEVELOPER' && <Code2 className="w-3 h-3" />}
                                                {m.role === 'TESTER' && <UserCheck className="w-3 h-3" />}
                                                <span>{m.role}</span>
                                            </span>
                                        </td>

                                        <td className="py-3.5 px-4 text-slate-500 font-mono">
                                            {new Date(m.joined_at).toLocaleDateString()}
                                        </td>

                                        {userRole === 'ADMIN' && (
                                            <td className="py-3.5 px-4 text-right">
                                                {m.user_id !== project.created_by_id ? (
                                                    <div className="flex items-center justify-end space-x-2">
                                                        <select
                                                            value={m.role}
                                                            onChange={(e) => {
                                                                router.patch(route('projects.members.role', [project.slug, m.id]), {
                                                                    role: e.target.value,
                                                                });
                                                            }}
                                                            className="bg-slate-950 border border-slate-800 text-slate-300 text-xs rounded-lg px-2 py-1"
                                                        >
                                                            <option value="TESTER">TESTER</option>
                                                            <option value="DEVELOPER">DEVELOPER</option>
                                                            <option value="ADMIN">ADMIN</option>
                                                        </select>

                                                        <button
                                                            onClick={() => {
                                                                if (confirm(`Remove ${m.user.name} from project?`)) {
                                                                    router.delete(route('projects.members.destroy', [project.slug, m.id]));
                                                                }
                                                            }}
                                                            className="p-1 text-slate-500 hover:text-rose-400"
                                                        >
                                                            <Trash2 className="w-4 h-4" />
                                                        </button>
                                                    </div>
                                                ) : (
                                                    <span className="text-[10px] text-slate-500 uppercase font-semibold">Owner</span>
                                                )}
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>

                {/* Pending Invitations Table */}
                {invitations.length > 0 && (
                    <div className="bg-slate-900/60 border border-slate-800 rounded-3xl overflow-hidden shadow-xl space-y-4 p-6">
                        <h2 className="text-base font-bold text-white flex items-center space-x-2">
                            <Clock className="w-5 h-5 text-amber-400" />
                            <span>Pending Invitations ({invitations.length})</span>
                        </h2>

                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs text-slate-300">
                                <thead className="bg-slate-950/80 text-slate-400 uppercase font-semibold text-[11px] border-b border-slate-800">
                                    <tr>
                                        <th className="py-3 px-4">Invited Email</th>
                                        <th className="py-3 px-4">Role</th>
                                        <th className="py-3 px-4">Invited By</th>
                                        <th className="py-3 px-4">Sent Date</th>
                                        <th className="py-3 px-4 text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-800/60">
                                    {invitations.map((inv) => (
                                        <tr key={inv.id} className="hover:bg-slate-800/40">
                                            <td className="py-3.5 px-4 font-mono text-white flex items-center space-x-2">
                                                <Mail className="w-4 h-4 text-amber-400" />
                                                <span>{inv.email}</span>
                                            </td>

                                            <td className="py-3.5 px-4 font-semibold text-slate-300">{inv.role}</td>

                                            <td className="py-3.5 px-4 text-slate-400">{inv.invited_by?.name || 'Admin'}</td>

                                            <td className="py-3.5 px-4 text-slate-500 font-mono">
                                                {new Date(inv.created_at).toLocaleDateString()}
                                            </td>
                                            <td className="py-3.5 px-4 text-right">
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        if (confirm(`Revoke the invitation for ${inv.email}?`)) {
                                                            router.delete(
                                                                route('projects.invitations.destroy', [project.slug, inv.id]),
                                                                { preserveScroll: true },
                                                            );
                                                        }
                                                    }}
                                                    aria-label={`Revoke invitation for ${inv.email}`}
                                                    className="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-rose-300 hover:bg-rose-500/10"
                                                >
                                                    <Ban className="h-3.5 w-3.5" />
                                                    Revoke
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                )}
            </div>

            {/* Invite Modal */}
            {userRole === 'ADMIN' && inviteModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm">
                    <div className="bg-slate-900 border border-slate-800 w-full max-w-md rounded-2xl p-6 space-y-4">
                        <div className="flex items-center justify-between pb-3 border-b border-slate-800">
                            <h2 className="text-base font-bold text-white flex items-center space-x-2">
                                <UserPlus className="w-5 h-5 text-indigo-400" />
                                <span>Invite Team Member</span>
                            </h2>
                            <button onClick={closeInviteModal} className="text-slate-400 hover:text-white">
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <form onSubmit={submitInvite} className="space-y-4">
                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Email Address *</label>
                                <input
                                    type="email"
                                    required
                                    placeholder="colleague@example.com"
                                    value={data.email}
                                    onChange={(e) => setData('email', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                />
                                {errors.email && <p className="text-rose-400 text-xs mt-1">{errors.email}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Assign Role *</label>
                                <select
                                    value={data.role}
                                    onChange={(e) => setData('role', e.target.value as any)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                >
                                    <option value="TESTER">Tester (Runs test sessions, records walkthroughs, submits tagged observations)</option>
                                    <option value="DEVELOPER">Developer (Reviews submissions, raises & resolves assigned issues)</option>
                                    <option value="ADMIN">Project Admin (Full management access)</option>
                                </select>
                                {errors.role && <p className="text-rose-400 text-xs mt-1">{errors.role}</p>}
                            </div>

                            <div className="pt-3 border-t border-slate-800 flex justify-end space-x-2">
                                <button
                                    type="button"
                                    onClick={closeInviteModal}
                                    className="px-4 py-2 rounded-xl text-xs font-medium text-slate-400 hover:text-white"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={processing}
                                    className="px-5 py-2 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-500 text-white"
                                >
                                    {processing ? 'Sending...' : 'Send Invitation'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
