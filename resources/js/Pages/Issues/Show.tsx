import React, { useState } from 'react';
import { Head, useForm, Link } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { 
  CheckSquare, 
  Clock, 
  User, 
  Smartphone, 
  Globe, 
  Code2, 
  CheckCircle2, 
  RotateCcw, 
  FileText, 
  Image as ImageIcon, 
  Video, 
  History,
  X,
  ArrowLeft,
  ShieldCheck
} from 'lucide-react';

interface Attachment {
    id: number;
    file_type: string;
    file_url: string;
    file_name: string;
    file_size: number;
}

interface HistoryItem {
    id: number;
    action: string;
    old_value?: string;
    new_value?: string;
    created_at: string;
    user: { name: string };
}

interface Props {
    issue: any;
    developers: any[];
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
}

export default function Show({ issue, developers, userRole }: Props) {
    const [assignModalOpen, setAssignModalOpen] = useState(false);
    const [previewMedia, setPreviewMedia] = useState<Attachment | null>(null);

    const { data: assignData, setData: setAssignData, post: postAssign, processing: assignProcessing } = useForm({
        assigned_to_id: '',
    });

    const submitAssign = (e: React.FormEvent) => {
        e.preventDefault();
        postAssign(route('issues.assign', issue.id), {
            onSuccess: () => setAssignModalOpen(false)
        });
    };

    return (
        <AuthenticatedLayout project={issue.project} userRole={userRole}>
            <Head title={`Issue ${issue.issue_code}: ${issue.title}`} />

            <div className="space-y-8 max-w-5xl mx-auto">
                {/* Top Back Link & Action Bar */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <Link
                        href={route('projects.issues.index', issue.project_id)}
                        className="inline-flex items-center space-x-1.5 text-xs text-slate-400 hover:text-slate-200 transition-colors"
                    >
                        <ArrowLeft className="w-4 h-4" />
                        <span>Back to Issue Tracker</span>
                    </Link>

                    <div className="flex items-center space-x-2">
                        {userRole === 'ADMIN' && (
                            <button
                                onClick={() => setAssignModalOpen(true)}
                                className="inline-flex items-center space-x-1.5 bg-slate-800 hover:bg-slate-700 text-slate-200 text-xs font-semibold px-3.5 py-2 rounded-xl border border-slate-700 transition-colors"
                            >
                                <Code2 className="w-4 h-4 text-indigo-400" />
                                <span>{issue.assigned_to ? 'Reassign Developer' : 'Assign Developer'}</span>
                            </button>
                        )}

                        {userRole === 'DEVELOPER' && issue.status === 'ASSIGNED' && (
                            <button
                                onClick={() => {
                                    useForm({ status: 'IN_PROGRESS' }).post(route('issues.status', issue.id));
                                }}
                                className="inline-flex items-center space-x-1.5 bg-amber-500 hover:bg-amber-400 text-slate-950 text-xs font-bold px-4 py-2 rounded-xl shadow-lg shadow-amber-500/20"
                            >
                                <Clock className="w-4 h-4" />
                                <span>Mark In Progress</span>
                            </button>
                        )}

                        {userRole === 'DEVELOPER' && (issue.status === 'IN_PROGRESS' || issue.status === 'ASSIGNED') && (
                            <button
                                onClick={() => {
                                    useForm({ status: 'RESOLVED' }).post(route('issues.status', issue.id));
                                }}
                                className="inline-flex items-center space-x-1.5 bg-emerald-500 hover:bg-emerald-400 text-slate-950 text-xs font-bold px-4 py-2 rounded-xl shadow-lg shadow-emerald-500/20"
                            >
                                <CheckCircle2 className="w-4 h-4" />
                                <span>Mark Resolved</span>
                            </button>
                        )}

                        {(issue.status === 'RESOLVED') && (
                            <button
                                onClick={() => {
                                    if (confirm('Reopen this issue for further testing?')) {
                                        useForm().post(route('issues.reopen', issue.id));
                                    }
                                }}
                                className="inline-flex items-center space-x-1.5 bg-purple-500/20 hover:bg-purple-500/30 text-purple-300 border border-purple-500/30 text-xs font-semibold px-4 py-2 rounded-xl"
                            >
                                <RotateCcw className="w-4 h-4 text-purple-400" />
                                <span>Reopen Issue</span>
                            </button>
                        )}
                    </div>
                </div>

                {/* Main Issue Card */}
                <div className="bg-slate-900/60 border border-slate-800 rounded-3xl p-6 sm:p-8 space-y-6 shadow-xl">
                    {/* Header Spec Badges */}
                    <div className="flex flex-wrap items-center justify-between gap-4 border-b border-slate-800/60 pb-6">
                        <div className="space-y-1">
                            <div className="flex items-center space-x-3">
                                <span className="font-mono text-xs font-bold text-slate-400 bg-slate-950 px-2.5 py-1 rounded-lg border border-slate-800">
                                    {issue.issue_code}
                                </span>

                                <span className={`px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wider ${
                                    issue.status === 'PENDING' ? 'bg-rose-500/10 text-rose-400 border border-rose-500/20' :
                                    issue.status === 'ASSIGNED' ? 'bg-indigo-500/10 text-indigo-400 border border-indigo-500/20' :
                                    issue.status === 'IN_PROGRESS' ? 'bg-amber-500/10 text-amber-400 border border-amber-500/20' :
                                    issue.status === 'RESOLVED' ? 'bg-emerald-500/10 text-emerald-400 border border-emerald-500/20' :
                                    'bg-purple-500/10 text-purple-400 border border-purple-500/20'
                                }`}>
                                    {issue.status}
                                </span>
                            </div>
                            <h1 className="text-2xl font-extrabold text-white tracking-tight pt-2">{issue.title}</h1>
                        </div>

                        <div className="text-right text-xs text-slate-400 space-y-1">
                            <p>Reported: <span className="font-mono text-slate-300">{new Date(issue.created_at).toLocaleString()}</span></p>
                            {issue.resolved_at && (
                                <p className="text-emerald-400 font-semibold">Resolved: <span className="font-mono">{new Date(issue.resolved_at).toLocaleString()}</span></p>
                            )}
                        </div>
                    </div>

                    {/* Metadata Context Grid */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-4 text-xs">
                        <div className="bg-slate-950/60 border border-slate-800/80 p-3.5 rounded-2xl space-y-1">
                            <span className="text-[10px] uppercase font-bold text-slate-500">Page Context</span>
                            <p className="font-bold text-white truncate">{issue.page?.title}</p>
                            {issue.section && <p className="text-indigo-400">{issue.section.title}</p>}
                        </div>

                        <div className="bg-slate-950/60 border border-slate-800/80 p-3.5 rounded-2xl space-y-1">
                            <span className="text-[10px] uppercase font-bold text-slate-500">Reported By</span>
                            <p className="font-bold text-white truncate">{issue.reported_by?.name}</p>
                            <p className="text-slate-400">{issue.reported_by?.email}</p>
                        </div>

                        <div className="bg-slate-950/60 border border-slate-800/80 p-3.5 rounded-2xl space-y-1">
                            <span className="text-[10px] uppercase font-bold text-slate-500">Assigned Developer</span>
                            <p className="font-bold text-amber-400 truncate">{issue.assigned_to?.name || 'Unassigned'}</p>
                            <p className="text-slate-500">{issue.assigned_to?.email || 'Awaiting assignment'}</p>
                        </div>

                        <div className="bg-slate-950/60 border border-slate-800/80 p-3.5 rounded-2xl space-y-1">
                            <span className="text-[10px] uppercase font-bold text-slate-500">Environment Profile</span>
                            <p className="font-bold text-indigo-300 truncate">{issue.test_profile?.device_type}</p>
                            <p className="text-slate-400">{issue.test_profile?.operating_system} {issue.test_profile?.browser ? `• ${issue.test_profile.browser}` : ''}</p>
                        </div>
                    </div>

                    {/* Issue Description */}
                    <div className="space-y-2 pt-2">
                        <h3 className="text-xs font-bold text-slate-400 uppercase tracking-wider">Issue Description</h3>
                        <div className="bg-slate-950/40 border border-slate-800/60 rounded-2xl p-5 text-sm text-slate-200 leading-relaxed whitespace-pre-line">
                            {issue.description}
                        </div>
                    </div>

                            {/* Visual Media Attachments */}
                            {issue.attachments && issue.attachments.length > 0 && (
                                <div className="space-y-3 pt-2">
                                    <h3 className="text-xs font-bold text-slate-400 uppercase tracking-wider">
                                        Attached Screenshots & Evidence ({issue.attachments.length})
                                    </h3>

                                    <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-3">
                                        {issue.attachments.map((att: Attachment) => {
                                            const isImg = att.file_type.startsWith('image/') || /\.(jpg|jpeg|png|gif|webp|svg)$/i.test(att.file_name);
                                            return (
                                                <div
                                                    key={att.id}
                                                    onClick={() => setPreviewMedia(att)}
                                                    className="group relative bg-slate-950 border border-slate-800 rounded-xl overflow-hidden cursor-pointer hover:border-indigo-500/50 transition-colors"
                                                >
                                                    {isImg ? (
                                                        <div className="h-28 bg-slate-900 flex items-center justify-center overflow-hidden">
                                                            <img src={att.file_url} alt={att.file_name} className="w-full h-full object-cover group-hover:scale-105 transition-transform" />
                                                        </div>
                                                    ) : (
                                                        <div className="h-28 bg-slate-900 flex items-center justify-center space-x-2 text-indigo-400 group-hover:text-indigo-300">
                                                            <Video className="w-8 h-8 animate-pulse" />
                                                        </div>
                                                    )}
                                                    <div className="p-2 text-[10px] text-slate-400 truncate bg-slate-950 flex items-center justify-between">
                                                        <span className="truncate">{att.file_name}</span>
                                                        <span className="text-[9px] text-slate-500 font-mono ml-1">{(att.file_size / (1024 * 1024)).toFixed(1)}MB</span>
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}
                        </div>

                        {/* Audit History Log */}
                        <div className="bg-slate-900/60 border border-slate-800 rounded-3xl p-6 sm:p-8 space-y-4 shadow-xl">
                            <h2 className="text-base font-bold text-white flex items-center space-x-2">
                                <History className="w-5 h-5 text-indigo-400" />
                                <span>Issue Lifecycle & Audit Trail</span>
                            </h2>

                            {issue.history && issue.history.length > 0 ? (
                                <div className="relative pl-6 border-l-2 border-slate-800 space-y-6 py-2">
                                    {issue.history.map((hist: HistoryItem) => (
                                        <div key={hist.id} className="relative group">
                                            <div className="absolute -left-[31px] top-1.5 w-3 h-3 rounded-full bg-indigo-500 border-2 border-slate-900 group-hover:scale-125 transition-transform" />
                                            
                                            <div className="bg-slate-950/60 border border-slate-800/80 rounded-xl p-3 text-xs space-y-1">
                                                <div className="flex items-center justify-between text-slate-400">
                                                    <span className="font-bold text-slate-200">{hist.user?.name}</span>
                                                    <span className="font-mono text-[10px] text-slate-500">
                                                        {new Date(hist.created_at).toLocaleString()}
                                                    </span>
                                                </div>
                                                <p className="text-slate-300 font-medium">
                                                    Action: <span className="text-indigo-400 font-bold uppercase">{hist.action}</span>
                                                    {hist.old_value && hist.new_value && (
                                                        <span className="text-slate-400"> (Changed from <span className="text-slate-300 font-mono">{hist.old_value}</span> to <span className="text-emerald-400 font-mono">{hist.new_value}</span>)</span>
                                                    )}
                                                </p>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-xs text-slate-500 text-center py-2">No history recorded.</p>
                            )}
                        </div>
                    </div>

                    {/* Media Preview Modal */}
                    {previewMedia && (
                        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/90 backdrop-blur-md animate-in fade-in duration-150">
                            <div className="relative max-w-4xl w-full bg-slate-900 border border-slate-800 rounded-3xl overflow-hidden shadow-2xl p-6 space-y-4">
                                <div className="flex items-center justify-between border-b border-slate-800 pb-3">
                                    <div className="flex items-center space-x-2">
                                        <Video className="w-4 h-4 text-indigo-400" />
                                        <span className="text-sm font-bold text-white">{previewMedia.file_name}</span>
                                    </div>
                                    <button onClick={() => setPreviewMedia(null)} className="text-slate-400 hover:text-white p-1">
                                        <X className="w-5 h-5" />
                                    </button>
                                </div>

                                <div className="max-h-[75vh] flex items-center justify-center overflow-auto bg-slate-950 rounded-2xl p-2">
                                    {previewMedia.file_type.startsWith('image/') || /\.(jpg|jpeg|png|gif|webp|svg)$/i.test(previewMedia.file_name) ? (
                                        <img src={previewMedia.file_url} alt={previewMedia.file_name} className="max-h-[70vh] object-contain rounded-xl" />
                                    ) : (
                                        <video
                                            controls
                                            autoPlay
                                            preload="auto"
                                            playsInline
                                            className="max-h-[70vh] w-full max-w-3xl rounded-xl border border-slate-800 bg-black"
                                        >
                                            <source src={previewMedia.file_url} type={previewMedia.file_type || 'video/webm'} />
                                            <source src={previewMedia.file_url} type="video/webm" />
                                            <source src={previewMedia.file_url} type="video/mp4" />
                                            Your browser does not support HTML5 video playback.
                                        </video>
                                    )}
                                </div>
                            </div>
                        </div>
                    )}

            {/* Assign Modal */}
            {assignModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm">
                    <div className="bg-slate-900 border border-slate-800 w-full max-w-md rounded-2xl p-6 space-y-4">
                        <div className="flex items-center justify-between pb-3 border-b border-slate-800">
                            <h2 className="text-base font-bold text-white">Assign Issue {issue.issue_code}</h2>
                            <button onClick={() => setAssignModalOpen(false)} className="text-slate-400 hover:text-white">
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
                                    onClick={() => setAssignModalOpen(false)}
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
