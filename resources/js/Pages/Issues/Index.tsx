import React, { useState } from 'react';
import { Head, useForm, Link } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { 
  CheckSquare, 
  Search, 
  Filter, 
  UserCheck, 
  Clock, 
  AlertCircle, 
  CheckCircle2, 
  RotateCcw,
  ChevronRight,
  ShieldCheck,
  Code2,
  X
} from 'lucide-react';

interface IssueItem {
    id: number;
    issue_code: string;
    title: string;
    description: string;
    status: 'PENDING' | 'ASSIGNED' | 'IN_PROGRESS' | 'RESOLVED' | 'REOPENED';
    created_at: string;
    page: { id: number; title: string };
    section?: { id: number; title: string };
    reported_by: { id: number; name: string };
    assigned_to?: { id: number; name: string };
    test_profile: { device_type: string; operating_system: string; browser?: string };
    attachments: any[];
}

interface Props {
    project: any;
    issues: {
        data: IssueItem[];
        links: any[];
    };
    developers: any[];
    pages: any[];
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    filters: any;
}

export default function Index({ project, issues, developers, pages, userRole, filters }: Props) {
    const [assigningIssue, setAssigningIssue] = useState<IssueItem | null>(null);

    const { data: assignData, setData: setAssignData, post: postAssign, processing: assignProcessing } = useForm({
        assigned_to_id: '',
    });

    const submitAssign = (e: React.FormEvent) => {
        e.preventDefault();
        if (!assigningIssue) return;
        postAssign(route('issues.assign', assigningIssue.id), {
            onSuccess: () => setAssigningIssue(null)
        });
    };

    const handleFilterChange = (key: string, val: any) => {
        const currentFilters = { ...filters, [key]: val };
        window.location.href = route('projects.issues.index', {
            project: project.id,
            ...currentFilters
        });
    };

    const statuses = ['ALL', 'PENDING', 'ASSIGNED', 'IN_PROGRESS', 'RESOLVED', 'REOPENED'];

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`${project.name} - Issue Tracker`} />

            <div className="space-y-8">
                {/* Title Header */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-extrabold text-white tracking-tight flex items-center gap-2">
                            <CheckSquare className="w-7 h-7 text-indigo-400" />
                            <span>Issue Tracker</span>
                        </h1>
                        <p className="text-sm text-slate-400 mt-1">
                            Track, assign, and resolve reported bugs across {project.name}.
                        </p>
                    </div>

                    {userRole === 'DEVELOPER' && (
                        <button
                            onClick={() => handleFilterChange('my_assigned_only', !filters.my_assigned_only)}
                            className={`inline-flex items-center space-x-2 text-xs font-semibold px-4 py-2.5 rounded-xl border transition-all ${
                                filters.my_assigned_only !== false 
                                    ? 'bg-amber-500/20 text-amber-300 border-amber-500/30' 
                                    : 'bg-slate-800 text-slate-300 border-slate-700'
                            }`}
                        >
                            <Code2 className="w-4 h-4" />
                            <span>My Assigned Issues Only</span>
                        </button>
                    )}
                </div>

                {/* Status Filter Tabs */}
                <div className="flex items-center space-x-2 overflow-x-auto pb-2 scrollbar-none border-b border-slate-800">
                    {statuses.map((st) => (
                        <button
                            key={st}
                            onClick={() => handleFilterChange('status', st === 'ALL' ? '' : st)}
                            className={`px-4 py-2 rounded-xl text-xs font-bold transition-all shrink-0 ${
                                (st === 'ALL' && !filters.status) || filters.status === st
                                    ? 'bg-indigo-600 text-white shadow-lg shadow-indigo-500/25'
                                    : 'bg-slate-900/60 text-slate-400 hover:text-slate-200 border border-slate-800'
                            }`}
                        >
                            {st}
                        </button>
                    ))}
                </div>

                {/* Filters Bar */}
                <div className="bg-slate-900/60 border border-slate-800 rounded-2xl p-4 flex flex-col md:flex-row items-center justify-between gap-4">
                    <div className="relative w-full md:w-80">
                        <Search className="w-4 h-4 text-slate-500 absolute left-3.5 top-3" />
                        <input
                            type="text"
                            placeholder="Search by code, title, or keyword..."
                            defaultValue={filters.search || ''}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    handleFilterChange('search', (e.target as HTMLInputElement).value);
                                }
                            }}
                            className="w-full bg-slate-950 border border-slate-800 rounded-xl pl-10 pr-4 py-2 text-xs text-slate-200"
                        />
                    </div>

                    <div className="flex flex-wrap items-center gap-3 w-full md:w-auto">
                        <select
                            value={filters.page_id || ''}
                            onChange={(e) => handleFilterChange('page_id', e.target.value)}
                            className="bg-slate-950 border border-slate-800 text-slate-300 text-xs rounded-xl px-3 py-2"
                        >
                            <option value="">All Pages</option>
                            {pages.map((p) => (
                                <option key={p.id} value={p.id}>{p.title}</option>
                            ))}
                        </select>

                        {userRole === 'ADMIN' && (
                            <select
                                value={filters.assigned_to_id || ''}
                                onChange={(e) => handleFilterChange('assigned_to_id', e.target.value)}
                                className="bg-slate-950 border border-slate-800 text-slate-300 text-xs rounded-xl px-3 py-2"
                            >
                                <option value="">All Developers</option>
                                {developers.map((d) => (
                                    <option key={d.id} value={d.id}>{d.name}</option>
                                ))}
                            </select>
                        )}
                    </div>
                </div>

                {/* Issues Table List */}
                {issues.data.length > 0 ? (
                    <div className="bg-slate-900/60 border border-slate-800 rounded-3xl overflow-hidden shadow-xl">
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-xs text-slate-300">
                                <thead className="bg-slate-950/80 text-slate-400 uppercase font-semibold text-[11px] border-b border-slate-800">
                                    <tr>
                                        <th className="py-3.5 px-4">Issue Code & Title</th>
                                        <th className="py-3.5 px-4">Page / Section</th>
                                        <th className="py-3.5 px-4">Reporter Profile</th>
                                        <th className="py-3.5 px-4">Assigned Developer</th>
                                        <th className="py-3.5 px-4">Status</th>
                                        <th className="py-3.5 px-4 text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-800/60">
                                    {issues.data.map((iss) => (
                                        <tr key={iss.id} className="hover:bg-slate-800/40 transition-colors">
                                            <td className="py-4 px-4 max-w-xs">
                                                <div className="space-y-1">
                                                    <div className="flex items-center space-x-2">
                                                        <span className="font-mono text-[10px] font-bold text-slate-400 bg-slate-950 px-2 py-0.5 rounded border border-slate-800">
                                                            {iss.issue_code}
                                                        </span>
                                                        <span className="text-[10px] text-slate-500 font-mono">
                                                            {new Date(iss.created_at).toLocaleDateString()}
                                                        </span>
                                                    </div>
                                                    <Link href={route('issues.show', iss.id)} className="font-bold text-white hover:text-indigo-400 transition-colors block line-clamp-1">
                                                        {iss.title}
                                                    </Link>
                                                </div>
                                            </td>

                                            <td className="py-4 px-4 text-slate-400">
                                                <div>
                                                    <p className="font-semibold text-slate-200">{iss.page?.title}</p>
                                                    {iss.section && (
                                                        <p className="text-[10px] text-indigo-400">{iss.section.title}</p>
                                                    )}
                                                </div>
                                            </td>

                                            <td className="py-4 px-4">
                                                <div>
                                                    <p className="font-semibold text-slate-300">{iss.reported_by?.name}</p>
                                                    <p className="text-[10px] text-slate-500">
                                                        {iss.test_profile?.device_type} • {iss.test_profile?.operating_system}
                                                    </p>
                                                </div>
                                            </td>

                                            <td className="py-4 px-4">
                                                {iss.assigned_to ? (
                                                    <span className="inline-flex items-center space-x-1.5 text-xs text-slate-200 font-medium bg-slate-950 px-2.5 py-1 rounded-lg border border-slate-800">
                                                        <Code2 className="w-3.5 h-3.5 text-amber-400" />
                                                        <span>{iss.assigned_to.name}</span>
                                                    </span>
                                                ) : (
                                                    <span className="text-[11px] text-slate-500 italic">Unassigned</span>
                                                )}
                                            </td>

                                            <td className="py-4 px-4">
                                                <span className={`px-2.5 py-1 rounded-full text-[10px] font-bold uppercase tracking-wider ${
                                                    iss.status === 'PENDING' ? 'bg-rose-500/10 text-rose-400 border border-rose-500/20' :
                                                    iss.status === 'ASSIGNED' ? 'bg-indigo-500/10 text-indigo-400 border border-indigo-500/20' :
                                                    iss.status === 'IN_PROGRESS' ? 'bg-amber-500/10 text-amber-400 border border-amber-500/20' :
                                                    iss.status === 'RESOLVED' ? 'bg-emerald-500/10 text-emerald-400 border border-emerald-500/20' :
                                                    'bg-purple-500/10 text-purple-400 border border-purple-500/20'
                                                }`}>
                                                    {iss.status}
                                                </span>
                                            </td>

                                            <td className="py-4 px-4 text-right">
                                                <div className="flex items-center justify-end space-x-2">
                                                    {userRole === 'ADMIN' && iss.status === 'PENDING' && (
                                                        <button
                                                            onClick={() => setAssigningIssue(iss)}
                                                            className="text-xs font-semibold text-indigo-400 hover:text-indigo-300 bg-indigo-500/10 px-2.5 py-1 rounded-lg border border-indigo-500/20"
                                                        >
                                                            Assign Dev
                                                        </button>
                                                    )}

                                                    {userRole === 'DEVELOPER' && iss.status === 'ASSIGNED' && (
                                                        <button
                                                            onClick={() => {
                                                                useForm({ status: 'IN_PROGRESS' }).post(route('issues.status', iss.id));
                                                            }}
                                                            className="text-xs font-semibold text-amber-400 hover:text-amber-300 bg-amber-500/10 px-2.5 py-1 rounded-lg border border-amber-500/20"
                                                        >
                                                            Start Progress
                                                        </button>
                                                    )}

                                                    {userRole === 'DEVELOPER' && (iss.status === 'IN_PROGRESS' || iss.status === 'ASSIGNED') && (
                                                        <button
                                                            onClick={() => {
                                                                useForm({ status: 'RESOLVED' }).post(route('issues.status', iss.id));
                                                            }}
                                                            className="text-xs font-semibold text-emerald-400 hover:text-emerald-300 bg-emerald-500/10 px-2.5 py-1 rounded-lg border border-emerald-500/20"
                                                        >
                                                            Mark Resolved
                                                        </button>
                                                    )}

                                                    <Link
                                                        href={route('issues.show', iss.id)}
                                                        className="p-1.5 rounded-lg text-slate-400 hover:text-white hover:bg-slate-800"
                                                    >
                                                        <ChevronRight className="w-4 h-4" />
                                                    </Link>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </div>
                ) : (
                    <div className="bg-slate-900/40 border border-slate-800 rounded-2xl p-12 text-center max-w-lg mx-auto space-y-4">
                        <CheckSquare className="w-10 h-10 text-slate-600 mx-auto" />
                        <h3 className="text-base font-bold text-white">No Issues Match Filters</h3>
                        <p className="text-xs text-slate-400">
                            Try broadening your status or keyword filters.
                        </p>
                    </div>
                )}
            </div>

            {/* Assign Modal */}
            {assigningIssue && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm">
                    <div className="bg-slate-900 border border-slate-800 w-full max-w-md rounded-2xl p-6 space-y-4">
                        <div className="flex items-center justify-between pb-3 border-b border-slate-800">
                            <h2 className="text-base font-bold text-white">Assign Issue {assigningIssue.issue_code}</h2>
                            <button onClick={() => setAssigningIssue(null)} className="text-slate-400 hover:text-white">
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <form onSubmit={submitAssign} className="space-y-4">
                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Select Developer *</label>
                                <select
                                    required
                                    value={assignData.assigned_to_id}
                                    onChange={(e) => setAssignData('assigned_to_id', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                >
                                    <option value="">Select Developer...</option>
                                    {developers.map((d) => (
                                        <option key={d.id} value={d.id}>{d.name} ({d.email})</option>
                                    ))}
                                </select>
                            </div>

                            <div className="pt-3 border-t border-slate-800 flex justify-end space-x-2">
                                <button
                                    type="button"
                                    onClick={() => setAssigningIssue(null)}
                                    className="px-4 py-2 rounded-xl text-xs font-medium text-slate-400 hover:text-white"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={assignProcessing}
                                    className="px-5 py-2 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-500 text-white"
                                >
                                    {assignProcessing ? 'Assigning...' : 'Assign Issue'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
