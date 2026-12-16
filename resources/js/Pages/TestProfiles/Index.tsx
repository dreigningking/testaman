import React, { useState } from 'react';
import { Head, useForm, Link } from '@inertiajs/react';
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
  Coins
} from 'lucide-react';

interface TestProfile {
    id: number;
    device_type: string;
    operating_system: string;
    browser?: string;
    language: string;
    currency: string;
    additional_information?: string;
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
    project?: { id: number; name: string };
    userRole?: 'ADMIN' | 'TESTER' | 'DEVELOPER';
}

export default function Index({ profiles, project, userRole }: Props) {
    const [createModalOpen, setCreateModalOpen] = useState(false);
    const [editingProfile, setEditingProfile] = useState<TestProfile | null>(null);
    const canManageProfiles = !project || userRole === 'ADMIN' || userRole === 'DEVELOPER';

    const { data, setData, post, put, delete: destroy, processing, errors, reset } = useForm({
        device_type: 'Laptop',
        operating_system: 'Windows',
        browser: 'Chrome',
        language: 'English',
        currency: 'NGN',
        additional_information: '',
    });

    const submitCreate = (e: React.FormEvent) => {
        e.preventDefault();
        post(project ? route('projects.test-profiles.store', project.id) : route('test-profiles.store'), {
            onSuccess: () => {
                setCreateModalOpen(false);
                reset();
            }
        });
    };

    const submitEdit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingProfile) return;
        put(project
            ? route('projects.test-profiles.update', [project.id, editingProfile.id])
            : route('test-profiles.update', editingProfile.id), {
            onSuccess: () => {
                setEditingProfile(null);
                reset();
            }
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
            <Head title={project ? `${project.name} - Test Profiles` : 'My Test Profiles'} />

            <div className="space-y-8">
                {/* Header */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-extrabold text-white tracking-tight flex items-center gap-2">
                            <Smartphone className="w-7 h-7 text-indigo-400" />
                            <span>{project ? `${project.name} Test Profiles` : 'My Test Profiles'}</span>
                        </h1>
                        <p className="text-sm text-slate-400 mt-1">
                            Configure hardware and browser environments used for testing projects.
                        </p>
                    </div>

                    {canManageProfiles && <button
                        onClick={() => {
                            reset();
                            setCreateModalOpen(true);
                        }}
                        className="inline-flex items-center space-x-2 bg-gradient-to-r from-indigo-600 to-indigo-500 hover:from-indigo-500 hover:to-indigo-400 text-white font-semibold text-sm px-4 py-2.5 rounded-xl shadow-lg shadow-indigo-500/25 transition-all"
                    >
                        <Plus className="w-4 h-4" />
                        <span>Create Test Profile</span>
                    </button>}
                </div>

                {/* Test Profile Cards Grid */}
                {profiles.length > 0 ? (
                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                        {profiles.map((profile) => (
                            <div
                                key={profile.id}
                                className="bg-slate-900/60 border border-slate-800/80 hover:border-indigo-500/40 rounded-2xl p-6 transition-all duration-200 shadow-xl flex flex-col justify-between"
                            >
                                <div className="space-y-4">
                                    {/* Card Header: Device Icon & Operating System */}
                                    <div className="flex items-center justify-between border-b border-slate-800/60 pb-3">
                                        <div className="flex items-center space-x-3">
                                            <div className="w-10 h-10 rounded-xl bg-slate-950/80 border border-slate-800 flex items-center justify-center">
                                                {getDeviceIcon(profile.device_type)}
                                            </div>
                                            <div>
                                                <h3 className="text-sm font-bold text-white">{profile.device_type}</h3>
                                                <p className="text-xs text-slate-400">{profile.operating_system} {profile.browser ? `• ${profile.browser}` : ''}</p>
                                            </div>
                                        </div>

                                        <div className="flex items-center space-x-1">
                                            {canManageProfiles && <button
                                                onClick={() => {
                                                    setEditingProfile(profile);
                                                    setData({
                                                        device_type: profile.device_type,
                                                        operating_system: profile.operating_system,
                                                        browser: profile.browser || '',
                                                        language: profile.language,
                                                        currency: profile.currency,
                                                        additional_information: profile.additional_information || '',
                                                    });
                                                }}
                                                className="p-1.5 rounded-lg text-slate-400 hover:text-indigo-400 hover:bg-slate-800"
                                            >
                                                <Edit3 className="w-4 h-4" />
                                            </button>}
                                            {canManageProfiles && <button
                                                onClick={() => {
                                                    if (confirm('Delete this test profile?')) {
                                                        destroy(project
                                                            ? route('projects.test-profiles.destroy', [project.id, profile.id])
                                                            : route('test-profiles.destroy', profile.id));
                                                    }
                                                }}
                                                className="p-1.5 rounded-lg text-slate-400 hover:text-rose-400 hover:bg-slate-800"
                                            >
                                                <Trash2 className="w-4 h-4" />
                                            </button>}
                                        </div>
                                    </div>

                                    {/* Profile Specs */}
                                    <div className="grid grid-cols-2 gap-2 text-xs">
                                        <div className="bg-slate-950/50 p-2.5 rounded-xl border border-slate-800/60 flex items-center space-x-2">
                                            <Globe className="w-3.5 h-3.5 text-slate-500" />
                                            <span className="text-slate-300 font-medium">{profile.language}</span>
                                        </div>
                                        <div className="bg-slate-950/50 p-2.5 rounded-xl border border-slate-800/60 flex items-center space-x-2">
                                            <Coins className="w-3.5 h-3.5 text-slate-500" />
                                            <span className="text-slate-300 font-medium">{profile.currency}</span>
                                        </div>
                                    </div>

                                    {profile.additional_information && (
                                        <p className="text-xs text-slate-400 bg-slate-950/40 p-2.5 rounded-xl border border-slate-800/40 line-clamp-2">
                                            {profile.additional_information}
                                        </p>
                                    )}

                                    {/* Last Session Status Banner */}
                                    {profile.last_session ? (
                                        <div className="bg-indigo-500/10 border border-indigo-500/20 rounded-xl p-3 text-xs space-y-1">
                                            <div className="flex items-center justify-between text-indigo-300 font-semibold">
                                                <span className="truncate">{profile.last_session.project_name}</span>
                                                <span className="text-[10px] uppercase text-indigo-400 font-mono">{profile.last_session.status}</span>
                                            </div>
                                            <p className="text-slate-400 text-[11px] flex items-center space-x-1">
                                                <Clock className="w-3 h-3 text-slate-500" />
                                                <span>Active on: {profile.last_session.current_page_title} • {profile.last_session.updated_at}</span>
                                            </p>
                                        </div>
                                    ) : (
                                        <div className="bg-slate-950/40 border border-slate-800/40 rounded-xl p-3 text-xs text-slate-500 text-center">
                                            No active test sessions yet.
                                        </div>
                                    )}
                                </div>

                                {/* Card Footer Action */}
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
                                            href={project ? route('projects.paths.index', project.id) : route('projects.index')}
                                            className="w-full inline-flex items-center justify-center space-x-2 bg-slate-800 hover:bg-slate-700 text-slate-200 font-semibold text-xs py-2.5 rounded-xl border border-slate-700 transition-colors"
                                        >
                                            <PlayCircle className="w-4 h-4 text-indigo-400" />
                                            <span>{project ? 'Choose a testing path' : 'Select Project & Begin Test'}</span>
                                        </Link>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                ) : (
                    <div className="bg-slate-900/40 border border-slate-800 rounded-2xl p-12 text-center max-w-lg mx-auto space-y-4">
                        <Smartphone className="w-10 h-10 text-slate-600 mx-auto" />
                        <h3 className="text-base font-bold text-white">No Test Profiles Created</h3>
                        <p className="text-xs text-slate-400">
                            Create device profiles (e.g. Laptop Windows Chrome, Mobile Phone Android) to run testing sessions.
                        </p>
                        {canManageProfiles && <button
                            onClick={() => setCreateModalOpen(true)}
                            className="inline-flex items-center space-x-2 bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-semibold px-4 py-2.5 rounded-xl"
                        >
                            <Plus className="w-4 h-4" />
                            <span>Create First Profile</span>
                        </button>}
                    </div>
                )}
            </div>

            {/* Create Modal */}
            {canManageProfiles && (createModalOpen || editingProfile) && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm">
                    <div className="bg-slate-900 border border-slate-800 w-full max-w-md rounded-2xl p-6 space-y-4">
                        <div className="flex items-center justify-between pb-3 border-b border-slate-800">
                            <h2 className="text-base font-bold text-white flex items-center space-x-2">
                                <Smartphone className="w-5 h-5 text-indigo-400" />
                                <span>{editingProfile ? 'Edit Test Profile' : 'Create Test Profile'}</span>
                            </h2>
                            <button
                                onClick={() => {
                                    setCreateModalOpen(false);
                                    setEditingProfile(null);
                                }}
                                className="text-slate-400 hover:text-white"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <form onSubmit={editingProfile ? submitEdit : submitCreate} className="space-y-4">
                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Device Type *</label>
                                <select
                                    value={data.device_type}
                                    onChange={(e) => setData('device_type', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                >
                                    <option value="Laptop">Laptop</option>
                                    <option value="Desktop">Desktop</option>
                                    <option value="Mobile Phone">Mobile Phone</option>
                                    <option value="Tablet">Tablet</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Operating System *</label>
                                <select
                                    value={data.operating_system}
                                    onChange={(e) => setData('operating_system', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                >
                                    <option value="Windows">Windows</option>
                                    <option value="Android">Android</option>
                                    <option value="iOS">iOS</option>
                                    <option value="macOS">macOS</option>
                                    <option value="Linux">Linux</option>
                                    <option value="iPadOS">iPadOS</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Browser (Optional)</label>
                                <select
                                    value={data.browser}
                                    onChange={(e) => setData('browser', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                >
                                    <option value="Chrome">Chrome</option>
                                    <option value="Safari">Safari</option>
                                    <option value="Firefox">Firefox</option>
                                    <option value="Microsoft Edge">Microsoft Edge</option>
                                    <option value="Opera">Opera</option>
                                    <option value="">N/A (Mobile App Testing)</option>
                                </select>
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">Language</label>
                                    <input
                                        type="text"
                                        value={data.language}
                                        onChange={(e) => setData('language', e.target.value)}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">Currency</label>
                                    <input
                                        type="text"
                                        value={data.currency}
                                        onChange={(e) => setData('currency', e.target.value)}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                    />
                                </div>
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Additional Specs / Notes</label>
                                <textarea
                                    rows={2}
                                    placeholder="e.g. Screen size 1080p, OS Version 14.2..."
                                    value={data.additional_information}
                                    onChange={(e) => setData('additional_information', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                />
                            </div>

                            <div className="pt-3 border-t border-slate-800 flex justify-end space-x-2">
                                <button
                                    type="button"
                                    onClick={() => {
                                        setCreateModalOpen(false);
                                        setEditingProfile(null);
                                    }}
                                    className="px-4 py-2 rounded-xl text-xs font-medium text-slate-400 hover:text-white"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={processing}
                                    className="px-5 py-2 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-500 text-white"
                                >
                                    {processing ? 'Saving...' : 'Save Profile'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
