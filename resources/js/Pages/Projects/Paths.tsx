import React, { useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { AlertCircle, ArrowDown, ArrowUp, Check, Edit3, PlayCircle, Plus, Smartphone, Trash2, X } from 'lucide-react';

interface Page {
    id: number;
    title: string;
    url?: string | null;
    capture_preference?: 'video' | 'screenshots';
    pivot: { display_order: number };
}

interface TestPath {
    id: number;
    name: string;
    pages: Page[];
}

interface TestProfile {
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
}

interface ProfileMatchInfo {
    matching_tester_profile_ids: number[];
    has_screen_requirement: boolean;
}

interface Props {
    project: { id: number; name: string };
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    paths: TestPath[];
    pages: Page[];
    profiles: TestProfile[];
    testerProfiles?: TestProfile[];
    profileMatches?: Record<number, ProfileMatchInfo>;
}

const formatProfile = (profile: TestProfile) => {
    const label = profile.name || `${profile.device_type} · ${profile.operating_system}`;
    const browser = profile.browser ? ` · ${profile.browser}` : '';
    const screen =
        profile.screen_width && profile.screen_height
            ? ` (${profile.screen_width}×${profile.screen_height}px)`
            : profile.min_screen_width || profile.max_screen_width
                ? ` (W: ${profile.min_screen_width ?? 'Any'}–${profile.max_screen_width ?? 'Any'}px)`
                : '';
    return `${label}${browser}${screen}`;
};

export default function Paths({
    project,
    userRole,
    paths,
    pages,
    profiles,
    testerProfiles = [],
    profileMatches = {},
}: Props) {
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;
    const startError =
        pageErrors.tester_profile_id ||
        pageErrors.test_profile_id ||
        pageErrors.test_path_id ||
        pageErrors.detected_screen_width ||
        pageErrors.detected_screen_height ||
        pageErrors.page_id ||
        pageErrors.orders ||
        pageErrors.error;

    const [pageSelections, setPageSelections] = useState<Record<number, number | ''>>({});
    const [profileSelections, setProfileSelections] = useState<Record<number, number | ''>>({});
    const [testerProfileSelections, setTesterProfileSelections] = useState<Record<number, number | ''>>({});
    const [editingPathId, setEditingPathId] = useState<number | null>(null);
    const [editingPathName, setEditingPathName] = useState('');
    const { data, setData, post, processing, errors, reset } = useForm({ name: '' });
    const canEdit = userRole === 'ADMIN' || userRole === 'DEVELOPER';
    const liveScreenWidth = typeof window !== 'undefined' ? window.screen.width : null;
    const liveScreenHeight = typeof window !== 'undefined' ? window.screen.height : null;

    const savePathName = (event: React.FormEvent, pathId: number) => {
        event.preventDefault();
        router.put(
            route('projects.paths.update', [project.id, pathId]),
            { name: editingPathName },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setEditingPathId(null);
                    setEditingPathName('');
                },
            },
        );
    };

    const createPath = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('projects.paths.store', project.id), {
            onSuccess: () => reset(),
        });
    };

    const reorderPage = (path: TestPath, index: number, direction: -1 | 1) => {
        const target = index + direction;
        if (target < 0 || target >= path.pages.length) {
            return;
        }

        const reordered = [...path.pages];
        [reordered[index], reordered[target]] = [reordered[target], reordered[index]];
        router.put(
            route('projects.paths.pages.reorder', [project.id, path.id]),
            { orders: reordered.map((page) => ({ id: page.id })) },
            { preserveScroll: true },
        );
    };

    const liveScreenFits = (required: TestProfile): boolean => {
        if (liveScreenWidth === null || liveScreenHeight === null) return true;
        if (required.min_screen_width && liveScreenWidth < required.min_screen_width) return false;
        if (required.max_screen_width && liveScreenWidth > required.max_screen_width) return false;
        if (required.min_screen_height && liveScreenHeight < required.min_screen_height) return false;
        if (required.max_screen_height && liveScreenHeight > required.max_screen_height) return false;
        return true;
    };

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`${project.name} - Test Paths`} />

            <div className="mx-auto max-w-5xl space-y-8">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-extrabold text-white">
                            <PlayCircle className="h-7 w-7 text-indigo-400" />
                            Testing paths
                        </h1>
                        <p className="mt-1 text-sm text-slate-400">
                            Build named journeys by arranging project pages in the order testers should follow.
                        </p>
                    </div>
                    {liveScreenWidth && liveScreenHeight && (
                        <span className="rounded-xl border border-slate-800 bg-slate-900/70 px-3 py-1.5 text-xs text-slate-300">
                            Detected screen: <strong className="font-mono text-indigo-300">{liveScreenWidth}×{liveScreenHeight}px</strong>
                        </span>
                    )}
                </div>

                {startError && (
                    <div className="flex items-center gap-2 rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-200">
                        <AlertCircle className="h-4 w-4 shrink-0" />
                        <span>{startError}</span>
                    </div>
                )}

                {canEdit && (
                    <form onSubmit={createPath} className="flex flex-col gap-3 rounded-2xl border border-slate-800 bg-slate-900/60 p-5 sm:flex-row">
                        <div className="flex-1">
                            <label htmlFor="path-name" className="mb-1 block text-xs font-semibold text-slate-300">Path name</label>
                            <input
                                id="path-name"
                                value={data.name}
                                onChange={(event) => setData('name', event.target.value)}
                                required
                                maxLength={255}
                                placeholder="e.g. New customer checkout"
                                className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-100"
                            />
                            {errors.name && <p className="mt-1 text-xs text-rose-400">{errors.name}</p>}
                        </div>
                        <button type="submit" disabled={processing} className="self-end inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-50">
                            <Plus className="h-4 w-4" />
                            {processing ? 'Creating…' : 'Create path'}
                        </button>
                    </form>
                )}

                {paths.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-700 bg-slate-900/50 p-8 text-center text-sm text-slate-400">
                        No testing paths have been configured yet.
                    </div>
                ) : paths.map((path) => {
                    const assignedPageIds = new Set(path.pages.map((page) => page.id));
                    const availablePages = pages.filter((page) => !assignedPageIds.has(page.id));
                    const selectedProjectProfileId = profileSelections[path.id];
                    const selectedProjectProfile = profiles.find((p) => p.id === Number(selectedProjectProfileId));
                    const matchInfo = selectedProjectProfile ? profileMatches[selectedProjectProfile.id] : undefined;
                    const matchingTesterProfiles = matchInfo
                        ? testerProfiles.filter((tp) => matchInfo.matching_tester_profile_ids.includes(tp.id))
                        : [];
                    const selectedTesterProfileId =
                        userRole === 'ADMIN'
                            ? testerProfileSelections[path.id] ?? ''
                            : testerProfileSelections[path.id] || matchingTesterProfiles[0]?.id || '';
                    const anyProjectProfileMatchesTester = profiles.some(
                        (profile) => (profileMatches[profile.id]?.matching_tester_profile_ids.length ?? 0) > 0,
                    );
                    const screenOk = selectedProjectProfile ? liveScreenFits(selectedProjectProfile) : true;
                    const testerCanStart =
                        userRole === 'ADMIN'
                            ? Boolean(path.pages.length && selectedProjectProfile && (!selectedTesterProfileId || screenOk))
                            : Boolean(path.pages.length && selectedProjectProfile && selectedTesterProfileId && screenOk);

                    return (
                        <section key={path.id} className="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/60 p-5">
                            <div className="flex items-center justify-between gap-4">
                                <div className="min-w-0 flex-1">
                                    {editingPathId === path.id ? (
                                        <div className="space-y-1">
                                            <form onSubmit={(event) => savePathName(event, path.id)} className="flex items-center gap-2">
                                                <input
                                                    type="text"
                                                    required
                                                    maxLength={255}
                                                    value={editingPathName}
                                                    onChange={(event) => setEditingPathName(event.target.value)}
                                                    className="min-w-0 flex-1 rounded-xl border border-slate-700 bg-slate-950 px-3 py-1.5 text-sm text-slate-100"
                                                />
                                                <button type="submit" className="rounded-lg bg-indigo-600 p-1.5 text-white hover:bg-indigo-500" aria-label="Save path name">
                                                    <Check className="h-4 w-4" />
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setEditingPathId(null);
                                                        setEditingPathName('');
                                                    }}
                                                    className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-800 hover:text-white"
                                                    aria-label="Cancel rename"
                                                >
                                                    <X className="h-4 w-4" />
                                                </button>
                                            </form>
                                            {pageErrors.name && <p className="text-xs text-rose-400">{pageErrors.name}</p>}
                                        </div>
                                    ) : (
                                        <>
                                            <h2 className="text-base font-bold text-white">{path.name}</h2>
                                            <p className="text-xs text-slate-400">{path.pages.length} pages in sequence</p>
                                        </>
                                    )}
                                </div>
                                {canEdit && editingPathId !== path.id && (
                                    <div className="flex items-center gap-1">
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setEditingPathId(path.id);
                                                setEditingPathName(path.name);
                                            }}
                                            className="rounded-lg p-2 text-slate-400 hover:bg-slate-800 hover:text-indigo-300"
                                            aria-label={`Rename ${path.name}`}
                                        >
                                            <Edit3 className="h-4 w-4" />
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                if (confirm(`Delete the "${path.name}" path?`)) {
                                                    router.delete(route('projects.paths.destroy', [project.id, path.id]));
                                                }
                                            }}
                                            className="rounded-lg p-2 text-slate-400 hover:bg-rose-500/10 hover:text-rose-300"
                                            aria-label={`Delete ${path.name}`}
                                        >
                                            <Trash2 className="h-4 w-4" />
                                        </button>
                                    </div>
                                )}
                            </div>

                            {path.pages.length > 0 ? (
                                <ol className="space-y-2">
                                    {path.pages.map((page, index) => (
                                        <li key={page.id} className="flex items-center gap-3 rounded-xl border border-slate-800 bg-slate-950/60 p-3">
                                            <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-indigo-500/10 text-xs font-bold text-indigo-300">{index + 1}</span>
                                            <div className="min-w-0 flex-1">
                                                <p className="truncate text-sm font-semibold text-white">{page.title}</p>
                                                <p className="text-xs text-slate-400">{page.capture_preference === 'screenshots' ? 'Screenshots' : 'Video capture'}</p>
                                            </div>
                                            {canEdit && (
                                                <div className="flex items-center">
                                                    <button type="button" onClick={() => reorderPage(path, index, -1)} disabled={index === 0} className="rounded p-1.5 text-slate-400 hover:bg-slate-800 disabled:opacity-30" aria-label="Move page up">
                                                        <ArrowUp className="h-4 w-4" />
                                                    </button>
                                                    <button type="button" onClick={() => reorderPage(path, index, 1)} disabled={index === path.pages.length - 1} className="rounded p-1.5 text-slate-400 hover:bg-slate-800 disabled:opacity-30" aria-label="Move page down">
                                                        <ArrowDown className="h-4 w-4" />
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => router.delete(route('projects.paths.pages.detach', [project.id, path.id, page.id]))}
                                                        className="rounded p-1.5 text-slate-400 hover:bg-rose-500/10 hover:text-rose-300"
                                                        aria-label={`Remove ${page.title} from path`}
                                                    >
                                                        <Trash2 className="h-4 w-4" />
                                                    </button>
                                                </div>
                                            )}
                                        </li>
                                    ))}
                                </ol>
                            ) : (
                                <p className="rounded-xl border border-dashed border-slate-800 p-4 text-center text-xs text-slate-500">Add project pages to define the journey.</p>
                            )}

                            {canEdit && availablePages.length > 0 && (
                                <form
                                    onSubmit={(event) => {
                                        event.preventDefault();
                                        const pageId = pageSelections[path.id];
                                        if (pageId) {
                                            router.post(
                                                route('projects.paths.pages.attach', [project.id, path.id]),
                                                { page_id: pageId },
                                                {
                                                    preserveScroll: true,
                                                    onSuccess: () => setPageSelections((previous) => ({ ...previous, [path.id]: '' })),
                                                },
                                            );
                                        }
                                    }}
                                    className="flex gap-2 border-t border-slate-800 pt-4"
                                >
                                    <select
                                        value={pageSelections[path.id] ?? ''}
                                        onChange={(event) => setPageSelections({ ...pageSelections, [path.id]: Number(event.target.value) || '' })}
                                        required
                                        className="min-w-0 flex-1 rounded-xl border border-slate-800 bg-slate-950 px-3 py-2 text-xs text-slate-200"
                                    >
                                        <option value="">Choose a page to add</option>
                                        {availablePages.map((page) => <option key={page.id} value={page.id}>{page.title}</option>)}
                                    </select>
                                    <button type="submit" className="inline-flex items-center gap-2 rounded-xl bg-slate-800 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-700">
                                        <Plus className="h-4 w-4" />
                                        Add page
                                    </button>
                                </form>
                            )}

                            {(userRole === 'ADMIN' || userRole === 'TESTER') && (
                                <div className="space-y-3 border-t border-slate-800 pt-4">
                                    {profiles.length > 0 ? (
                                        <>
                                            <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                                                <select
                                                    aria-label={`Test profile for ${path.name}`}
                                                    value={selectedProjectProfileId ?? ''}
                                                    onChange={(event) => {
                                                        const nextId = Number(event.target.value) || '';
                                                        setProfileSelections({ ...profileSelections, [path.id]: nextId });
                                                        setTesterProfileSelections({ ...testerProfileSelections, [path.id]: '' });
                                                    }}
                                                    className="min-w-0 flex-1 rounded-xl border border-slate-800 bg-slate-950 px-3 py-2.5 text-xs text-slate-200"
                                                >
                                                    <option value="">Choose a project test profile</option>
                                                    {profiles.map((profile) => {
                                                        const matchesCount = profileMatches[profile.id]?.matching_tester_profile_ids.length ?? 0;
                                                        const disabledForTester = userRole === 'TESTER' && matchesCount === 0;
                                                        return (
                                                            <option key={profile.id} value={profile.id} disabled={disabledForTester}>
                                                                {formatProfile(profile)}
                                                                {userRole === 'TESTER'
                                                                    ? matchesCount > 0
                                                                        ? ' ✓ Matches your device'
                                                                        : ' (No matching device profile)'
                                                                    : ''}
                                                            </option>
                                                        );
                                                    })}
                                                </select>

                                                {matchingTesterProfiles.length > 0 && (
                                                    <select
                                                        aria-label={`Your device profile for ${path.name}`}
                                                        value={selectedTesterProfileId}
                                                        onChange={(event) =>
                                                            setTesterProfileSelections({
                                                                ...testerProfileSelections,
                                                                [path.id]: Number(event.target.value) || '',
                                                            })
                                                        }
                                                        className="min-w-0 flex-1 rounded-xl border border-slate-800 bg-slate-950 px-3 py-2.5 text-xs text-slate-200"
                                                    >
                                                        {userRole === 'ADMIN' && (
                                                            <option value="">Admin preview (no personal device profile)</option>
                                                        )}
                                                        {matchingTesterProfiles.map((tp) => (
                                                            <option key={tp.id} value={tp.id}>
                                                                My Device: {formatProfile(tp)}
                                                            </option>
                                                        ))}
                                                    </select>
                                                )}

                                                <button
                                                    type="button"
                                                    disabled={!testerCanStart}
                                                    onClick={() =>
                                                        router.get(route('projects.paths.workspace', [project.id, path.id]), {
                                                            test_profile_id: selectedProjectProfileId,
                                                            ...(selectedTesterProfileId ? { tester_profile_id: selectedTesterProfileId } : {}),
                                                        })
                                                    }
                                                    className="inline-flex shrink-0 items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-indigo-500 disabled:cursor-not-allowed disabled:opacity-40"
                                                >
                                                    <PlayCircle className="h-4 w-4" />
                                                    Open Testing Path
                                                </button>
                                            </div>

                                            {userRole === 'TESTER' && testerProfiles.length === 0 && (
                                                <p className="text-xs text-amber-300">
                                                    You need a matching personal device profile to test.{' '}
                                                    <Link href={route('test-profiles.index')} className="underline font-semibold">
                                                        Detect & add your device profile →
                                                    </Link>
                                                </p>
                                            )}

                                            {userRole === 'TESTER' && testerProfiles.length > 0 && !anyProjectProfileMatchesTester && (
                                                <p className="text-xs text-amber-300">
                                                    None of your saved device profiles match this project’s required test profiles.{' '}
                                                    <Link href={route('test-profiles.index')} className="underline font-semibold">
                                                        Update or add a matching device profile →
                                                    </Link>
                                                </p>
                                            )}

                                            {selectedProjectProfile && !screenOk && (userRole === 'TESTER' || selectedTesterProfileId !== '') && (
                                                <p className="text-xs text-rose-300">
                                                    Your current browser screen ({liveScreenWidth}×{liveScreenHeight}px) does not match this profile’s screen size requirement. Switch to a matching device before starting.
                                                </p>
                                            )}
                                        </>
                                    ) : (
                                        <div className="flex flex-1 items-center justify-between gap-3 rounded-xl border border-dashed border-slate-700 px-4 py-3 text-xs text-slate-400">
                                            <span>No test profiles are available for this project.</span>
                                            {canEdit && (
                                                <Link
                                                    href={route('projects.test-profiles.index', project.id)}
                                                    className="inline-flex shrink-0 items-center gap-1 font-semibold text-indigo-300 hover:text-indigo-200"
                                                >
                                                    <Smartphone className="h-3.5 w-3.5" />
                                                    Add profile
                                                </Link>
                                            )}
                                        </div>
                                    )}
                                </div>
                            )}
                        </section>
                    );
                })}
            </div>
        </AuthenticatedLayout>
    );
}
