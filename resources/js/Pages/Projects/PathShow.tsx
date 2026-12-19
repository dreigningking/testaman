import React, { useMemo, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import {
    AlertCircle,
    ArrowDown,
    ArrowLeft,
    ArrowUp,
    Check,
    CheckCircle2,
    Edit3,
    FileText,
    Globe,
    Laptop,
    Maximize2,
    Monitor,
    PlayCircle,
    Plus,
    Smartphone,
    Tablet,
    Trash2,
    X,
} from 'lucide-react';

interface PageItem {
    id: number;
    title: string;
    url?: string | null;
    capture_preference?: 'video' | 'screenshots';
    pivot?: { display_order: number };
}

interface TestPathDetail {
    id: number;
    slug: string;
    name: string;
    pages: PageItem[];
}

interface TestProfile {
    id: number;
    name?: string | null;
    device_type: string;
    operating_system: string;
    browser?: string | null;
    language?: string | null;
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

interface ProfileTestStat {
    tests_count: number;
    pages_tested_count: number;
}

interface Props {
    project: { id: number; slug: string; name: string };
    path: TestPathDetail;
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    pages: PageItem[];
    profiles: TestProfile[];
    testerProfiles?: TestProfile[];
    profileMatches?: Record<number, ProfileMatchInfo>;
    profileTestStats?: Record<number, ProfileTestStat>;
}

const formatProfileSummary = (profile: TestProfile): string => {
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

const formatScreenBounds = (profile: TestProfile): string | null => {
    if (profile.screen_width && profile.screen_height) {
        return `${profile.screen_width}×${profile.screen_height}px`;
    }
    const parts: string[] = [];
    if (profile.min_screen_width || profile.max_screen_width) {
        parts.push(`W: ${profile.min_screen_width ?? 'Any'}–${profile.max_screen_width ?? 'Any'}px`);
    }
    if (profile.min_screen_height || profile.max_screen_height) {
        parts.push(`H: ${profile.min_screen_height ?? 'Any'}–${profile.max_screen_height ?? 'Any'}px`);
    }
    return parts.length > 0 ? parts.join(' · ') : null;
};

const getDeviceIcon = (device: string) => {
    const d = device.toLowerCase();
    if (d.includes('phone') || d.includes('mobile')) {
        return <Smartphone className="h-4 w-4 text-indigo-400" />;
    }
    if (d.includes('tablet') || d.includes('ipad')) {
        return <Tablet className="h-4 w-4 text-purple-400" />;
    }
    if (d.includes('desktop')) {
        return <Monitor className="h-4 w-4 text-emerald-400" />;
    }
    return <Laptop className="h-4 w-4 text-indigo-400" />;
};

export default function PathShow({
    project,
    path,
    userRole,
    pages,
    profiles,
    testerProfiles = [],
    profileMatches = {},
    profileTestStats = {},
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

    const canEdit = userRole === 'ADMIN' || userRole === 'DEVELOPER';
    const canRunTests = userRole === 'ADMIN' || userRole === 'TESTER';

    const [editingName, setEditingName] = useState(false);
    const [pathNameDraft, setPathNameDraft] = useState(path.name);
    const [pagePickerOpen, setPagePickerOpen] = useState(false);
    const [pagePickerSearch, setPagePickerSearch] = useState('');
    const [selectedPageIds, setSelectedPageIds] = useState<number[]>([]);

    const defaultProfileId = useMemo<number | ''>(() => {
        if (!canRunTests || profiles.length === 0) {
            return '';
        }
        if (userRole === 'TESTER') {
            const firstMatch = profiles.find(
                (profile) => (profileMatches[profile.id]?.matching_tester_profile_ids.length ?? 0) > 0,
            );
            return firstMatch ? firstMatch.id : '';
        }
        return profiles[0]?.id ?? '';
    }, [canRunTests, profiles, profileMatches, userRole]);

    const [selectedProfileId, setSelectedProfileId] = useState<number | ''>(defaultProfileId);
    const [selectedTesterProfileId, setSelectedTesterProfileId] = useState<number | ''>('');

    const liveScreenWidth = typeof window !== 'undefined' ? window.screen.width : null;
    const liveScreenHeight = typeof window !== 'undefined' ? window.screen.height : null;

    const liveScreenFits = (required: TestProfile): boolean => {
        if (liveScreenWidth === null || liveScreenHeight === null) {
            return true;
        }
        if (required.min_screen_width && liveScreenWidth < required.min_screen_width) {
            return false;
        }
        if (required.max_screen_width && liveScreenWidth > required.max_screen_width) {
            return false;
        }
        if (required.min_screen_height && liveScreenHeight < required.min_screen_height) {
            return false;
        }
        if (required.max_screen_height && liveScreenHeight > required.max_screen_height) {
            return false;
        }
        return true;
    };

    const assignedPageIds = useMemo(() => new Set(path.pages.map((p) => p.id)), [path.pages]);
    const availablePages = useMemo(
        () => pages.filter((p) => !assignedPageIds.has(p.id)),
        [pages, assignedPageIds],
    );

    const selectedProjectProfile = profiles.find((p) => p.id === Number(selectedProfileId));
    const selectedMatchInfo = selectedProjectProfile ? profileMatches[selectedProjectProfile.id] : undefined;
    const matchingTesterProfiles = selectedMatchInfo
        ? testerProfiles.filter((tp) => selectedMatchInfo.matching_tester_profile_ids.includes(tp.id))
        : [];
    const effectiveTesterProfileId =
        userRole === 'ADMIN'
            ? selectedTesterProfileId
            : selectedTesterProfileId && matchingTesterProfiles.some((tp) => tp.id === Number(selectedTesterProfileId))
                ? selectedTesterProfileId
                : matchingTesterProfiles[0]?.id ?? '';

    const anyProjectProfileMatchesTester = profiles.some(
        (profile) => (profileMatches[profile.id]?.matching_tester_profile_ids.length ?? 0) > 0,
    );

    const screenOk = selectedProjectProfile ? liveScreenFits(selectedProjectProfile) : true;
    const canBeginTest =
        canRunTests &&
        path.pages.length > 0 &&
        Boolean(selectedProjectProfile) &&
        (userRole === 'ADMIN'
            ? !effectiveTesterProfileId || screenOk
            : Boolean(effectiveTesterProfileId) && screenOk);

    const savePathName = (event: React.FormEvent) => {
        event.preventDefault();
        router.put(
            route('projects.paths.update', [project.slug, path.slug]),
            { name: pathNameDraft },
            {
                preserveScroll: true,
                onSuccess: () => setEditingName(false),
            },
        );
    };

    const reorderPage = (index: number, direction: -1 | 1) => {
        const target = index + direction;
        if (target < 0 || target >= path.pages.length) {
            return;
        }
        const reordered = [...path.pages];
        [reordered[index], reordered[target]] = [reordered[target], reordered[index]];
        router.put(
            route('projects.paths.pages.reorder', [project.slug, path.slug]),
            { orders: reordered.map((page) => ({ id: page.id })) },
            { preserveScroll: true },
        );
    };

    const beginTest = () => {
        if (!selectedProjectProfile || !canBeginTest) {
            return;
        }
        router.get(route('projects.paths.workspace', [project.slug, path.slug]), {
            test_profile_id: selectedProjectProfile.id,
            ...(effectiveTesterProfileId ? { tester_profile_id: effectiveTesterProfileId } : {}),
        });
    };

    const totalUserTestsOnPath = Object.values(profileTestStats).reduce(
        (sum, stat) => sum + (stat?.tests_count ?? 0),
        0,
    );

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`${path.name} - ${project.name}`} />

            <div className="mx-auto max-w-5xl space-y-8">
                {/* Header & Breadcrumb */}
                <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0 flex-1 space-y-2">
                        <Link
                            href={route('projects.paths.index', project.slug)}
                            className="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-400 hover:text-indigo-300"
                        >
                            <ArrowLeft className="h-3.5 w-3.5" />
                            <span>Back to Testing Paths</span>
                        </Link>

                        {editingName ? (
                            <div className="max-w-lg space-y-1">
                                <form onSubmit={savePathName} className="flex items-center gap-2">
                                    <input
                                        type="text"
                                        required
                                        maxLength={255}
                                        value={pathNameDraft}
                                        onChange={(event) => setPathNameDraft(event.target.value)}
                                        className="min-w-0 flex-1 rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2 text-base font-bold text-white"
                                    />
                                    <button
                                        type="submit"
                                        className="rounded-xl bg-indigo-600 p-2 text-white hover:bg-indigo-500"
                                        aria-label="Save path name"
                                    >
                                        <Check className="h-4 w-4" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setEditingName(false);
                                            setPathNameDraft(path.name);
                                        }}
                                        className="rounded-xl p-2 text-slate-400 hover:bg-slate-800 hover:text-white"
                                        aria-label="Cancel rename"
                                    >
                                        <X className="h-4 w-4" />
                                    </button>
                                </form>
                                {pageErrors.name && <p className="text-xs text-rose-400">{pageErrors.name}</p>}
                            </div>
                        ) : (
                            <div className="flex flex-wrap items-center gap-3">
                                <h1 className="flex items-center gap-2 text-2xl font-extrabold text-white">
                                    <PlayCircle className="h-7 w-7 shrink-0 text-indigo-400" />
                                    <span className="truncate">{path.name}</span>
                                </h1>
                                {canEdit && (
                                    <div className="flex items-center gap-1">
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setPathNameDraft(path.name);
                                                setEditingName(true);
                                            }}
                                            className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-800 hover:text-indigo-300"
                                            aria-label={`Rename ${path.name}`}
                                        >
                                            <Edit3 className="h-4 w-4" />
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                if (confirm(`Delete the "${path.name}" path?`)) {
                                                    router.delete(
                                                        route('projects.paths.destroy', [project.slug, path.slug]),
                                                    );
                                                }
                                            }}
                                            className="rounded-lg p-1.5 text-slate-400 hover:bg-rose-500/10 hover:text-rose-300"
                                            aria-label={`Delete ${path.name}`}
                                        >
                                            <Trash2 className="h-4 w-4" />
                                        </button>
                                    </div>
                                )}
                            </div>
                        )}

                        <div className="flex flex-wrap items-center gap-2 text-xs text-slate-400">
                            <span>
                                {path.pages.length} {path.pages.length === 1 ? 'page' : 'pages'} in sequence
                            </span>
                            <span>·</span>
                            <span>
                                {totalUserTestsOnPath} {totalUserTestsOnPath === 1 ? 'test' : 'tests'} completed by you
                            </span>
                        </div>
                    </div>

                    {liveScreenWidth && liveScreenHeight && (
                        <span className="self-start rounded-xl border border-slate-800 bg-slate-900/70 px-3 py-1.5 text-xs text-slate-300">
                            Detected screen:{' '}
                            <strong className="font-mono text-indigo-300">
                                {liveScreenWidth}×{liveScreenHeight}px
                            </strong>
                        </span>
                    )}
                </div>

                {startError && (
                    <div className="flex items-center gap-2 rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-200">
                        <AlertCircle className="h-4 w-4 shrink-0" />
                        <span>{startError}</span>
                    </div>
                )}

                {/* Section 1: Pages in This Path */}
                <section className="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/60 p-6">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 className="flex items-center gap-2 text-base font-bold text-white">
                                <FileText className="h-5 w-5 text-indigo-400" />
                                <span>Pages in this path ({path.pages.length})</span>
                            </h2>
                            <p className="mt-0.5 text-xs text-slate-400">
                                Testers walk through these pages in order during a test.
                            </p>
                        </div>

                        {canEdit && availablePages.length > 0 && !pagePickerOpen && (
                            <button
                                type="button"
                                onClick={() => {
                                    setPagePickerOpen(true);
                                    setPagePickerSearch('');
                                }}
                                className="inline-flex items-center gap-2 rounded-xl border border-slate-700 bg-slate-800/80 px-3.5 py-2 text-xs font-semibold text-slate-200 hover:bg-slate-700"
                            >
                                <Plus className="h-4 w-4 text-indigo-400" />
                                <span>Add Pages ({availablePages.length} available)</span>
                            </button>
                        )}
                    </div>

                    {path.pages.length > 0 ? (
                        <ol className="space-y-2">
                            {path.pages.map((page, index) => (
                                <li
                                    key={page.id}
                                    className="flex items-center gap-3 rounded-xl border border-slate-800 bg-slate-950/60 p-3"
                                >
                                    <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-indigo-500/10 text-xs font-bold text-indigo-300">
                                        {index + 1}
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <p className="truncate text-sm font-semibold text-white">{page.title}</p>
                                            {page.url && (
                                                <a
                                                    href={page.url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1 text-[11px] text-indigo-400 hover:underline"
                                                >
                                                    <Globe className="h-3 w-3" />
                                                    <span className="max-w-[220px] truncate">{page.url}</span>
                                                </a>
                                            )}
                                        </div>
                                        <p className="text-xs text-slate-400">
                                            {page.capture_preference === 'screenshots' ? 'Screenshots' : 'Video capture'}
                                        </p>
                                    </div>
                                    {canEdit && (
                                        <div className="flex items-center">
                                            <button
                                                type="button"
                                                onClick={() => reorderPage(index, -1)}
                                                disabled={index === 0}
                                                className="rounded p-1.5 text-slate-400 hover:bg-slate-800 disabled:opacity-30"
                                                aria-label="Move page up"
                                            >
                                                <ArrowUp className="h-4 w-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => reorderPage(index, 1)}
                                                disabled={index === path.pages.length - 1}
                                                className="rounded p-1.5 text-slate-400 hover:bg-slate-800 disabled:opacity-30"
                                                aria-label="Move page down"
                                            >
                                                <ArrowDown className="h-4 w-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.delete(
                                                        route('projects.paths.pages.detach', [
                                                            project.slug,
                                                            path.slug,
                                                            page.id,
                                                        ]),
                                                    )
                                                }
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
                        <p className="rounded-xl border border-dashed border-slate-800 p-6 text-center text-xs text-slate-400">
                            No pages have been added to this testing path yet.
                        </p>
                    )}

                    {canEdit && pagePickerOpen && availablePages.length > 0 && (
                        <div className="space-y-3 rounded-2xl border border-slate-800 bg-slate-950/70 p-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="text-xs font-bold text-white">
                                    Select pages to add to “{path.name}”
                                </span>
                                <div className="flex items-center gap-3 text-xs">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setSelectedPageIds(
                                                selectedPageIds.length === availablePages.length
                                                    ? []
                                                    : availablePages.map((p) => p.id),
                                            )
                                        }
                                        className="font-semibold text-indigo-400 hover:text-indigo-300"
                                    >
                                        {selectedPageIds.length === availablePages.length
                                            ? 'Clear All'
                                            : `Select All (${availablePages.length})`}
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setPagePickerOpen(false);
                                            setPagePickerSearch('');
                                        }}
                                        className="text-slate-400 hover:text-white"
                                    >
                                        <X className="h-4 w-4" />
                                    </button>
                                </div>
                            </div>

                            {availablePages.length > 5 && (
                                <input
                                    type="text"
                                    placeholder="Filter available pages..."
                                    value={pagePickerSearch}
                                    onChange={(event) => setPagePickerSearch(event.target.value)}
                                    className="w-full rounded-xl border border-slate-800 bg-slate-900 px-3 py-1.5 text-xs text-slate-200"
                                />
                            )}

                            <div className="grid max-h-48 gap-1.5 overflow-y-auto pr-1 sm:grid-cols-2">
                                {availablePages
                                    .filter(
                                        (page) =>
                                            !pagePickerSearch.trim() ||
                                            page.title.toLowerCase().includes(pagePickerSearch.trim().toLowerCase()),
                                    )
                                    .map((page) => {
                                        const isChecked = selectedPageIds.includes(page.id);
                                        return (
                                            <label
                                                key={page.id}
                                                className={`flex cursor-pointer items-center gap-2 rounded-xl border px-3 py-2 text-xs transition ${
                                                    isChecked
                                                        ? 'border-indigo-500/40 bg-indigo-500/10 text-white'
                                                        : 'border-slate-800 bg-slate-900/60 text-slate-300 hover:border-slate-700'
                                                }`}
                                            >
                                                <input
                                                    type="checkbox"
                                                    checked={isChecked}
                                                    onChange={() =>
                                                        setSelectedPageIds((prev) =>
                                                            isChecked
                                                                ? prev.filter((id) => id !== page.id)
                                                                : [...prev, page.id],
                                                        )
                                                    }
                                                    className="rounded border-slate-700 bg-slate-900 text-indigo-600"
                                                />
                                                <span className="truncate">{page.title}</span>
                                            </label>
                                        );
                                    })}
                            </div>

                            <div className="flex justify-end gap-2">
                                <button
                                    type="button"
                                    onClick={() => {
                                        setPagePickerOpen(false);
                                        setPagePickerSearch('');
                                    }}
                                    className="rounded-xl px-3 py-1.5 text-xs text-slate-400 hover:text-white"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="button"
                                    disabled={selectedPageIds.length === 0}
                                    onClick={() => {
                                        if (selectedPageIds.length === 0) {
                                            return;
                                        }
                                        router.post(
                                            route('projects.paths.pages.attach', [project.slug, path.slug]),
                                            { page_ids: selectedPageIds },
                                            {
                                                preserveScroll: true,
                                                onSuccess: () => {
                                                    setSelectedPageIds([]);
                                                    setPagePickerOpen(false);
                                                    setPagePickerSearch('');
                                                },
                                            },
                                        );
                                    }}
                                    className="inline-flex items-center gap-1.5 rounded-xl bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-40"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    <span>Add Selected ({selectedPageIds.length})</span>
                                </button>
                            </div>
                        </div>
                    )}
                </section>

                {/* Section 2: Required Test Profiles & Begin Test */}
                <section className="space-y-5 rounded-2xl border border-slate-800 bg-slate-900/60 p-6">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 className="flex items-center gap-2 text-base font-bold text-white">
                                <Smartphone className="h-5 w-5 text-purple-400" />
                                <span>Required Test Profiles ({profiles.length})</span>
                            </h2>
                            <p className="mt-0.5 text-xs text-slate-400">
                                {canRunTests
                                    ? 'Select a required test profile below to begin testing this path.'
                                    : 'Test profiles required for this project and your completed tests per profile.'}
                            </p>
                        </div>

                        {canEdit && (
                            <Link
                                href={route('projects.test-profiles.index', project.slug)}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-slate-700 bg-slate-800/80 px-3 py-1.5 text-xs font-semibold text-slate-200 hover:bg-slate-700"
                            >
                                <Smartphone className="h-3.5 w-3.5 text-purple-400" />
                                <span>Manage Profiles</span>
                            </Link>
                        )}
                    </div>

                    {profiles.length === 0 ? (
                        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-dashed border-slate-700 px-4 py-5 text-xs text-slate-400">
                            <span>No required test profiles have been configured for this project yet.</span>
                            {canEdit && (
                                <Link
                                    href={route('projects.test-profiles.index', project.slug)}
                                    className="inline-flex items-center gap-1.5 font-semibold text-indigo-300 hover:text-indigo-200"
                                >
                                    <Plus className="h-3.5 w-3.5" />
                                    <span>Add test profile</span>
                                </Link>
                            )}
                        </div>
                    ) : (
                        <>
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                                {profiles.map((profile) => {
                                    const matchCount = profileMatches[profile.id]?.matching_tester_profile_ids.length ?? 0;
                                    const stat = profileTestStats[profile.id] ?? {
                                        tests_count: 0,
                                        pages_tested_count: 0,
                                    };
                                    const disabledForTester = userRole === 'TESTER' && matchCount === 0;
                                    const isSelected = Number(selectedProfileId) === profile.id;
                                    const screenLabel = formatScreenBounds(profile);

                                    return (
                                        <button
                                            key={profile.id}
                                            type="button"
                                            disabled={!canRunTests || disabledForTester}
                                            onClick={() => {
                                                setSelectedProfileId(profile.id);
                                                setSelectedTesterProfileId('');
                                            }}
                                            className={`flex flex-col justify-between gap-3 rounded-2xl border p-4 text-left transition ${
                                                isSelected
                                                    ? 'border-indigo-500 bg-indigo-500/10 ring-1 ring-indigo-500/40'
                                                    : disabledForTester
                                                        ? 'cursor-not-allowed border-slate-800/70 bg-slate-950/30 opacity-60'
                                                        : canRunTests
                                                            ? 'border-slate-800 bg-slate-950/60 hover:border-slate-700'
                                                            : 'border-slate-800 bg-slate-950/60'
                                            }`}
                                        >
                                            <div className="space-y-2.5">
                                                <div className="flex items-start justify-between gap-2">
                                                    <div className="flex items-center gap-2.5 min-w-0">
                                                        <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-slate-800 bg-slate-900">
                                                            {getDeviceIcon(profile.device_type)}
                                                        </div>
                                                        <div className="min-w-0">
                                                            <p className="truncate text-sm font-bold text-white">
                                                                {profile.name ||
                                                                    `${profile.device_type} · ${profile.operating_system}`}
                                                            </p>
                                                            <p className="truncate text-xs text-slate-400">
                                                                {profile.device_type} · {profile.operating_system}
                                                                {profile.browser ? ` · ${profile.browser}` : ''}
                                                                {profile.language ? ` · ${profile.language}` : ''}
                                                            </p>
                                                        </div>
                                                    </div>

                                                    {isSelected && (
                                                        <span className="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-indigo-500 text-white">
                                                            <Check className="h-3 w-3" />
                                                        </span>
                                                    )}
                                                </div>

                                                {screenLabel && (
                                                    <div className="inline-flex items-center gap-1.5 rounded-lg border border-slate-800 bg-slate-900/70 px-2.5 py-1 text-[11px] text-slate-300">
                                                        <Maximize2 className="h-3 w-3 text-indigo-400" />
                                                        <span>Screen: {screenLabel}</span>
                                                    </div>
                                                )}
                                            </div>

                                            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-800/80 pt-3 text-xs">
                                                <span
                                                    className={`inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 font-semibold ${
                                                        stat.tests_count > 0
                                                            ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300'
                                                            : 'border-slate-800 bg-slate-900 text-slate-400'
                                                    }`}
                                                >
                                                    <CheckCircle2 className="h-3.5 w-3.5" />
                                                    <span>
                                                        {stat.tests_count}{' '}
                                                        {stat.tests_count === 1 ? 'test' : 'tests'} done
                                                        {stat.tests_count > 0 && path.pages.length > 0
                                                            ? ` · ${stat.pages_tested_count}/${path.pages.length} pages`
                                                            : ''}
                                                    </span>
                                                </span>

                                                {userRole === 'TESTER' && (
                                                    <span
                                                        className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ${
                                                            matchCount > 0
                                                                ? 'border border-emerald-500/30 bg-emerald-500/10 text-emerald-300'
                                                                : 'border border-amber-500/30 bg-amber-500/10 text-amber-300'
                                                        }`}
                                                    >
                                                        {matchCount > 0 ? 'Matches your device' : 'No matching device'}
                                                    </span>
                                                )}
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>

                            {/* Begin Test Bar */}
                            {canRunTests && (
                                <div className="space-y-3 rounded-2xl border border-slate-800 bg-slate-950/70 p-4">
                                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                        <div className="min-w-0 flex-1 space-y-1">
                                            <p className="text-xs font-semibold text-slate-300">
                                                {selectedProjectProfile
                                                    ? `Selected profile: ${formatProfileSummary(selectedProjectProfile)}`
                                                    : 'Select a required test profile above to begin testing.'}
                                            </p>
                                            {matchingTesterProfiles.length > 0 && (
                                                <div className="pt-1">
                                                    <select
                                                        aria-label={`Your device profile for ${path.name}`}
                                                        value={effectiveTesterProfileId}
                                                        onChange={(event) =>
                                                            setSelectedTesterProfileId(Number(event.target.value) || '')
                                                        }
                                                        className="w-full max-w-md rounded-xl border border-slate-800 bg-slate-900 px-3 py-2 text-xs text-slate-200"
                                                    >
                                                        {userRole === 'ADMIN' && (
                                                            <option value="">
                                                                Admin preview (no personal device profile)
                                                            </option>
                                                        )}
                                                        {matchingTesterProfiles.map((tp) => (
                                                            <option key={tp.id} value={tp.id}>
                                                                My Device: {formatProfileSummary(tp)}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>
                                            )}
                                        </div>

                                        <button
                                            type="button"
                                            disabled={!canBeginTest}
                                            onClick={beginTest}
                                            className="inline-flex shrink-0 items-center justify-center gap-2 rounded-xl bg-indigo-600 px-5 py-2.5 text-xs font-bold text-white shadow-lg shadow-indigo-500/20 hover:bg-indigo-500 disabled:cursor-not-allowed disabled:opacity-40"
                                        >
                                            <PlayCircle className="h-4 w-4" />
                                            <span>Begin Test</span>
                                        </button>
                                    </div>

                                    {path.pages.length === 0 && (
                                        <p className="text-xs text-amber-300">
                                            Add at least one page to this path before starting a test.
                                        </p>
                                    )}

                                    {userRole === 'TESTER' && testerProfiles.length === 0 && (
                                        <p className="text-xs text-amber-300">
                                            You need a matching personal device profile to test.{' '}
                                            <Link href={route('test-profiles.index')} className="font-semibold underline">
                                                Detect & add your device profile →
                                            </Link>
                                        </p>
                                    )}

                                    {userRole === 'TESTER' &&
                                        testerProfiles.length > 0 &&
                                        !anyProjectProfileMatchesTester && (
                                            <p className="text-xs text-amber-300">
                                                None of your saved device profiles match this project’s required test
                                                profiles.{' '}
                                                <Link
                                                    href={route('test-profiles.index')}
                                                    className="font-semibold underline"
                                                >
                                                    Update or add a matching device profile →
                                                </Link>
                                            </p>
                                        )}

                                    {selectedProjectProfile &&
                                        !screenOk &&
                                        (userRole === 'TESTER' || effectiveTesterProfileId !== '') && (
                                            <p className="text-xs text-rose-300">
                                                Your current browser screen ({liveScreenWidth}×{liveScreenHeight}px)
                                                does not match this profile’s screen size requirement. Switch to a
                                                matching device before starting.
                                            </p>
                                        )}
                                </div>
                            )}
                        </>
                    )}
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
