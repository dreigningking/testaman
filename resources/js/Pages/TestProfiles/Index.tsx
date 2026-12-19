import React, { useEffect, useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import {
    Smartphone,
    Laptop,
    Monitor,
    Tablet,
    Plus,
    PlayCircle,
    Edit3,
    Trash2,
    Clock,
    X,
    Globe,
    Coins,
    Sparkles,
    KeyRound,
    Maximize2,
    Compass,
} from 'lucide-react';

interface CustomParam {
    key: string;
    value: string;
}

interface TestCredentials {
    email?: string;
    password?: string;
    notes?: string;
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
    language: string;
    currency: string;
    custom_parameters?: CustomParam[] | null;
    test_credentials?: TestCredentials | null;
    additional_information?: string | null;
    last_session?: {
        id: number;
        project_name: string;
        current_page_title: string;
        status: string;
        updated_at: string;
    };
}

interface Props {
    profiles: TestProfile[];
    project?: { id: number; slug: string; name: string };
    userRole?: 'ADMIN' | 'TESTER' | 'DEVELOPER';
}

const detectCurrentDevice = () => {
    const ua = navigator.userAgent;
    const width = window.screen.width;
    const height = window.screen.height;

    let operatingSystem = 'Windows';
    if (/Android/i.test(ua)) operatingSystem = 'Android';
    else if (/iPad/i.test(ua)) operatingSystem = 'iPadOS';
    else if (/iPhone|iPod/i.test(ua)) operatingSystem = 'iOS';
    else if (/CrOS/i.test(ua)) operatingSystem = 'ChromeOS';
    else if (/Mac OS X|Macintosh/i.test(ua)) operatingSystem = 'macOS';
    else if (/Linux/i.test(ua)) operatingSystem = 'Linux';

    let deviceType = 'Laptop';
    if (/iPhone|iPod|Android.*Mobile/i.test(ua) || width < 640) deviceType = 'Mobile Phone';
    else if (/iPad|Android(?!.*Mobile)|Tablet/i.test(ua)) deviceType = 'Tablet';
    else if (width >= 1920) deviceType = 'Desktop';

    let browser = 'Chrome';
    if (/OPR\/|Opera/i.test(ua)) browser = 'Opera';
    else if (/Edg\//i.test(ua)) browser = 'Microsoft Edge';
    else if (/Firefox\//i.test(ua)) browser = 'Firefox';
    else if (/Safari\//i.test(ua) && !/Chrome\//i.test(ua)) browser = 'Safari';

    const langCode = (navigator.language || 'en').toLowerCase();
    let language = 'English';
    if (langCode.startsWith('fr')) language = 'French';
    else if (langCode.startsWith('es')) language = 'Spanish';
    else if (langCode.startsWith('de')) language = 'German';
    else if (langCode.startsWith('pt')) language = 'Portuguese';

    return {
        device_type: deviceType,
        operating_system: operatingSystem,
        browser,
        screen_width: width,
        screen_height: height,
        language,
    };
};

const formatScreenBounds = (profile: TestProfile): string | null => {
    if (profile.screen_width && profile.screen_height) {
        return `${profile.screen_width} × ${profile.screen_height}px`;
    }

    const parts: string[] = [];
    if (profile.min_screen_width || profile.max_screen_width) {
        if (profile.min_screen_width && profile.max_screen_width) {
            parts.push(`W: ${profile.min_screen_width}–${profile.max_screen_width}px`);
        } else if (profile.min_screen_width) {
            parts.push(`W ≥ ${profile.min_screen_width}px`);
        } else if (profile.max_screen_width) {
            parts.push(`W ≤ ${profile.max_screen_width}px`);
        }
    }
    if (profile.min_screen_height || profile.max_screen_height) {
        if (profile.min_screen_height && profile.max_screen_height) {
            parts.push(`H: ${profile.min_screen_height}–${profile.max_screen_height}px`);
        } else if (profile.min_screen_height) {
            parts.push(`H ≥ ${profile.min_screen_height}px`);
        } else if (profile.max_screen_height) {
            parts.push(`H ≤ ${profile.max_screen_height}px`);
        }
    }

    return parts.length > 0 ? parts.join(' · ') : null;
};

export default function Index({ profiles, project, userRole }: Props) {
    const isProjectScope = Boolean(project);
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;
    const [createModalOpen, setCreateModalOpen] = useState(false);
    const [editingProfile, setEditingProfile] = useState<TestProfile | null>(null);
    const canManageProfiles = !isProjectScope || userRole === 'ADMIN' || userRole === 'DEVELOPER';

    const buildDefaults = (projectScope: boolean) => ({
        name: '',
        device_type: projectScope ? 'Any' : 'Laptop',
        operating_system: projectScope ? 'Any' : 'Windows',
        browser: projectScope ? 'Any' : 'Chrome',
        screen_width: '' as number | '',
        screen_height: '' as number | '',
        min_screen_width: '' as number | '',
        max_screen_width: '' as number | '',
        min_screen_height: '' as number | '',
        max_screen_height: '' as number | '',
        language: projectScope ? 'Any' : 'English',
        currency: 'USD',
        custom_parameters: [] as CustomParam[],
        test_credentials: {
            email: '',
            password: '',
            notes: '',
        },
        additional_information: '',
    });

    const { data, setData, setDefaults, post, put, processing, errors, reset, clearErrors } = useForm(
        buildDefaults(isProjectScope),
    );
    const allErrors = errors as Record<string, string | undefined>;

    useEffect(() => {
        const nextDefaults = buildDefaults(isProjectScope);
        setDefaults(nextDefaults);
        setData(nextDefaults);
        clearErrors();
        setCreateModalOpen(false);
        setEditingProfile(null);
    }, [project?.id ?? 'personal']);

    const closeModal = () => {
        setCreateModalOpen(false);
        setEditingProfile(null);
        clearErrors();
    };

    const openCreateModal = () => {
        const nextDefaults = buildDefaults(isProjectScope);
        setDefaults(nextDefaults);
        setData(nextDefaults);
        clearErrors();
        setEditingProfile(null);
        setCreateModalOpen(true);
    };

    const applyScreenPreset = (preset: string) => {
        if (preset === 'any') {
            setData((prev) => ({ ...prev, min_screen_width: '', max_screen_width: '', min_screen_height: '', max_screen_height: '' }));
        } else if (preset === 'mobile') {
            setData((prev) => ({ ...prev, min_screen_width: 320, max_screen_width: 640, min_screen_height: '', max_screen_height: '' }));
        } else if (preset === 'tablet') {
            setData((prev) => ({ ...prev, min_screen_width: 641, max_screen_width: 1024, min_screen_height: '', max_screen_height: '' }));
        } else if (preset === 'laptop') {
            setData((prev) => ({ ...prev, min_screen_width: 1280, max_screen_width: '', min_screen_height: 720, max_screen_height: '' }));
        } else if (preset === 'fhd') {
            setData((prev) => ({ ...prev, min_screen_width: 1920, max_screen_width: '', min_screen_height: 1080, max_screen_height: '' }));
        }
    };

    const handleDetectDevice = () => {
        const detected = detectCurrentDevice();
        setData((prev) => ({
            ...prev,
            name: prev.name || `${detected.operating_system} ${detected.browser} (${detected.screen_width}×${detected.screen_height})`,
            ...detected,
        }));
    };

    const submitCreate = (e: React.FormEvent) => {
        e.preventDefault();
        post(project ? route('projects.test-profiles.store', project.slug) : route('test-profiles.store'), {
            onSuccess: () => {
                setCreateModalOpen(false);
                reset();
            },
        });
    };

    const submitEdit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingProfile) return;
        put(
            project
                ? route('projects.test-profiles.update', [project.slug, editingProfile.id])
                : route('test-profiles.update', editingProfile.id),
            {
                onSuccess: () => {
                    setEditingProfile(null);
                    reset();
                },
            },
        );
    };

    const openEditModal = (profile: TestProfile) => {
        clearErrors();
        setEditingProfile(profile);
        setData({
            name: profile.name || '',
            device_type: profile.device_type,
            operating_system: profile.operating_system,
            browser: profile.browser || (isProjectScope ? 'Any' : ''),
            screen_width: profile.screen_width ?? '',
            screen_height: profile.screen_height ?? '',
            min_screen_width: profile.min_screen_width ?? '',
            max_screen_width: profile.max_screen_width ?? '',
            min_screen_height: profile.min_screen_height ?? '',
            max_screen_height: profile.max_screen_height ?? '',
            language: profile.language,
            currency: profile.currency,
            custom_parameters: profile.custom_parameters ?? [],
            test_credentials: {
                email: profile.test_credentials?.email ?? '',
                password: profile.test_credentials?.password ?? '',
                notes: profile.test_credentials?.notes ?? '',
            },
            additional_information: profile.additional_information || '',
        });
    };

    const getDeviceIcon = (device: string) => {
        const d = device.toLowerCase();
        if (d.includes('phone') || d.includes('mobile')) return <Smartphone className="w-5 h-5 text-indigo-400" />;
        if (d.includes('tablet') || d.includes('ipad')) return <Tablet className="w-5 h-5 text-purple-400" />;
        if (d.includes('desktop')) return <Monitor className="w-5 h-5 text-emerald-400" />;
        return <Laptop className="w-5 h-5 text-indigo-400" />;
    };

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={project ? `${project.name} - Required Test Profiles` : 'My Device Profiles'} />

            <div className="space-y-8">
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-extrabold text-white tracking-tight flex items-center gap-2">
                            <Smartphone className="w-7 h-7 text-indigo-400" />
                            <span>{project ? `${project.name} Required Test Profiles` : 'My Device Profiles'}</span>
                        </h1>
                        <p className="text-sm text-slate-400 mt-1">
                            {project
                                ? 'Define exact hardware, OS, browser, screen size, and test credentials required for testers. Select "Any" when an attribute does not matter.'
                                : 'Register the devices, operating systems, browsers, and screen sizes you own so Testaman can match you to open testing projects.'}
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-3">
                        {!isProjectScope && (
                            <Link
                                href={route('marketplace.index')}
                                className="inline-flex items-center space-x-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-2.5 text-sm font-semibold text-emerald-300 hover:bg-emerald-500/20"
                            >
                                <Compass className="w-4 h-4" />
                                <span>Find Matching Projects</span>
                            </Link>
                        )}
                        {canManageProfiles && (
                            <button
                                type="button"
                                onClick={openCreateModal}
                                className="inline-flex items-center space-x-2 bg-gradient-to-r from-indigo-600 to-indigo-500 hover:from-indigo-500 hover:to-indigo-400 text-white font-semibold text-sm px-4 py-2.5 rounded-xl shadow-lg shadow-indigo-500/25 transition-all"
                            >
                                <Plus className="w-4 h-4" />
                                <span>{project ? 'Add Required Profile' : 'Add Device Profile'}</span>
                            </button>
                        )}
                    </div>
                </div>

                {pageErrors.profile && (
                    <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-200">
                        {pageErrors.profile}
                    </div>
                )}

                {profiles.length > 0 ? (
                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                        {profiles.map((profile) => {
                            const screenLabel = formatScreenBounds(profile);

                            return (
                                <div
                                    key={profile.id}
                                    className="bg-slate-900/60 border border-slate-800/80 hover:border-indigo-500/40 rounded-2xl p-6 transition-all duration-200 shadow-xl flex flex-col justify-between"
                                >
                                    <div className="space-y-4">
                                        <div className="flex items-start justify-between gap-2 border-b border-slate-800/60 pb-3">
                                            <div className="flex items-center space-x-3 min-w-0">
                                                <div className="w-10 h-10 shrink-0 rounded-xl bg-slate-950/80 border border-slate-800 flex items-center justify-center">
                                                    {getDeviceIcon(profile.device_type)}
                                                </div>
                                                <div className="min-w-0">
                                                    <h3 className="text-sm font-bold text-white truncate">
                                                        {profile.name || `${profile.device_type} · ${profile.operating_system}`}
                                                    </h3>
                                                    <p className="text-xs text-slate-400 truncate">
                                                        {profile.device_type} · {profile.operating_system}
                                                        {profile.browser ? ` · ${profile.browser}` : ''}
                                                    </p>
                                                </div>
                                            </div>

                                            {canManageProfiles && (
                                                <div className="flex items-center space-x-1 shrink-0">
                                                    <button
                                                        type="button"
                                                        onClick={() => openEditModal(profile)}
                                                        className="p-1.5 rounded-lg text-slate-400 hover:text-indigo-400 hover:bg-slate-800"
                                                    >
                                                        <Edit3 className="w-4 h-4" />
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            if (confirm('Delete this test profile?')) {
                                                                router.delete(
                                                                    project
                                                                        ? route('projects.test-profiles.destroy', [project.slug, profile.id])
                                                                        : route('test-profiles.destroy', profile.id),
                                                                    { preserveScroll: true },
                                                                );
                                                            }
                                                        }}
                                                        className="p-1.5 rounded-lg text-slate-400 hover:text-rose-400 hover:bg-slate-800"
                                                    >
                                                        <Trash2 className="w-4 h-4" />
                                                    </button>
                                                </div>
                                            )}
                                        </div>

                                        <div className="grid grid-cols-2 gap-2 text-xs">
                                            <div className="bg-slate-950/50 p-2.5 rounded-xl border border-slate-800/60 flex items-center space-x-2">
                                                <Globe className="w-3.5 h-3.5 text-slate-500 shrink-0" />
                                                <span className="text-slate-300 font-medium truncate">{profile.language}</span>
                                            </div>
                                            <div className="bg-slate-950/50 p-2.5 rounded-xl border border-slate-800/60 flex items-center space-x-2">
                                                <Coins className="w-3.5 h-3.5 text-slate-500 shrink-0" />
                                                <span className="text-slate-300 font-medium truncate">{profile.currency}</span>
                                            </div>
                                        </div>

                                        {screenLabel && (
                                            <div className="bg-slate-950/50 p-2.5 rounded-xl border border-slate-800/60 flex items-center space-x-2 text-xs">
                                                <Maximize2 className="w-3.5 h-3.5 text-indigo-400 shrink-0" />
                                                <span className="text-slate-300 font-medium">Screen: {screenLabel}</span>
                                            </div>
                                        )}

                                        {profile.custom_parameters && profile.custom_parameters.length > 0 && (
                                            <div className="flex flex-wrap gap-1.5">
                                                {profile.custom_parameters.map((param, idx) => (
                                                    <span
                                                        key={`${param.key}-${idx}`}
                                                        className="rounded-lg border border-slate-800 bg-slate-950/60 px-2 py-1 text-[11px] text-slate-300"
                                                    >
                                                        <strong className="text-indigo-300">{param.key}:</strong> {param.value}
                                                    </span>
                                                ))}
                                            </div>
                                        )}

                                        {isProjectScope && profile.test_credentials && (
                                            <div className="rounded-xl border border-amber-500/20 bg-amber-500/5 p-3 text-xs space-y-1">
                                                <div className="flex items-center gap-1.5 font-semibold text-amber-300">
                                                    <KeyRound className="w-3.5 h-3.5" />
                                                    <span>Test Account Credentials</span>
                                                </div>
                                                {profile.test_credentials.email && (
                                                    <p className="text-slate-300 font-mono text-[11px] truncate">
                                                        Email: {profile.test_credentials.email}
                                                    </p>
                                                )}
                                                {profile.test_credentials.password && (
                                                    <p className="text-slate-400 font-mono text-[11px]">
                                                        Password: ••••••••
                                                    </p>
                                                )}
                                            </div>
                                        )}

                                        {profile.additional_information && (
                                            <p className="text-xs text-slate-400 bg-slate-950/40 p-2.5 rounded-xl border border-slate-800/40 line-clamp-2">
                                                {profile.additional_information}
                                            </p>
                                        )}

                                        {profile.last_session && (
                                            <div className="bg-indigo-500/10 border border-indigo-500/20 rounded-xl p-3 text-xs space-y-1">
                                                <div className="flex items-center justify-between text-indigo-300 font-semibold">
                                                    <span className="truncate">{profile.last_session.project_name}</span>
                                                    <span className="text-[10px] uppercase text-indigo-400 font-mono">{profile.last_session.status}</span>
                                                </div>
                                                <p className="text-slate-400 text-[11px] flex items-center space-x-1">
                                                    <Clock className="w-3 h-3 text-slate-500" />
                                                    <span>{profile.last_session.current_page_title} · {profile.last_session.updated_at}</span>
                                                </p>
                                            </div>
                                        )}
                                    </div>

                                    <div className="mt-6 pt-4 border-t border-slate-800/60">
                                        {profile.last_session && profile.last_session.status === 'IN_PROGRESS' ? (
                                            <Link
                                                href={route('test-sessions.runner', profile.last_session.id)}
                                                className="w-full inline-flex items-center justify-center space-x-2 bg-gradient-to-r from-indigo-600 to-indigo-500 hover:from-indigo-500 hover:to-indigo-400 text-white font-semibold text-xs py-2.5 rounded-xl shadow-lg shadow-indigo-500/25 transition-all"
                                            >
                                                <PlayCircle className="w-4 h-4" />
                                                <span>Continue Test Session</span>
                                            </Link>
                                        ) : (
                                            <Link
                                                href={project ? route('projects.paths.index', project.slug) : route('marketplace.index')}
                                                className="w-full inline-flex items-center justify-center space-x-2 bg-slate-800 hover:bg-slate-700 text-slate-200 font-semibold text-xs py-2.5 rounded-xl border border-slate-700 transition-colors"
                                            >
                                                <PlayCircle className="w-4 h-4 text-indigo-400" />
                                                <span>{project ? 'Choose a Testing Path' : 'Find Matching Projects'}</span>
                                            </Link>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                ) : (
                    <div className="bg-slate-900/40 border border-slate-800 rounded-2xl p-12 text-center max-w-lg mx-auto space-y-4">
                        <Smartphone className="w-10 h-10 text-slate-600 mx-auto" />
                        <h3 className="text-base font-bold text-white">
                            {project ? 'No Required Profiles Defined' : 'No Device Profiles Registered'}
                        </h3>
                        <p className="text-xs text-slate-400">
                            {project
                                ? 'Add at least one test profile so testers can match their devices and start testing.'
                                : 'Add your device, OS, browser, and screen size to discover matching projects in the marketplace.'}
                        </p>
                        {canManageProfiles && (
                            <button
                                type="button"
                                onClick={openCreateModal}
                                className="inline-flex items-center space-x-2 bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-semibold px-4 py-2.5 rounded-xl"
                            >
                                <Plus className="w-4 h-4" />
                                <span>{project ? 'Create First Profile' : 'Add My First Device'}</span>
                            </button>
                        )}
                    </div>
                )}
            </div>

            {canManageProfiles && (createModalOpen || editingProfile) && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm overflow-y-auto">
                    <div className="bg-slate-900 border border-slate-800 w-full max-w-xl rounded-2xl p-6 space-y-4 my-auto max-h-[90vh] flex flex-col">
                        <div className="flex items-center justify-between pb-3 border-b border-slate-800 shrink-0">
                            <h2 className="text-base font-bold text-white flex items-center space-x-2">
                                <Smartphone className="w-5 h-5 text-indigo-400" />
                                <span>
                                    {editingProfile
                                        ? project ? 'Edit Required Profile' : 'Edit Device Profile'
                                        : project ? 'Create Required Profile' : 'Add Device Profile'}
                                </span>
                            </h2>
                            <button
                                type="button"
                                onClick={() => {
                                    setCreateModalOpen(false);
                                    setEditingProfile(null);
                                }}
                                className="text-slate-400 hover:text-white"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <form onSubmit={editingProfile ? submitEdit : submitCreate} className="space-y-4 overflow-y-auto pr-1 flex-1">
                            {!isProjectScope && (
                                <button
                                    type="button"
                                    onClick={handleDetectDevice}
                                    className="w-full inline-flex items-center justify-center gap-2 rounded-xl border border-indigo-500/30 bg-indigo-500/10 px-4 py-2.5 text-xs font-semibold text-indigo-300 hover:bg-indigo-500/20"
                                >
                                    <Sparkles className="w-4 h-4" />
                                    <span>Detect My Current Device & Screen Size Automatically</span>
                                </button>
                            )}

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Profile Name</label>
                                <input
                                    type="text"
                                    placeholder={isProjectScope ? 'e.g. Windows Chrome Buyer' : 'e.g. My Work Laptop'}
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                />
                                {errors.name && <p className="mt-1 text-xs text-rose-400">{errors.name}</p>}
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">Device Type *</label>
                                    <select
                                        value={data.device_type}
                                        onChange={(e) => setData('device_type', e.target.value)}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-slate-200"
                                    >
                                        {isProjectScope && <option value="Any">Any Device</option>}
                                        <option value="Laptop">Laptop</option>
                                        <option value="Desktop">Desktop</option>
                                        <option value="Mobile Phone">Mobile Phone</option>
                                        <option value="Tablet">Tablet</option>
                                        <option value="Other">Other</option>
                                    </select>
                                    {errors.device_type && <p className="mt-1 text-xs text-rose-400">{errors.device_type}</p>}
                                </div>

                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">Operating System *</label>
                                    <select
                                        value={data.operating_system}
                                        onChange={(e) => setData('operating_system', e.target.value)}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-slate-200"
                                    >
                                        {isProjectScope && <option value="Any">Any OS</option>}
                                        <option value="Windows">Windows</option>
                                        <option value="macOS">macOS</option>
                                        <option value="ChromeOS">ChromeOS</option>
                                        <option value="Linux">Linux</option>
                                        <option value="Android">Android</option>
                                        <option value="iOS">iOS</option>
                                        <option value="iPadOS">iPadOS</option>
                                        <option value="Other">Other</option>
                                    </select>
                                    {errors.operating_system && <p className="mt-1 text-xs text-rose-400">{errors.operating_system}</p>}
                                </div>

                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">Browser</label>
                                    <select
                                        value={data.browser}
                                        onChange={(e) => setData('browser', e.target.value)}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3 py-2 text-sm text-slate-200"
                                    >
                                        {isProjectScope && <option value="Any">Any Browser</option>}
                                        <option value="Chrome">Chrome</option>
                                        <option value="Safari">Safari</option>
                                        <option value="Firefox">Firefox</option>
                                        <option value="Microsoft Edge">Microsoft Edge</option>
                                        <option value="Opera">Opera</option>
                                        {!isProjectScope && <option value="">N/A (Mobile App)</option>}
                                    </select>
                                    {errors.browser && <p className="mt-1 text-xs text-rose-400">{errors.browser}</p>}
                                </div>
                            </div>

                            {isProjectScope ? (
                                <div className="space-y-3 rounded-xl border border-slate-800 bg-slate-950/60 p-3.5">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="text-xs font-semibold text-slate-200">Screen Size Requirement (px, optional)</span>
                                        <div className="flex flex-wrap gap-1">
                                            {[
                                                { id: 'any', label: 'Any' },
                                                { id: 'mobile', label: 'Mobile' },
                                                { id: 'tablet', label: 'Tablet' },
                                                { id: 'laptop', label: 'Laptop ≥1280' },
                                                { id: 'fhd', label: 'FHD ≥1920' },
                                            ].map((preset) => (
                                                <button
                                                    key={preset.id}
                                                    type="button"
                                                    onClick={() => applyScreenPreset(preset.id)}
                                                    className="rounded-lg border border-slate-700 bg-slate-900 px-2 py-1 text-[10px] font-semibold text-slate-300 hover:border-indigo-500/60"
                                                >
                                                    {preset.label}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-2">
                                        <div>
                                            <label className="block text-[10px] text-slate-400 mb-1">Min Width</label>
                                            <input
                                                type="number"
                                                min={100}
                                                max={10000}
                                                placeholder="e.g. 1280"
                                                value={data.min_screen_width}
                                                onChange={(e) => setData('min_screen_width', e.target.value ? Number(e.target.value) : '')}
                                                className="w-full bg-slate-900 border border-slate-800 rounded-lg px-2.5 py-1.5 text-xs text-slate-200"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-[10px] text-slate-400 mb-1">Max Width</label>
                                            <input
                                                type="number"
                                                min={100}
                                                max={10000}
                                                placeholder="Any"
                                                value={data.max_screen_width}
                                                onChange={(e) => setData('max_screen_width', e.target.value ? Number(e.target.value) : '')}
                                                className="w-full bg-slate-900 border border-slate-800 rounded-lg px-2.5 py-1.5 text-xs text-slate-200"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-[10px] text-slate-400 mb-1">Min Height</label>
                                            <input
                                                type="number"
                                                min={100}
                                                max={10000}
                                                placeholder="e.g. 720"
                                                value={data.min_screen_height}
                                                onChange={(e) => setData('min_screen_height', e.target.value ? Number(e.target.value) : '')}
                                                className="w-full bg-slate-900 border border-slate-800 rounded-lg px-2.5 py-1.5 text-xs text-slate-200"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-[10px] text-slate-400 mb-1">Max Height</label>
                                            <input
                                                type="number"
                                                min={100}
                                                max={10000}
                                                placeholder="Any"
                                                value={data.max_screen_height}
                                                onChange={(e) => setData('max_screen_height', e.target.value ? Number(e.target.value) : '')}
                                                className="w-full bg-slate-900 border border-slate-800 rounded-lg px-2.5 py-1.5 text-xs text-slate-200"
                                            />
                                        </div>
                                    </div>
                                    {(errors.min_screen_width || errors.max_screen_width || errors.min_screen_height || errors.max_screen_height) && (
                                        <p className="text-xs text-rose-400">
                                            {errors.min_screen_width || errors.max_screen_width || errors.min_screen_height || errors.max_screen_height}
                                        </p>
                                    )}
                                </div>
                            ) : (
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <label className="block text-xs font-semibold text-slate-300 mb-1">Screen Width (px)</label>
                                        <input
                                            type="number"
                                            min={100}
                                            max={10000}
                                            placeholder="e.g. 1440"
                                            value={data.screen_width}
                                            onChange={(e) => setData('screen_width', e.target.value ? Number(e.target.value) : '')}
                                            className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                        />
                                        {errors.screen_width && <p className="mt-1 text-xs text-rose-400">{errors.screen_width}</p>}
                                    </div>
                                    <div>
                                        <label className="block text-xs font-semibold text-slate-300 mb-1">Screen Height (px)</label>
                                        <input
                                            type="number"
                                            min={100}
                                            max={10000}
                                            placeholder="e.g. 900"
                                            value={data.screen_height}
                                            onChange={(e) => setData('screen_height', e.target.value ? Number(e.target.value) : '')}
                                            className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                        />
                                        {errors.screen_height && <p className="mt-1 text-xs text-rose-400">{errors.screen_height}</p>}
                                    </div>
                                </div>
                            )}

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">Language *</label>
                                    <input
                                        type="text"
                                        required
                                        value={data.language}
                                        onChange={(e) => setData('language', e.target.value)}
                                        placeholder={isProjectScope ? 'Any or English' : 'English'}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                    />
                                    {errors.language && <p className="mt-1 text-xs text-rose-400">{errors.language}</p>}
                                </div>
                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">Currency *</label>
                                    <input
                                        type="text"
                                        required
                                        value={data.currency}
                                        onChange={(e) => setData('currency', e.target.value)}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                    />
                                    {errors.currency && <p className="mt-1 text-xs text-rose-400">{errors.currency}</p>}
                                </div>
                            </div>

                            {isProjectScope && (
                                <div className="space-y-2.5 rounded-xl border border-amber-500/20 bg-amber-500/5 p-3.5">
                                    <div className="flex items-center gap-1.5 text-xs font-semibold text-amber-300">
                                        <KeyRound className="w-3.5 h-3.5" />
                                        <span>Test Account Credentials (Encrypted, shown only during active test sessions)</span>
                                    </div>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                        <input
                                            type="text"
                                            placeholder="Test login email / username"
                                            value={data.test_credentials.email}
                                            onChange={(e) =>
                                                setData('test_credentials', { ...data.test_credentials, email: e.target.value })
                                            }
                                            className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3 py-2 text-xs text-slate-200"
                                        />
                                        <input
                                            type="text"
                                            placeholder="Test login password"
                                            value={data.test_credentials.password}
                                            onChange={(e) =>
                                                setData('test_credentials', { ...data.test_credentials, password: e.target.value })
                                            }
                                            className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3 py-2 text-xs text-slate-200"
                                        />
                                    </div>
                                    <input
                                        type="text"
                                        placeholder="Optional login / persona notes (e.g. OTP 123456)"
                                        value={data.test_credentials.notes}
                                        onChange={(e) =>
                                            setData('test_credentials', { ...data.test_credentials, notes: e.target.value })
                                        }
                                        className="w-full bg-slate-950 border border-slate-800 rounded-lg px-3 py-2 text-xs text-slate-200"
                                    />
                                    {(allErrors['test_credentials.email'] ||
                                        allErrors['test_credentials.password'] ||
                                        allErrors['test_credentials.notes']) && (
                                        <p className="text-rose-400 text-xs">
                                            {allErrors['test_credentials.email'] ||
                                                allErrors['test_credentials.password'] ||
                                                allErrors['test_credentials.notes']}
                                        </p>
                                    )}
                                </div>
                            )}

                            <div className="space-y-2">
                                <div className="flex items-center justify-between">
                                    <label className="text-xs font-semibold text-slate-300">Custom Parameters (Optional)</label>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setData('custom_parameters', [...data.custom_parameters, { key: '', value: '' }])
                                        }
                                        className="text-xs font-semibold text-indigo-400 hover:text-indigo-300"
                                    >
                                        + Add Parameter
                                    </button>
                                </div>
                                {allErrors.custom_parameters && (
                                    <p className="text-rose-400 text-xs">{allErrors.custom_parameters}</p>
                                )}
                                {data.custom_parameters.map((param, idx) => (
                                    <div key={idx} className="space-y-1">
                                        <div className="flex items-center gap-2">
                                            <input
                                                type="text"
                                                placeholder="Name (e.g. Network)"
                                                value={param.key}
                                                onChange={(e) => {
                                                    const updated = [...data.custom_parameters];
                                                    updated[idx] = { ...updated[idx], key: e.target.value };
                                                    setData('custom_parameters', updated);
                                                }}
                                                className="flex-1 bg-slate-950 border border-slate-800 rounded-lg px-3 py-1.5 text-xs text-slate-200"
                                            />
                                            <input
                                                type="text"
                                                placeholder="Value (e.g. 4G)"
                                                value={param.value}
                                                onChange={(e) => {
                                                    const updated = [...data.custom_parameters];
                                                    updated[idx] = { ...updated[idx], value: e.target.value };
                                                    setData('custom_parameters', updated);
                                                }}
                                                className="flex-1 bg-slate-950 border border-slate-800 rounded-lg px-3 py-1.5 text-xs text-slate-200"
                                            />
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setData(
                                                        'custom_parameters',
                                                        data.custom_parameters.filter((_, i) => i !== idx),
                                                    )
                                                }
                                                className="p-1.5 text-slate-500 hover:text-rose-400"
                                            >
                                                <X className="w-4 h-4" />
                                            </button>
                                        </div>
                                        {(allErrors[`custom_parameters.${idx}.key`] ||
                                            allErrors[`custom_parameters.${idx}.value`]) && (
                                            <p className="text-rose-400 text-[11px]">
                                                {allErrors[`custom_parameters.${idx}.key`] ||
                                                    allErrors[`custom_parameters.${idx}.value`]}
                                            </p>
                                        )}
                                    </div>
                                ))}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Additional Notes</label>
                                <textarea
                                    rows={2}
                                    placeholder="Any extra environment or hardware notes..."
                                    value={data.additional_information}
                                    onChange={(e) => setData('additional_information', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                />
                                {allErrors.additional_information && (
                                    <p className="text-rose-400 text-xs mt-1">{allErrors.additional_information}</p>
                                )}
                            </div>

                            <div className="pt-3 border-t border-slate-800 flex justify-end space-x-2 sticky bottom-0 bg-slate-900">
                                <button
                                    type="button"
                                    onClick={closeModal}
                                    className="px-4 py-2 rounded-xl text-xs font-medium text-slate-400 hover:text-white"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={processing}
                                    className="px-5 py-2 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-500 text-white disabled:opacity-50"
                                >
                                    {processing ? 'Saving…' : 'Save Profile'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
