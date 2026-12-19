import React, { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import {
    Building2,
    CheckCircle2,
    Clock,
    Compass,
    PlayCircle,
    Send,
    Smartphone,
    Sparkles,
    XCircle,
} from 'lucide-react';

interface ProfileSummary {
    id: number;
    name?: string | null;
    device_type: string;
    operating_system: string;
    browser?: string | null;
    screen_width?: number | null;
    screen_height?: number | null;
    min_screen_width?: number | null;
    max_screen_width?: number | null;
    min_screen_height?: number | null;
    max_screen_height?: number | null;
    language: string;
}

interface ProfileMatch {
    project_profile: ProfileSummary;
    matching_tester_profiles: ProfileSummary[];
}

interface MarketplaceProject {
    id: number;
    slug: string;
    name: string;
    description?: string | null;
    url?: string | null;
    auto_approve_testers: boolean;
    test_paths_count: number;
    pages_count: number;
    organization: {
        id: number;
        name: string;
        logo?: string | null;
    };
    has_pending_application: boolean;
    matches: ProfileMatch[];
}

interface Application {
    id: number;
    status: 'PENDING' | 'APPROVED' | 'REJECTED' | 'WITHDRAWN';
    message?: string | null;
    created_at: string;
    project: {
        id: number;
        slug: string;
        name: string;
        organization?: { name: string } | null;
    };
    project_profile: ProfileSummary;
    tester_profile: ProfileSummary;
    has_project_access?: boolean;
}

interface Props {
    projects: MarketplaceProject[];
    testerProfiles: ProfileSummary[];
    applications: Application[];
}

const formatProfileLabel = (profile: ProfileSummary) => {
    const base = profile.name || `${profile.device_type} · ${profile.operating_system}`;
    const browser = profile.browser ? ` · ${profile.browser}` : '';
    const screen =
        profile.screen_width && profile.screen_height
            ? ` (${profile.screen_width}×${profile.screen_height})`
            : profile.min_screen_width
                ? ` (≥${profile.min_screen_width}px)`
                : '';
    return `${base}${browser}${screen}`;
};

export default function Index({ projects, testerProfiles, applications }: Props) {
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;
    const actionError =
        pageErrors.application ||
        pageErrors.tester_profile_id ||
        pageErrors.test_profile_id ||
        pageErrors.message;

    const [selectedMatch, setSelectedMatch] = useState<Record<number, { projectProfileId: number; testerProfileId: number }>>({});
    const [messages, setMessages] = useState<Record<number, string>>({});
    const [submittingProjectId, setSubmittingProjectId] = useState<number | null>(null);

    const getSelection = (project: MarketplaceProject) => {
        const existing = selectedMatch[project.id];
        if (existing) {
            const matchedGroup = project.matches.find((m) => m.project_profile.id === existing.projectProfileId);
            if (
                matchedGroup &&
                matchedGroup.matching_tester_profiles.some((tp) => tp.id === existing.testerProfileId)
            ) {
                return existing;
            }
        }
        const firstMatch = project.matches[0];
        return {
            projectProfileId: firstMatch.project_profile.id,
            testerProfileId: firstMatch.matching_tester_profiles[0].id,
        };
    };

    const submitApplication = (event: React.FormEvent, project: MarketplaceProject) => {
        event.preventDefault();
        const selection = getSelection(project);
        setSubmittingProjectId(project.id);
        router.post(
            route('marketplace.apply', project.slug),
            {
                test_profile_id: selection.projectProfileId,
                tester_profile_id: selection.testerProfileId,
                message: messages[project.id] ?? '',
            },
            {
                preserveScroll: true,
                onSuccess: () => setMessages((prev) => ({ ...prev, [project.id]: '' })),
                onFinish: () => setSubmittingProjectId(null),
            },
        );
    };

    return (
        <AuthenticatedLayout>
            <Head title="Find Projects to Test" />

            <div className="mx-auto max-w-5xl space-y-8">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-extrabold text-white">
                            <Compass className="h-7 w-7 text-emerald-400" />
                            <span>Find Projects to Test</span>
                        </h1>
                        <p className="mt-1 text-sm text-slate-400">
                            Projects open to crowd testers that strictly match your device profiles and have open organization seats.
                        </p>
                    </div>
                    <Link
                        href={route('test-profiles.index')}
                        className="inline-flex items-center gap-2 rounded-xl border border-slate-700 bg-slate-800 px-4 py-2.5 text-xs font-semibold text-slate-200 hover:bg-slate-700"
                    >
                        <Smartphone className="h-4 w-4 text-indigo-400" />
                        <span>Manage My Device Profiles ({testerProfiles.length})</span>
                    </Link>
                </div>

                {actionError && (
                    <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-200">
                        {actionError}
                    </div>
                )}

                {testerProfiles.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-700 bg-slate-900/50 p-10 text-center space-y-4">
                        <Smartphone className="mx-auto h-10 w-10 text-indigo-400" />
                        <h2 className="text-lg font-bold text-white">Add your device profile first</h2>
                        <p className="mx-auto max-w-md text-sm text-slate-400">
                            Only projects whose required device, OS, browser, and screen size match your profile will appear here.
                        </p>
                        <Link
                            href={route('test-profiles.index')}
                            className="inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-5 py-2.5 text-xs font-semibold text-white hover:bg-indigo-500"
                        >
                            <Sparkles className="h-4 w-4" />
                            <span>Detect & Add My Device Profile</span>
                        </Link>
                    </div>
                ) : projects.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-700 bg-slate-900/50 p-10 text-center space-y-3">
                        <Compass className="mx-auto h-10 w-10 text-slate-600" />
                        <h2 className="text-base font-bold text-white">No matching open projects right now</h2>
                        <p className="mx-auto max-w-md text-xs text-slate-400">
                            Add additional browsers or devices to your profiles to qualify for more projects, or check back later.
                        </p>
                    </div>
                ) : (
                    <div className="space-y-5">
                        {projects.map((project) => {
                            const selection = getSelection(project);
                            const currentMatch =
                                project.matches.find((m) => m.project_profile.id === selection.projectProfileId) ??
                                project.matches[0];

                            return (
                                <article
                                    key={project.id}
                                    className="rounded-2xl border border-slate-800 bg-slate-900/70 p-6 space-y-5 shadow-xl"
                                >
                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                        <div className="space-y-1.5">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className="inline-flex items-center gap-1.5 rounded-lg border border-slate-800 bg-slate-950 px-2.5 py-1 text-[11px] font-semibold text-slate-300">
                                                    <Building2 className="h-3.5 w-3.5 text-indigo-400" />
                                                    {project.organization.name}
                                                </span>
                                                <span
                                                    className={`rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider ${
                                                        project.auto_approve_testers
                                                            ? 'border border-emerald-500/30 bg-emerald-500/10 text-emerald-300'
                                                            : 'border border-indigo-500/30 bg-indigo-500/10 text-indigo-300'
                                                    }`}
                                                >
                                                    {project.auto_approve_testers ? 'Instant Auto-Approval' : 'PM Approval Required'}
                                                </span>
                                            </div>
                                            <h2 className="text-lg font-extrabold text-white">{project.name}</h2>
                                            {project.description && (
                                                <p className="text-xs leading-relaxed text-slate-400">{project.description}</p>
                                            )}
                                        </div>

                                        <div className="flex shrink-0 items-center gap-3 text-xs text-slate-400">
                                            <span>{project.test_paths_count} paths</span>
                                            <span>·</span>
                                            <span>{project.pages_count} pages</span>
                                        </div>
                                    </div>

                                    {project.has_pending_application ? (
                                        <div className="flex items-center gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-xs font-semibold text-amber-200">
                                            <Clock className="h-4 w-4" />
                                            <span>Application pending review by the project team.</span>
                                        </div>
                                    ) : (
                                        <form
                                            onSubmit={(event) => submitApplication(event, project)}
                                            className="space-y-3 border-t border-slate-800 pt-4"
                                        >
                                            <div className="grid gap-3 sm:grid-cols-2">
                                                <div>
                                                    <label className="mb-1 block text-[11px] font-semibold text-slate-400">
                                                        Matching Project Profile
                                                    </label>
                                                    <select
                                                        value={currentMatch.project_profile.id}
                                                        onChange={(event) => {
                                                            const nextProjId = Number(event.target.value);
                                                            const nextMatch = project.matches.find(
                                                                (m) => m.project_profile.id === nextProjId,
                                                            );
                                                            if (nextMatch) {
                                                                setSelectedMatch((prev) => ({
                                                                    ...prev,
                                                                    [project.id]: {
                                                                        projectProfileId: nextProjId,
                                                                        testerProfileId: nextMatch.matching_tester_profiles[0].id,
                                                                    },
                                                                }));
                                                            }
                                                        }}
                                                        className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-200"
                                                    >
                                                        {project.matches.map((match) => (
                                                            <option key={match.project_profile.id} value={match.project_profile.id}>
                                                                {formatProfileLabel(match.project_profile)}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>

                                                <div>
                                                    <label className="mb-1 block text-[11px] font-semibold text-slate-400">
                                                        Your Matching Device Profile
                                                    </label>
                                                    <select
                                                        value={selection.testerProfileId}
                                                        onChange={(event) =>
                                                            setSelectedMatch((prev) => ({
                                                                ...prev,
                                                                [project.id]: {
                                                                    ...selection,
                                                                    testerProfileId: Number(event.target.value),
                                                                },
                                                            }))
                                                        }
                                                        className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-200"
                                                    >
                                                        {currentMatch.matching_tester_profiles.map((personal) => (
                                                            <option key={personal.id} value={personal.id}>
                                                                {formatProfileLabel(personal)}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>
                                            </div>

                                            <div className="flex flex-col gap-3 sm:flex-row">
                                                <input
                                                    type="text"
                                                    maxLength={1000}
                                                    placeholder="Optional note to the project manager..."
                                                    value={messages[project.id] ?? ''}
                                                    onChange={(event) =>
                                                        setMessages((prev) => ({ ...prev, [project.id]: event.target.value }))
                                                    }
                                                    className="min-w-0 flex-1 rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2 text-xs text-slate-200"
                                                />
                                                <button
                                                    type="submit"
                                                    disabled={submittingProjectId === project.id}
                                                    className="inline-flex shrink-0 items-center justify-center gap-2 rounded-xl bg-indigo-600 px-5 py-2 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                                                >
                                                    <Send className="h-3.5 w-3.5" />
                                                    <span>
                                                        {submittingProjectId === project.id
                                                            ? 'Submitting…'
                                                            : project.auto_approve_testers
                                                                ? 'Join & Start Testing'
                                                                : 'Apply to Test'}
                                                    </span>
                                                </button>
                                            </div>
                                        </form>
                                    )}
                                </article>
                            );
                        })}
                    </div>
                )}

                {applications.length > 0 && (
                    <section className="overflow-hidden rounded-2xl border border-slate-800 bg-slate-900/60">
                        <h2 className="border-b border-slate-800 px-5 py-4 text-sm font-bold text-white">
                            My Applications ({applications.length})
                        </h2>
                        <div className="divide-y divide-slate-800">
                            {applications.map((app) => (
                                <div key={app.id} className="flex flex-wrap items-center justify-between gap-3 px-5 py-4 text-xs">
                                    <div className="space-y-1">
                                        <p className="font-bold text-white">
                                            {app.project.name}{' '}
                                            {app.project.organization && (
                                                <span className="font-normal text-slate-400">· {app.project.organization.name}</span>
                                            )}
                                        </p>
                                        <p className="text-slate-400">
                                            Device: {formatProfileLabel(app.tester_profile)}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <span
                                            className={`inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[10px] font-bold uppercase ${
                                                app.status === 'APPROVED'
                                                    ? 'bg-emerald-500/10 text-emerald-300 border border-emerald-500/30'
                                                    : app.status === 'REJECTED'
                                                        ? 'bg-rose-500/10 text-rose-300 border border-rose-500/30'
                                                        : app.status === 'PENDING'
                                                            ? 'bg-amber-500/10 text-amber-300 border border-amber-500/30'
                                                            : 'bg-slate-800 text-slate-400'
                                            }`}
                                        >
                                            {app.status === 'APPROVED' && <CheckCircle2 className="h-3 w-3" />}
                                            {app.status === 'REJECTED' && <XCircle className="h-3 w-3" />}
                                            {app.status}
                                        </span>
                                        {app.status === 'PENDING' && (
                                            <button
                                                type="button"
                                                onClick={() => router.post(route('marketplace.withdraw', app.id), {}, { preserveScroll: true })}
                                                className="text-xs font-semibold text-rose-400 hover:text-rose-300"
                                            >
                                                Withdraw
                                            </button>
                                        )}
                                        {app.status === 'APPROVED' && app.has_project_access !== false && (
                                            <Link
                                                href={route('projects.paths.index', app.project.slug)}
                                                className="inline-flex items-center gap-1 font-semibold text-indigo-400 hover:text-indigo-300"
                                            >
                                                <PlayCircle className="h-3.5 w-3.5" />
                                                <span>Open Paths</span>
                                            </Link>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
