import React, { useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { 
  FolderKanban, 
  Users, 
  FileText, 
  PlayCircle, 
  CheckSquare, 
  Code2, 
  Globe, 
  ArrowRight,
  Activity,
  Smartphone,
  Edit3,
  Trash2,
  X
} from 'lucide-react';

interface Stats {
    total_testers: number;
    total_developers: number;
    total_pages: number;
    total_sessions: number;
    total_submissions: number;
    total_issues: number;
    pending_issues: number;
    assigned_issues: number;
    in_progress_issues: number;
    resolved_issues: number;
    reopened_issues: number;
}

interface ActivityItem {
    id: number;
    message: string;
    created_at: string;
    user?: { name: string };
}

interface Props {
    project: any;
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    stats: Stats;
    recentActivities: ActivityItem[];
    allProjects: any[];
}

export default function Show({ project, userRole, stats, recentActivities, allProjects }: Props) {
    const [editModalOpen, setEditModalOpen] = useState(false);
    const editForm = useForm({
        name: project.name ?? '',
        description: project.description ?? '',
        url: project.url ?? '',
        is_open_to_testers: Boolean(project.is_open_to_testers),
        auto_approve_testers: Boolean(project.auto_approve_testers),
    });

    const submitEditProject = (event: React.FormEvent) => {
        event.preventDefault();
        editForm.put(route('projects.update', project.slug), {
            onSuccess: () => setEditModalOpen(false),
        });
    };

    return (
        <AuthenticatedLayout project={project} userRole={userRole} allProjects={allProjects}>
            <Head title={`${project.name} - Dashboard`} />

            <div className="space-y-8">
                {/* Project Header Banner */}
                <div className="relative overflow-hidden rounded-3xl border border-slate-800 bg-gradient-to-r from-slate-900 via-slate-900/90 to-indigo-950/40 p-6 sm:p-8">
                    <div className="flex flex-col justify-between gap-6 md:flex-row md:items-center">
                        <div className="relative z-10 max-w-2xl space-y-2">
                            <div className="flex items-center space-x-3">
                                <span className="rounded-lg border border-indigo-500/20 bg-indigo-500/10 px-2.5 py-1 font-mono text-xs font-semibold text-indigo-400">
                                    {project.project_code}
                                </span>
                                <span className={`rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider ${
                                    userRole === 'ADMIN' ? 'border border-purple-500/30 bg-purple-500/20 text-purple-300' :
                                    userRole === 'DEVELOPER' ? 'border border-amber-500/30 bg-amber-500/20 text-amber-300' :
                                    'border border-indigo-500/30 bg-indigo-500/20 text-indigo-300'
                                }`}>
                                    Your Role: {userRole}
                                </span>
                            </div>

                            <h1 className="text-3xl font-extrabold tracking-tight text-white">{project.name}</h1>

                            <p className="text-xs leading-relaxed text-slate-400 sm:text-sm">
                                {project.description || 'No project description provided.'}
                            </p>

                            {project.url && (
                                <div className="flex items-center space-x-2 pt-2 text-xs text-indigo-400 hover:underline">
                                    <Globe className="h-4 w-4" />
                                    <a href={project.url} target="_blank" rel="noreferrer">{project.url}</a>
                                </div>
                            )}
                        </div>

                        {/* Quick Action buttons */}
                        <div className="relative z-10 flex flex-wrap items-center gap-3">
                        {userRole === 'ADMIN' && (
                            <>
                                <Link
                                    href={route('projects.pages.index', project.slug)}
                                    className="inline-flex items-center space-x-2 bg-slate-800 hover:bg-slate-700 text-white text-xs font-semibold px-4 py-2.5 rounded-xl border border-slate-700 transition-colors"
                                >
                                    <FileText className="w-4 h-4 text-indigo-400" />
                                    <span>Manage Pages</span>
                                </Link>

                                <Link
                                    href={route('projects.members.index', project.slug)}
                                    className="inline-flex items-center space-x-2 bg-slate-800 hover:bg-slate-700 text-white text-xs font-semibold px-4 py-2.5 rounded-xl border border-slate-700 transition-colors"
                                >
                                    <Users className="w-4 h-4 text-purple-400" />
                                    <span>Invite Team</span>
                                </Link>

                                <button
                                    type="button"
                                    onClick={() => {
                                        editForm.clearErrors();
                                        editForm.setData({
                                            name: project.name ?? '',
                                            description: project.description ?? '',
                                            url: project.url ?? '',
                                            is_open_to_testers: Boolean(project.is_open_to_testers),
                                            auto_approve_testers: Boolean(project.auto_approve_testers),
                                        });
                                        setEditModalOpen(true);
                                    }}
                                    className="inline-flex items-center space-x-2 bg-slate-800 hover:bg-slate-700 text-white text-xs font-semibold px-4 py-2.5 rounded-xl border border-slate-700 transition-colors"
                                >
                                    <Edit3 className="w-4 h-4 text-slate-300" />
                                    <span>Edit Project</span>
                                </button>

                                <button
                                    type="button"
                                    onClick={() => {
                                        if (confirm(`Delete "${project.name}" and all its pages, paths, sessions, and issues? This cannot be undone.`)) {
                                            router.delete(route('projects.destroy', project.slug));
                                        }
                                    }}
                                    className="inline-flex items-center space-x-2 bg-rose-500/10 hover:bg-rose-500/20 text-rose-300 text-xs font-semibold px-4 py-2.5 rounded-xl border border-rose-500/30 transition-colors"
                                >
                                    <Trash2 className="w-4 h-4" />
                                    <span>Delete Project</span>
                                </button>
                            </>
                        )}

                        {(userRole === 'TESTER' || userRole === 'ADMIN') && (
                            <Link
                                href={route('projects.paths.index', project.slug)}
                                className="inline-flex items-center space-x-2 bg-gradient-to-r from-indigo-600 to-indigo-500 hover:from-indigo-500 hover:to-indigo-400 text-white text-xs font-semibold px-5 py-2.5 rounded-xl shadow-lg shadow-indigo-500/25 transition-all"
                            >
                                <PlayCircle className="w-4 h-4" />
                                <span>Choose Path & Start Test</span>
                            </Link>
                        )}

                        {(userRole === 'ADMIN' || userRole === 'DEVELOPER') && (
                            <Link
                                href={route('projects.test-profiles.index', project.slug)}
                                className="inline-flex items-center space-x-2 bg-slate-800 hover:bg-slate-700 text-white text-xs font-semibold px-4 py-2.5 rounded-xl border border-slate-700 transition-colors"
                            >
                                <Smartphone className="w-4 h-4 text-purple-400" />
                                <span>Manage Profiles</span>
                            </Link>
                        )}

                        {userRole === 'DEVELOPER' && (
                            <Link
                                href={route('projects.issues.index', project.slug)}
                                className="inline-flex items-center space-x-2 bg-amber-500 hover:bg-amber-400 text-slate-950 text-xs font-bold px-5 py-2.5 rounded-xl shadow-lg shadow-amber-500/20 transition-all"
                            >
                                <Code2 className="w-4 h-4" />
                                <span>View My Assigned Issues</span>
                            </Link>
                        )}

                        <Link
                            href={route('projects.submissions.index', project.slug)}
                            className="inline-flex items-center space-x-2 bg-slate-800 hover:bg-slate-700 text-white text-xs font-semibold px-4 py-2.5 rounded-xl border border-slate-700 transition-colors"
                        >
                            <FileText className="w-4 h-4 text-emerald-400" />
                            <span>{userRole === 'TESTER' ? 'My Submissions' : 'Test Submissions'}</span>
                        </Link>
                        </div>
                    </div>
                </div>

                {/* Stat Grid Cards */}
                <div className="grid grid-cols-2 sm:grid-cols-2 lg:grid-cols-5 gap-4">
                    <div className="bg-slate-900/60 border border-slate-800/80 rounded-2xl p-5 space-y-2">
                        <div className="flex items-center justify-between text-slate-400 text-xs font-medium">
                            <span>Testers / Developers</span>
                            <Users className="w-4 h-4 text-indigo-400" />
                        </div>
                        <div className="text-2xl font-extrabold text-white flex items-baseline space-x-2">
                            <span>{stats.total_testers}</span>
                            <span className="text-xs text-slate-500 font-normal">testers</span>
                            <span className="text-slate-600">/</span>
                            <span>{stats.total_developers}</span>
                            <span className="text-xs text-slate-500 font-normal">devs</span>
                        </div>
                    </div>

                    <div className="bg-slate-900/60 border border-slate-800/80 rounded-2xl p-5 space-y-2">
                        <div className="flex items-center justify-between text-slate-400 text-xs font-medium">
                            <span>Testing Pages</span>
                            <FileText className="w-4 h-4 text-purple-400" />
                        </div>
                        <div className="text-2xl font-extrabold text-white flex items-baseline space-x-2">
                            <span>{stats.total_pages}</span>
                            <span className="text-xs text-slate-500 font-normal">pages configured</span>
                        </div>
                    </div>

                    <div className="bg-slate-900/60 border border-slate-800/80 rounded-2xl p-5 space-y-2">
                        <div className="flex items-center justify-between text-slate-400 text-xs font-medium">
                            <span>Test Sessions</span>
                            <PlayCircle className="w-4 h-4 text-emerald-400" />
                        </div>
                        <div className="text-2xl font-extrabold text-white flex items-baseline space-x-2">
                            <span>{stats.total_sessions}</span>
                            <span className="text-xs text-slate-500 font-normal">sessions executed</span>
                        </div>
                    </div>

                    <div className="bg-slate-900/60 border border-slate-800/80 rounded-2xl p-5 space-y-2">
                        <div className="flex items-center justify-between text-slate-400 text-xs font-medium">
                            <span>Test Submissions</span>
                            <FileText className="w-4 h-4 text-emerald-400" />
                        </div>
                        <div className="text-2xl font-extrabold text-white flex items-baseline space-x-2">
                            <span>{stats.total_submissions}</span>
                            <span className="text-xs text-slate-500 font-normal">submitted</span>
                        </div>
                    </div>

                    {userRole !== 'TESTER' && (
                        <div className="bg-slate-900/60 border border-slate-800/80 rounded-2xl p-5 space-y-2">
                            <div className="flex items-center justify-between text-slate-400 text-xs font-medium">
                                <span>Total Issues</span>
                                <CheckSquare className="w-4 h-4 text-rose-400" />
                            </div>
                            <div className="text-2xl font-extrabold text-white flex items-baseline space-x-2">
                                <span>{stats.total_issues}</span>
                                <span className="text-xs text-slate-500 font-normal">issues reported</span>
                            </div>
                        </div>
                    )}
                </div>

                {/* Issues Breakdown Section (Reviewers & Developers only) */}
                {userRole !== 'TESTER' && (
                <div className="bg-slate-900/60 border border-slate-800/80 rounded-3xl p-6 space-y-6">
                    <div className="flex items-center justify-between">
                        <h2 className="text-base font-bold text-white flex items-center space-x-2">
                            <CheckSquare className="w-5 h-5 text-indigo-400" />
                            <span>Issues Resolution Status</span>
                        </h2>
                        <Link
                            href={route('projects.issues.index', project.slug)}
                            className="text-xs font-semibold text-indigo-400 hover:text-indigo-300 flex items-center space-x-1"
                        >
                            <span>View All Issues</span>
                            <ArrowRight className="w-3.5 h-3.5" />
                        </Link>
                    </div>

                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-5 gap-4">
                        <div className="bg-rose-500/10 border border-rose-500/20 rounded-2xl p-4 text-center">
                            <span className="text-2xl font-extrabold text-rose-400">{stats.pending_issues}</span>
                            <p className="text-[11px] font-semibold text-rose-300 uppercase tracking-wider mt-1">Pending</p>
                        </div>

                        <div className="bg-indigo-500/10 border border-indigo-500/20 rounded-2xl p-4 text-center">
                            <span className="text-2xl font-extrabold text-indigo-400">{stats.assigned_issues}</span>
                            <p className="text-[11px] font-semibold text-indigo-300 uppercase tracking-wider mt-1">Assigned</p>
                        </div>

                        <div className="bg-amber-500/10 border border-amber-500/20 rounded-2xl p-4 text-center">
                            <span className="text-2xl font-extrabold text-amber-400">{stats.in_progress_issues}</span>
                            <p className="text-[11px] font-semibold text-amber-300 uppercase tracking-wider mt-1">In Progress</p>
                        </div>

                        <div className="bg-emerald-500/10 border border-emerald-500/20 rounded-2xl p-4 text-center">
                            <span className="text-2xl font-extrabold text-emerald-400">{stats.resolved_issues}</span>
                            <p className="text-[11px] font-semibold text-emerald-300 uppercase tracking-wider mt-1">Resolved</p>
                        </div>

                        <div className="bg-purple-500/10 border border-purple-500/20 rounded-2xl p-4 text-center col-span-2 sm:col-span-1">
                            <span className="text-2xl font-extrabold text-purple-400">{stats.reopened_issues}</span>
                            <p className="text-[11px] font-semibold text-purple-300 uppercase tracking-wider mt-1">Reopened</p>
                        </div>
                    </div>
                </div>
                )}

                {/* Recent Activity Stream */}
                <div className="bg-slate-900/60 border border-slate-800/80 rounded-3xl p-6 space-y-4">
                    <h2 className="text-base font-bold text-white flex items-center space-x-2">
                        <Activity className="w-5 h-5 text-indigo-400" />
                        <span>Recent Activity Log</span>
                    </h2>

                    {recentActivities.length > 0 ? (
                        <div className="divide-y divide-slate-800/60">
                            {recentActivities.map((act) => (
                                <div key={act.id} className="py-3 flex items-center justify-between text-xs">
                                    <div className="flex items-center space-x-3">
                                        <div className="w-2 h-2 rounded-full bg-indigo-500 shrink-0" />
                                        <span className="text-slate-300">{act.message}</span>
                                    </div>
                                    <span className="text-[11px] text-slate-500 shrink-0 ml-4 font-mono">
                                        {new Date(act.created_at).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}
                                    </span>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <p className="text-xs text-slate-500 py-4 text-center">No recent project activity logged yet.</p>
                    )}
                </div>
            </div>

            {editModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm">
                    <div className="w-full max-w-lg space-y-5 rounded-3xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-slate-800 pb-3">
                            <h2 className="flex items-center gap-2 text-base font-bold text-white">
                                <FolderKanban className="h-5 w-5 text-indigo-400" />
                                <span>Edit Project</span>
                            </h2>
                            <button
                                type="button"
                                onClick={() => setEditModalOpen(false)}
                                className="rounded-lg p-1 text-slate-400 hover:bg-slate-800 hover:text-white"
                            >
                                <X className="h-5 w-5" />
                            </button>
                        </div>

                        <form onSubmit={submitEditProject} className="space-y-4">
                            <div>
                                <label htmlFor="edit-project-name" className="mb-1 block text-xs font-semibold text-slate-300">
                                    Project Name *
                                </label>
                                <input
                                    id="edit-project-name"
                                    type="text"
                                    required
                                    maxLength={255}
                                    value={editForm.data.name}
                                    onChange={(event) => editForm.setData('name', event.target.value)}
                                    className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                />
                                {editForm.errors.name && <p className="mt-1 text-xs text-rose-400">{editForm.errors.name}</p>}
                            </div>

                            <div>
                                <label htmlFor="edit-project-description" className="mb-1 block text-xs font-semibold text-slate-300">
                                    Description
                                </label>
                                <textarea
                                    id="edit-project-description"
                                    rows={3}
                                    value={editForm.data.description}
                                    onChange={(event) => editForm.setData('description', event.target.value)}
                                    className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                />
                                {editForm.errors.description && <p className="mt-1 text-xs text-rose-400">{editForm.errors.description}</p>}
                            </div>

                            <div>
                                <label htmlFor="edit-project-url" className="mb-1 block text-xs font-semibold text-slate-300">
                                    Target Application URL (Optional)
                                </label>
                                <input
                                    id="edit-project-url"
                                    type="url"
                                    placeholder="https://example.com"
                                    value={editForm.data.url}
                                    onChange={(event) => editForm.setData('url', event.target.value)}
                                    className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                />
                                {editForm.errors.url && <p className="mt-1 text-xs text-rose-400">{editForm.errors.url}</p>}
                            </div>

                            <div className="space-y-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3.5">
                                <label className="flex items-start gap-2.5 text-xs text-slate-300 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={editForm.data.is_open_to_testers}
                                        onChange={(event) =>
                                            editForm.setData((prev) => ({
                                                ...prev,
                                                is_open_to_testers: event.target.checked,
                                                auto_approve_testers: event.target.checked ? prev.auto_approve_testers : false,
                                            }))
                                        }
                                        className="mt-0.5 rounded border-slate-700 bg-slate-900 text-indigo-500"
                                    />
                                    <span>
                                        <strong className="block text-white">Open to crowd testers in marketplace</strong>
                                        Allow matching testers to discover and apply to test this project.
                                    </span>
                                </label>
                                {editForm.data.is_open_to_testers && (
                                    <label className="flex items-start gap-2.5 pl-6 text-xs text-slate-300 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={editForm.data.auto_approve_testers}
                                            onChange={(event) => editForm.setData('auto_approve_testers', event.target.checked)}
                                            className="mt-0.5 rounded border-slate-700 bg-slate-900 text-indigo-500"
                                        />
                                        <span>
                                            <strong className="block text-white">Auto-approve matching applicants</strong>
                                            Automatically approve testers when organization member seats are available.
                                        </span>
                                    </label>
                                )}
                            </div>

                            <div className="flex justify-end gap-2 border-t border-slate-800 pt-3">
                                <button
                                    type="button"
                                    onClick={() => setEditModalOpen(false)}
                                    className="rounded-xl px-4 py-2 text-xs font-medium text-slate-400 hover:text-white"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={editForm.processing}
                                    className="rounded-xl bg-indigo-600 px-5 py-2 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                                >
                                    {editForm.processing ? 'Saving…' : 'Save Changes'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
