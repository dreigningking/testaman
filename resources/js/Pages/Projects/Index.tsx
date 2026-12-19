import React, { useEffect, useState } from 'react';
import { Head, useForm, Link } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { 
  FolderKanban, 
  Plus, 
  Globe, 
  ArrowRight, 
  ShieldCheck, 
  UserCheck, 
  Code2, 
  Search,
  X,
  Sparkles,
  Layers,
  Filter
} from 'lucide-react';

interface Project {
    id: number;
    slug: string;
    project_code: string;
    name: string;
    description?: string;
    url?: string;
    image?: string;
    user_role: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    creator?: { name: string };
    created_at: string;
}

interface Props {
    projects: Project[];
    organizations: Array<{ id: number; name: string }>;
    currentOrganizationId: number | null;
}

export default function Index({ projects, organizations, currentOrganizationId }: Props) {
    const [createModalOpen, setCreateModalOpen] = useState(false);
    const [searchTerm, setSearchTerm] = useState('');
    const [selectedRoleFilter, setSelectedRoleFilter] = useState<string>('ALL');

    const resolveInitialOrgId = () => {
        if (currentOrganizationId && organizations.some((org) => org.id === currentOrganizationId)) {
            return currentOrganizationId;
        }
        return organizations[0]?.id || '';
    };

    const { data, setData, post, processing, errors, reset } = useForm({
        organization_id: resolveInitialOrgId(),
        name: '',
        description: '',
        url: '',
        image: '',
        is_open_to_testers: false as boolean,
        auto_approve_testers: false as boolean,
    });

    useEffect(() => {
        setData('organization_id', resolveInitialOrgId());
    }, [currentOrganizationId, organizations.length]);

    const submitCreateProject = (e: React.FormEvent) => {
        e.preventDefault();
        post(route('projects.store'), {
            onSuccess: () => {
                setCreateModalOpen(false);
                reset();
            }
        });
    };

    const adminCount = projects.filter(p => p.user_role === 'ADMIN').length;
    const testerCount = projects.filter(p => p.user_role === 'TESTER').length;
    const devCount = projects.filter(p => p.user_role === 'DEVELOPER').length;

    const filteredProjects = projects.filter(p => {
        const matchesSearch = 
            p.name.toLowerCase().includes(searchTerm.toLowerCase()) ||
            p.project_code.toLowerCase().includes(searchTerm.toLowerCase()) ||
            (p.description && p.description.toLowerCase().includes(searchTerm.toLowerCase()));
        
        const matchesRole = selectedRoleFilter === 'ALL' || p.user_role === selectedRoleFilter;

        return matchesSearch && matchesRole;
    });

    return (
        <AuthenticatedLayout>
            <Head title="My Projects" />

            <div className="space-y-8">
                {/* Hero Header Banner */}
                <div className="relative overflow-hidden rounded-3xl bg-gradient-to-r from-slate-900 via-indigo-950/40 to-slate-900 border border-slate-800/80 p-8 shadow-2xl">
                    <div className="absolute top-0 right-0 -mt-12 -mr-12 w-64 h-64 bg-indigo-500/10 rounded-full blur-3xl pointer-events-none" />
                    <div className="absolute bottom-0 left-1/3 -mb-12 w-64 h-64 bg-cyan-500/10 rounded-full blur-3xl pointer-events-none" />

                    <div className="relative z-10 flex flex-col md:flex-row md:items-center justify-between gap-6">
                        <div className="space-y-2 max-w-xl">
                            <div className="inline-flex items-center space-x-2 px-3 py-1 rounded-full bg-indigo-500/10 border border-indigo-500/20 text-indigo-400 text-xs font-semibold">
                                <Sparkles className="w-3.5 h-3.5" />
                                <span>Multi-Project Workspace Engine</span>
                            </div>
                            <h1 className="text-3xl font-extrabold text-white tracking-tight">
                                My Project Workspaces
                            </h1>
                            <p className="text-sm text-slate-400 leading-relaxed">
                                Seamlessly switch between projects, manage test sessions, track reported issues, and collaborate across roles.
                            </p>
                        </div>

                        {organizations.length > 0 ? (
                        <button
                            onClick={() => setCreateModalOpen(true)}
                            className="inline-flex items-center justify-center space-x-2 bg-gradient-to-r from-indigo-500 via-indigo-600 to-cyan-500 hover:from-indigo-600 hover:to-cyan-600 text-white font-semibold text-sm px-5 py-3 rounded-2xl shadow-lg shadow-indigo-500/20 transition-all duration-200 hover:scale-[1.02] active:scale-[0.98] shrink-0"
                        >
                            <Plus className="w-4 h-4" />
                            <span>Create New Project</span>
                        </button>
                        ) : (
                            <Link href={route('organizations.index')} className="inline-flex items-center gap-2 rounded-2xl bg-indigo-600 px-5 py-3 text-sm font-semibold text-white hover:bg-indigo-500">
                                <Plus className="h-4 w-4" />
                                <span>Create an Organization First</span>
                            </Link>
                        )}
                    </div>

                    {/* Quick Stats Pills */}
                    <div className="relative z-10 mt-8 pt-6 border-t border-slate-800/80 flex flex-wrap items-center gap-4 text-xs font-medium">
                        <div className="flex items-center space-x-2 bg-slate-950/60 backdrop-blur-md px-3.5 py-1.5 rounded-xl border border-slate-800 text-slate-300">
                            <Layers className="w-3.5 h-3.5 text-indigo-400" />
                            <span>Total Workspaces: <strong className="text-white font-bold">{projects.length}</strong></span>
                        </div>
                        <div className="flex items-center space-x-2 bg-purple-500/10 px-3.5 py-1.5 rounded-xl border border-purple-500/20 text-purple-300">
                            <ShieldCheck className="w-3.5 h-3.5" />
                            <span>Admin Roles: <strong className="text-white font-bold">{adminCount}</strong></span>
                        </div>
                        <div className="flex items-center space-x-2 bg-indigo-500/10 px-3.5 py-1.5 rounded-xl border border-indigo-500/20 text-indigo-300">
                            <UserCheck className="w-3.5 h-3.5" />
                            <span>Tester Roles: <strong className="text-white font-bold">{testerCount}</strong></span>
                        </div>
                        <div className="flex items-center space-x-2 bg-amber-500/10 px-3.5 py-1.5 rounded-xl border border-amber-500/20 text-amber-300">
                            <Code2 className="w-3.5 h-3.5" />
                            <span>Developer Roles: <strong className="text-white font-bold">{devCount}</strong></span>
                        </div>
                    </div>
                </div>

                {/* Filter & Search Bar */}
                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    {/* Search */}
                    <div className="relative max-w-md w-full">
                        <Search className="w-4 h-4 text-slate-500 absolute left-3.5 top-3" />
                        <input
                            type="text"
                            placeholder="Search projects by name, code, or description..."
                            value={searchTerm}
                            onChange={(e) => setSearchTerm(e.target.value)}
                            className="w-full bg-slate-900/90 border border-slate-800 rounded-xl pl-10 pr-4 py-2 text-sm text-slate-200 placeholder-slate-500 focus:outline-none focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500 transition-colors"
                        />
                    </div>

                    {/* Role Filter Pills */}
                    <div className="flex items-center space-x-1.5 bg-slate-900/90 border border-slate-800/90 p-1 rounded-xl self-start sm:self-auto">
                        {[
                            { id: 'ALL', label: 'All Roles' },
                            { id: 'ADMIN', label: 'Admin' },
                            { id: 'TESTER', label: 'Tester' },
                            { id: 'DEVELOPER', label: 'Developer' },
                        ].map((role) => (
                            <button
                                key={role.id}
                                onClick={() => setSelectedRoleFilter(role.id)}
                                className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-all ${
                                    selectedRoleFilter === role.id
                                        ? 'bg-indigo-600 text-white shadow-md shadow-indigo-500/20'
                                        : 'text-slate-400 hover:text-slate-200 hover:bg-slate-800/60'
                                }`}
                            >
                                {role.label}
                            </button>
                        ))}
                    </div>
                </div>

                {/* Projects Grid */}
                {filteredProjects.length > 0 ? (
                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                        {filteredProjects.map((project) => (
                            <div
                                key={project.id}
                                className="group relative bg-slate-900/60 backdrop-blur-sm border border-slate-800/80 hover:border-indigo-500/50 rounded-2xl overflow-hidden transition-all duration-300 hover:shadow-2xl hover:shadow-indigo-500/10 hover:-translate-y-1 flex flex-col justify-between"
                            >
                                {/* Subtle top color accent line */}
                                <div className={`h-1 w-full ${
                                    project.user_role === 'ADMIN'
                                        ? 'bg-gradient-to-r from-purple-500 to-indigo-500'
                                        : project.user_role === 'DEVELOPER'
                                        ? 'bg-gradient-to-r from-amber-500 to-orange-500'
                                        : 'bg-gradient-to-r from-cyan-500 to-indigo-500'
                                }`} />

                                <div className="p-6 space-y-4">
                                    {/* Card Header: Code & Role */}
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-mono text-[11px] font-semibold text-slate-300 bg-slate-800/90 px-2.5 py-1 rounded-lg border border-slate-700/60">
                                            {project.project_code}
                                        </span>

                                        <span className={`inline-flex items-center space-x-1 px-2.5 py-1 rounded-full text-[11px] font-extrabold tracking-wider uppercase shadow-sm ${
                                            project.user_role === 'ADMIN'
                                                ? 'bg-purple-500/15 text-purple-300 border border-purple-500/30'
                                                : project.user_role === 'DEVELOPER'
                                                ? 'bg-amber-500/15 text-amber-300 border border-amber-500/30'
                                                : 'bg-cyan-500/15 text-cyan-300 border border-cyan-500/30'
                                        }`}>
                                            {project.user_role === 'ADMIN' && <ShieldCheck className="w-3 h-3" />}
                                            {project.user_role === 'DEVELOPER' && <Code2 className="w-3 h-3" />}
                                            {project.user_role === 'TESTER' && <UserCheck className="w-3 h-3" />}
                                            <span>{project.user_role}</span>
                                        </span>
                                    </div>

                                    {/* Title & Description */}
                                    <div>
                                        <h3 className="text-xl font-bold text-white group-hover:text-indigo-400 transition-colors line-clamp-1">
                                            {project.name}
                                        </h3>
                                        
                                        <p className="text-xs text-slate-400 mt-2 line-clamp-2 min-h-[32px] leading-relaxed">
                                            {project.description || 'No description provided.'}
                                        </p>
                                    </div>

                                    {project.url && (
                                        <div className="flex items-center text-xs text-indigo-400 hover:text-indigo-300 space-x-1.5 truncate pt-1">
                                            <Globe className="w-3.5 h-3.5 shrink-0" />
                                            <a href={project.url} target="_blank" rel="noreferrer" className="truncate hover:underline">
                                                {project.url}
                                            </a>
                                        </div>
                                    )}
                                </div>

                                {/* Card Footer Link */}
                                <div className="px-6 py-4 bg-slate-950/40 border-t border-slate-800/60 flex items-center justify-between text-xs">
                                    <span className="text-slate-500 font-medium">
                                        Owner: <strong className="text-slate-400">{project.creator?.name || 'Admin'}</strong>
                                    </span>

                                    <Link
                                        href={route('projects.show', project.slug)}
                                        className="inline-flex items-center space-x-1.5 font-bold text-indigo-400 group-hover:text-indigo-300 bg-indigo-500/10 hover:bg-indigo-500/20 px-3 py-1.5 rounded-xl border border-indigo-500/20 transition-all"
                                    >
                                        <span>Dashboard</span>
                                        <ArrowRight className="w-3.5 h-3.5 group-hover:translate-x-1 transition-transform" />
                                    </Link>
                                </div>
                            </div>
                        ))}
                    </div>
                ) : (
                    /* Empty State */
                    <div className="bg-slate-900/40 border border-slate-800/80 rounded-3xl p-12 text-center max-w-lg mx-auto space-y-4 shadow-xl">
                        <div className="w-16 h-16 bg-indigo-500/10 text-indigo-400 rounded-2xl flex items-center justify-center mx-auto border border-indigo-500/20">
                            <FolderKanban className="w-8 h-8" />
                        </div>
                        <h3 className="text-xl font-bold text-white">No Projects Found</h3>
                        <p className="text-xs text-slate-400 leading-relaxed">
                            {searchTerm || selectedRoleFilter !== 'ALL'
                                ? "No projects match your filter criteria. Try adjusting your search term or role filter."
                                : "You don't belong to any projects yet. Create your first testing project to get started!"}
                        </p>
                        {!searchTerm && selectedRoleFilter === 'ALL' && (
                            organizations.length > 0 ? (
                                <button
                                    onClick={() => setCreateModalOpen(true)}
                                    className="inline-flex items-center space-x-2 bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-semibold px-4 py-2.5 rounded-xl transition-colors shadow-lg shadow-indigo-500/20"
                                >
                                    <Plus className="w-4 h-4" />
                                    <span>Create Project Now</span>
                                </button>
                            ) : (
                                <Link
                                    href={route('organizations.index')}
                                    className="inline-flex items-center space-x-2 bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-semibold px-4 py-2.5 rounded-xl transition-colors shadow-lg shadow-indigo-500/20"
                                >
                                    <Plus className="w-4 h-4" />
                                    <span>Create an Organization First</span>
                                </Link>
                            )
                        )}
                    </div>
                )}
            </div>

            {/* Create Project Modal */}
            {createModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-md animate-in fade-in duration-200">
                    <div className="bg-slate-900 border border-slate-800 w-full max-w-lg rounded-3xl shadow-2xl overflow-hidden p-6 space-y-6">
                        <div className="flex items-center justify-between pb-4 border-b border-slate-800">
                            <h2 className="text-lg font-extrabold text-white flex items-center space-x-2">
                                <FolderKanban className="w-5 h-5 text-indigo-400" />
                                <span>Create New Workspace</span>
                            </h2>
                            <button
                                onClick={() => setCreateModalOpen(false)}
                                className="p-1 rounded-lg text-slate-400 hover:text-white hover:bg-slate-800 transition-colors"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <form onSubmit={submitCreateProject} className="space-y-4">
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-slate-300">
                                    Organization <span className="text-rose-400">*</span>
                                </label>
                                <select
                                    required
                                    value={data.organization_id}
                                    onChange={(event) => setData('organization_id', Number(event.target.value))}
                                    className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                >
                                    {organizations.map((organization) => (
                                        <option key={organization.id} value={organization.id}>{organization.name}</option>
                                    ))}
                                </select>
                                {errors.organization_id && <p className="mt-1 text-xs text-rose-400">{errors.organization_id}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">
                                    Project Name <span className="text-rose-400">*</span>
                                </label>
                                <input
                                    type="text"
                                    required
                                    placeholder="e.g. Hayim E-Commerce Testing"
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-sm text-slate-200 placeholder-slate-600 focus:outline-none focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500 transition-colors"
                                />
                                {errors.name && <p className="text-rose-400 text-xs mt-1">{errors.name}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">
                                    Description
                                </label>
                                <textarea
                                    rows={3}
                                    placeholder="Brief overview of the target project or application..."
                                    value={data.description}
                                    onChange={(e) => setData('description', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-sm text-slate-200 placeholder-slate-600 focus:outline-none focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500 transition-colors"
                                />
                                {errors.description && <p className="text-rose-400 text-xs mt-1">{errors.description}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">
                                    Target Application URL (Optional)
                                </label>
                                <input
                                    type="url"
                                    placeholder="https://example.com"
                                    value={data.url}
                                    onChange={(e) => setData('url', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-sm text-slate-200 placeholder-slate-600 focus:outline-none focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500 transition-colors"
                                />
                                {errors.url && <p className="text-rose-400 text-xs mt-1">{errors.url}</p>}
                            </div>

                            <div className="space-y-2.5 rounded-xl border border-slate-800 bg-slate-950/60 p-3.5">
                                <label className="flex items-start gap-2.5 text-xs text-slate-300 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={data.is_open_to_testers}
                                        onChange={(e) =>
                                            setData((prev) => ({
                                                ...prev,
                                                is_open_to_testers: e.target.checked,
                                                auto_approve_testers: e.target.checked ? prev.auto_approve_testers : false,
                                            }))
                                        }
                                        className="mt-0.5 rounded border-slate-700 bg-slate-900 text-indigo-500"
                                    />
                                    <span>
                                        <strong className="block text-white">Open to crowd testers in marketplace</strong>
                                        Allow testers whose device profiles match your required profiles to discover and apply to test this project.
                                    </span>
                                </label>
                                {data.is_open_to_testers && (
                                    <label className="flex items-start gap-2.5 pl-6 text-xs text-slate-300 cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={data.auto_approve_testers}
                                            onChange={(e) => setData('auto_approve_testers', e.target.checked)}
                                            className="mt-0.5 rounded border-slate-700 bg-slate-900 text-indigo-500"
                                        />
                                        <span>
                                            <strong className="block text-white">Auto-approve matching applicants</strong>
                                            Automatically grant matching applicants tester access while organization seats remain available.
                                        </span>
                                    </label>
                                )}
                            </div>

                            <div className="pt-4 border-t border-slate-800 flex justify-end space-x-3">
                                <button
                                    type="button"
                                    onClick={() => setCreateModalOpen(false)}
                                    className="px-4 py-2 rounded-xl text-xs font-medium text-slate-400 hover:text-slate-200 hover:bg-slate-800 transition-colors"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={processing}
                                    className="px-5 py-2.5 rounded-xl text-xs font-semibold bg-gradient-to-r from-indigo-500 to-indigo-600 hover:from-indigo-600 hover:to-indigo-700 text-white shadow-lg shadow-indigo-500/25 transition-all"
                                >
                                    {processing ? 'Creating...' : 'Create Workspace'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}

