import React, { useState } from 'react';
import { Head, router, useForm, Link } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { 
  PlayCircle, 
  ChevronLeft, 
  ChevronRight, 
  Plus, 
  Globe, 
  CheckSquare, 
  HelpCircle, 
  Layers, 
  Upload, 
  X, 
  CheckCircle2, 
  AlertCircle, 
  Clock, 
  FileText,
  Image as ImageIcon
} from 'lucide-react';
import ScreenRecorder from '@/Components/ScreenRecorder';

interface Section {
    id: number;
    title: string;
    description?: string;
}

interface Issue {
    id: number;
    issue_code: string;
    title: string;
    description: string;
    status: 'PENDING' | 'ASSIGNED' | 'IN_PROGRESS' | 'RESOLVED' | 'REOPENED';
    section?: Section;
    attachments: any[];
}

interface PageProgress {
    current_index: number;
    total_pages: number;
    previous_page_id?: number;
    next_page_id?: number;
    is_first: boolean;
    is_last: boolean;
}

interface Props {
    session: any;
    project: any;
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    currentPage: any;
    issues: Issue[];
    pageProgress: PageProgress;
    submissionLimits: {
        max_attachments: number;
        max_attachment_size_mb: number;
    };
}

export default function Runner({ session, project, userRole, currentPage, issues, pageProgress, submissionLimits }: Props) {
    const [reportIssueModalOpen, setReportIssueModalOpen] = useState(false);
    const [submissionModalOpen, setSubmissionModalOpen] = useState(false);

    const { data, setData, post, processing, errors, reset } = useForm({
        project_id: project.id,
        page_id: currentPage.id,
        section_id: '',
        test_session_id: session.id,
        test_profile_id: session.test_profile_id,
        title: '',
        description: '',
        attachments: [] as File[],
    });
    const {
        data: submissionData,
        setData: setSubmissionData,
        post: postSubmission,
        processing: submissionProcessing,
        errors: submissionErrors,
        reset: resetSubmission,
    } = useForm({
        feedback: '',
        section_id: '',
        attachments: [] as File[],
    });

    const submitReportIssue = (e: React.FormEvent) => {
        e.preventDefault();
        post(route('issues.store'), {
            forceFormData: true,
            onSuccess: () => {
                setReportIssueModalOpen(false);
                reset('title', 'description', 'section_id', 'attachments');
            }
        });
    };

    const submitFeedback = (event: React.FormEvent) => {
        event.preventDefault();
        postSubmission(route('test-submissions.store', session.id), {
            forceFormData: true,
            onSuccess: () => {
                setSubmissionModalOpen(false);
                resetSubmission();
            },
        });
    };

    const discardFeedback = () => {
        if (submissionData.feedback || submissionData.attachments.length > 0) {
            if (!confirm('Discard this feedback and its local attachments?')) {
                return;
            }
        }

        resetSubmission();
        setSubmissionModalOpen(false);
    };

    const progressPercentage = Math.round((pageProgress.current_index / pageProgress.total_pages) * 100);

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`Testing Page ${pageProgress.current_index}/${pageProgress.total_pages}: ${currentPage.title}`} />

            <div className="space-y-6 pb-24 max-w-5xl mx-auto">
                {/* Session Top Bar & Progress Bar */}
                <div className="bg-slate-900/80 border border-slate-800 rounded-3xl p-6 space-y-4 shadow-xl">
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div className="space-y-1">
                            <div className="flex items-center space-x-2">
                                <span className="text-[11px] font-bold uppercase tracking-wider text-indigo-400 bg-indigo-500/10 px-2.5 py-0.5 rounded-md border border-indigo-500/20">
                                    PAGE {pageProgress.current_index} OF {pageProgress.total_pages}
                                </span>
                                <span className="text-xs text-slate-400">
                                    Profile: {session.test_profile?.device_type} ({session.test_profile?.operating_system})
                                </span>
                            </div>
                            <h1 className="text-2xl font-extrabold text-white tracking-tight">{currentPage.title}</h1>
                        </div>

                        <div className="flex items-center space-x-3">
                            {currentPage.url && (
                                <a
                                    href={currentPage.url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex items-center space-x-1.5 bg-slate-800 hover:bg-slate-700 text-slate-200 text-xs font-semibold px-3.5 py-2 rounded-xl border border-slate-700 transition-colors"
                                >
                                    <Globe className="w-3.5 h-3.5 text-indigo-400" />
                                    <span>Open Target Page</span>
                                </a>
                            )}

                            <button
                                onClick={() => {
                                    if (confirm('Complete and finish this test session?')) {
                                        router.post(route('test-sessions.complete', session.id));
                                    }
                                }}
                                className="inline-flex items-center space-x-1.5 bg-emerald-500/10 hover:bg-emerald-500/20 text-emerald-300 border border-emerald-500/30 text-xs font-semibold px-3.5 py-2 rounded-xl transition-colors"
                            >
                                <CheckCircle2 className="w-3.5 h-3.5" />
                                <span>Complete Session</span>
                            </button>
                        </div>
                    </div>

                    {/* Progress Bar */}
                    <div className="space-y-1.5 pt-2">
                        <div className="flex justify-between text-[11px] font-semibold text-slate-400">
                            <span>Testing Progress</span>
                            <span>{progressPercentage}% Completed</span>
                        </div>
                        <div className="w-full h-2 bg-slate-950 rounded-full overflow-hidden">
                            <div
                                className="h-full bg-gradient-to-r from-indigo-500 to-purple-500 transition-all duration-300 rounded-full"
                                style={{ width: `${progressPercentage}%` }}
                            />
                        </div>
                    </div>
                </div>

                {/* Page Details & Instructions */}
                <div className="bg-slate-900/60 border border-slate-800 rounded-3xl p-6 sm:p-8 space-y-6">
                    {currentPage.description && (
                        <p className="text-sm text-slate-300 leading-relaxed">{currentPage.description}</p>
                    )}

                    {/* Testing Instructions Callout */}
                    {currentPage.instructions ? (
                        <div className="bg-indigo-500/10 border border-indigo-500/20 rounded-2xl p-5 text-xs space-y-2">
                            <div className="flex items-center space-x-2 text-indigo-300 font-bold text-sm">
                                <HelpCircle className="w-4 h-4 text-indigo-400" />
                                <span>Testing Instructions</span>
                            </div>
                            <p className="text-slate-200 leading-relaxed">{currentPage.instructions}</p>
                        </div>
                    ) : (
                        <div className="bg-slate-950/40 border border-slate-800/60 rounded-2xl p-4 text-xs text-slate-400">
                            Perform general usability and visual layout inspection on this page.
                        </div>
                    )}

                    {/* Sub-sections Breakdown */}
                    {currentPage.sections && currentPage.sections.length > 0 && (
                        <div className="space-y-3 pt-2">
                            <h3 className="text-xs font-bold text-slate-400 uppercase tracking-wider flex items-center space-x-1.5">
                                <Layers className="w-4 h-4 text-indigo-400" />
                                <span>Sections to Check ({currentPage.sections.length})</span>
                            </h3>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                {currentPage.sections.map((sec: any) => (
                                    <div key={sec.id} className="bg-slate-950/60 border border-slate-800/60 rounded-xl p-3.5 space-y-1">
                                        <h4 className="text-xs font-bold text-white">{sec.title}</h4>
                                        {sec.description && (
                                            <p className="text-[11px] text-slate-400">{sec.description}</p>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </div>

                {/* Reported Issues on This Page */}
                <div className="bg-slate-900/60 border border-slate-800 rounded-3xl p-6 space-y-4">
                    <div className="flex items-center justify-between">
                        <h2 className="text-base font-bold text-white flex items-center space-x-2">
                            <CheckSquare className="w-5 h-5 text-indigo-400" />
                            <span>Reported Issues on this Page ({issues.length})</span>
                        </h2>

                        <button
                            type="button"
                            onClick={() => setSubmissionModalOpen(true)}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-3.5 py-2 text-xs font-semibold text-emerald-300 transition-colors hover:bg-emerald-500/20"
                        >
                            <FileText className="h-3.5 w-3.5" />
                            <span>Submit Feedback</span>
                        </button>

                        <button
                            onClick={() => setReportIssueModalOpen(true)}
                            className="inline-flex items-center space-x-1.5 bg-rose-500 hover:bg-rose-400 text-white font-semibold text-xs px-3.5 py-2 rounded-xl shadow-lg shadow-rose-500/20 transition-all"
                        >
                            <Plus className="w-4 h-4" />
                            <span>Report New Issue</span>
                        </button>
                    </div>

                    {issues.length > 0 ? (
                        <div className="space-y-3">
                            {issues.map((iss) => (
                                <div key={iss.id} className="bg-slate-950/60 border border-slate-800/80 rounded-2xl p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                    <div className="space-y-1">
                                        <div className="flex items-center space-x-2">
                                            <span className="font-mono text-[10px] font-bold text-slate-400 bg-slate-900 px-2 py-0.5 rounded border border-slate-800">
                                                {iss.issue_code}
                                            </span>
                                            {iss.section && (
                                                <span className="text-[10px] text-slate-400 bg-indigo-500/10 px-2 py-0.5 rounded text-indigo-300">
                                                    Section: {iss.section.title}
                                                </span>
                                            )}
                                        </div>
                                        <h4 className="text-xs font-bold text-white">{iss.title}</h4>
                                        <p className="text-xs text-slate-400 line-clamp-1">{iss.description}</p>
                                    </div>

                                    <div className="flex items-center space-x-3 shrink-0 self-end sm:self-center">
                                        <span className={`px-2.5 py-1 rounded-full text-[10px] font-bold uppercase tracking-wider ${
                                            iss.status === 'PENDING' ? 'bg-rose-500/10 text-rose-400 border border-rose-500/20' :
                                            iss.status === 'ASSIGNED' ? 'bg-indigo-500/10 text-indigo-400 border border-indigo-500/20' :
                                            iss.status === 'IN_PROGRESS' ? 'bg-amber-500/10 text-amber-400 border border-amber-500/20' :
                                            'bg-emerald-500/10 text-emerald-400 border border-emerald-500/20'
                                        }`}>
                                            {iss.status}
                                        </span>

                                        <Link
                                            href={route('issues.show', iss.id)}
                                            className="text-xs text-indigo-400 hover:underline font-semibold"
                                        >
                                            Details &rarr;
                                        </Link>
                                    </div>
                                </div>
                            ))}
                        </div>
                    ) : (
                        <p className="text-xs text-slate-500 text-center py-4">No issues reported on this page yet.</p>
                    )}
                </div>
            </div>

            {/* Bottom Sticky Action Bar */}
            <div className="fixed bottom-0 left-0 right-0 z-40 bg-slate-900/90 backdrop-blur-md border-t border-slate-800 py-3 px-4 shadow-2xl">
                <div className="max-w-5xl mx-auto flex items-center justify-between">
                    <button
                        onClick={() => {
                            if (pageProgress.previous_page_id) {
                                router.post(route('test-sessions.navigate', session.id), { page_id: pageProgress.previous_page_id });
                            }
                        }}
                        disabled={pageProgress.is_first}
                        className="inline-flex items-center space-x-1.5 bg-slate-800 hover:bg-slate-700 disabled:opacity-40 disabled:pointer-events-none text-slate-200 font-semibold text-xs px-4 py-2.5 rounded-xl border border-slate-700 transition-colors"
                    >
                        <ChevronLeft className="w-4 h-4" />
                        <span>Previous Page</span>
                    </button>

                    <button
                        onClick={() => {
                            if (pageProgress.next_page_id) {
                                router.post(route('test-sessions.navigate', session.id), { page_id: pageProgress.next_page_id });
                            }
                        }}
                        disabled={pageProgress.is_last}
                        className="inline-flex items-center space-x-1.5 bg-indigo-600 hover:bg-indigo-500 disabled:opacity-40 disabled:pointer-events-none text-white font-semibold text-xs px-4 py-2.5 rounded-xl shadow-lg shadow-indigo-500/25 transition-colors"
                    >
                        <span>Next Page</span>
                        <ChevronRight className="w-4 h-4" />
                    </button>
                </div>
            </div>

            {submissionModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-950/80 p-4 backdrop-blur-md">
                    <div className="my-auto flex max-h-[90vh] w-full max-w-xl flex-col rounded-3xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-slate-800 pb-3">
                            <div>
                                <h2 className="text-base font-bold text-white">Submit test feedback</h2>
                                <p className="mt-1 text-xs text-slate-400">{currentPage.title} · {session.test_profile?.device_type}</p>
                            </div>
                            <button type="button" onClick={discardFeedback} className="rounded-lg p-1 text-slate-400 hover:text-white" aria-label="Discard feedback">
                                <X className="h-5 w-5" />
                            </button>
                        </div>

                        <form onSubmit={submitFeedback} className="flex-1 space-y-4 overflow-y-auto py-4">
                            <div>
                                <label htmlFor="test-feedback" className="mb-1 block text-xs font-semibold text-slate-300">What did you observe?</label>
                                <textarea
                                    id="test-feedback"
                                    value={submissionData.feedback}
                                    onChange={(event) => setSubmissionData('feedback', event.target.value)}
                                    required
                                    maxLength={10000}
                                    rows={5}
                                    placeholder="Describe what you tried, what happened, and what you expected."
                                    className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                />
                                {submissionErrors.feedback && <p className="mt-1 text-xs text-rose-400">{submissionErrors.feedback}</p>}
                            </div>

                            {currentPage.sections?.length > 0 && (
                                <div>
                                    <label htmlFor="test-feedback-section" className="mb-1 block text-xs font-semibold text-slate-300">Section (optional)</label>
                                    <select
                                        id="test-feedback-section"
                                        value={submissionData.section_id}
                                        onChange={(event) => setSubmissionData('section_id', event.target.value)}
                                        className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                    >
                                        <option value="">Entire page</option>
                                        {currentPage.sections.map((section: Section) => (
                                            <option key={section.id} value={section.id}>{section.title}</option>
                                        ))}
                                    </select>
                                    {submissionErrors.section_id && <p className="mt-1 text-xs text-rose-400">{submissionErrors.section_id}</p>}
                                </div>
                            )}

                            {currentPage.capture_preference !== 'screenshots' && (
                                <div className="space-y-2">
                                    <p className="text-xs font-semibold text-slate-300">Video capture (your browser will ask you to choose a tab or screen)</p>
                                    <p className="text-[11px] text-slate-400">Open the target page in its tab first, then choose that tab in the browser picker. Recording and audio permissions are always under your control.</p>
                                    <ScreenRecorder
                                        onRecordingComplete={(file) => setSubmissionData('attachments', [...submissionData.attachments, file])}
                                        onClearRecording={() => setSubmissionData('attachments', submissionData.attachments.filter((file) => !file.name.startsWith('screen-recording-')))}
                                    />
                                </div>
                            )}

                            <div>
                                <label htmlFor="test-feedback-files" className="mb-1 block text-xs font-semibold text-slate-300">
                                    {currentPage.capture_preference === 'screenshots' ? 'Attach screenshots' : 'Add screenshots or video files'}
                                </label>
                                <input
                                    id="test-feedback-files"
                                    type="file"
                                    multiple
                                    accept={currentPage.capture_preference === 'screenshots' ? 'image/*' : 'image/*,video/mp4,video/webm,video/quicktime'}
                                    onChange={(event) => {
                                        if (event.target.files) {
                                            setSubmissionData('attachments', [...submissionData.attachments, ...Array.from(event.target.files)]);
                                        }
                                    }}
                                    className="w-full cursor-pointer rounded-xl border border-slate-800 bg-slate-950 text-xs text-slate-400 file:mr-4 file:rounded-l-xl file:border-0 file:bg-slate-800 file:px-4 file:py-2 file:text-xs file:font-semibold file:text-slate-200 hover:file:bg-slate-700"
                                />
                                {submissionErrors.attachments && <p className="mt-1 text-xs text-rose-400">{submissionErrors.attachments}</p>}
                                {Object.entries(submissionErrors).filter(([field]) => field.startsWith('attachments.')).map(([field, message]) => (
                                    <p key={field} className="mt-1 text-xs text-rose-400">{message}</p>
                                ))}
                                <p className="mt-1 text-[11px] text-slate-500">
                                    {submissionData.attachments.length} attachment(s) selected. At least one file is required; maximum {submissionLimits.max_attachments} files, {submissionLimits.max_attachment_size_mb} MB each.
                                </p>
                            </div>

                            <div className="sticky bottom-0 flex justify-end gap-2 border-t border-slate-800 bg-slate-900 pt-3">
                                <button type="button" onClick={discardFeedback} className="rounded-xl px-4 py-2.5 text-xs font-medium text-slate-400 hover:text-white">Discard</button>
                                <button
                                    type="submit"
                                    disabled={submissionProcessing}
                                    className="rounded-xl bg-emerald-600 px-5 py-2.5 text-xs font-bold text-white hover:bg-emerald-500 disabled:opacity-50"
                                >
                                    {submissionProcessing ? 'Submitting…' : 'Submit feedback'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Report Issue Modal */}
            {reportIssueModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-md animate-in fade-in duration-150 overflow-y-auto">
                    <div className="bg-slate-900 border border-slate-800 w-full max-w-lg rounded-3xl p-6 shadow-2xl max-h-[85vh] flex flex-col my-auto">
                        
                        {/* Sticky Header */}
                        <div className="flex items-center justify-between pb-3 border-b border-slate-800 shrink-0">
                            <h2 className="text-base font-bold text-white flex items-center space-x-2">
                                <Plus className="w-5 h-5 text-rose-400" />
                                <span>Report Bug / Issue on {currentPage.title}</span>
                            </h2>
                            <button onClick={() => setReportIssueModalOpen(false)} className="text-slate-400 hover:text-white p-1">
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        {/* Scrollable Form Content Body */}
                        <form onSubmit={submitReportIssue} className="flex-1 overflow-y-auto py-4 space-y-4 pr-1">
                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Issue Title *</label>
                                <input
                                    type="text"
                                    required
                                    placeholder="e.g. Submit button not responding on mobile"
                                    value={data.title}
                                    onChange={(e) => setData('title', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-sm text-slate-200"
                                />
                                {errors.title && <p className="text-rose-400 text-xs mt-1">{errors.title}</p>}
                            </div>

                            {currentPage.sections && currentPage.sections.length > 0 && (
                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">Target Section (Optional)</label>
                                    <select
                                        value={data.section_id}
                                        onChange={(e) => setData('section_id', e.target.value)}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-sm text-slate-200"
                                    >
                                        <option value="">Entire Page</option>
                                        {currentPage.sections.map((sec: any) => (
                                            <option key={sec.id} value={sec.id}>{sec.title}</option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Detailed Description *</label>
                                <textarea
                                    rows={4}
                                    required
                                    placeholder="Describe the bug, steps to reproduce, or expected vs actual behavior..."
                                    value={data.description}
                                    onChange={(e) => setData('description', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2.5 text-sm text-slate-200"
                                />
                                {errors.description && <p className="text-rose-400 text-xs mt-1">{errors.description}</p>}
                            </div>

                            {/* Screen Recorder Integration */}
                            {currentPage.capture_preference !== 'screenshots' && <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1.5">
                                    Option 1: Record Screen & Audio Demo
                                </label>
                                <ScreenRecorder
                                    onRecordingComplete={(recordedFile) => {
                                        setData('attachments', [...data.attachments, recordedFile]);
                                    }}
                                    onClearRecording={() => {
                                        setData('attachments', data.attachments.filter(f => !f.name.startsWith('screen-recording-')));
                                    }}
                                />
                            </div>}

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">
                                    Option 2: Upload Screenshots or Manual Files
                                </label>
                                <input
                                    type="file"
                                    multiple
                                    accept={currentPage.capture_preference === 'screenshots' ? 'image/*' : 'image/*,video/*'}
                                    onChange={(e) => {
                                        if (e.target.files) {
                                            const existingRecordings = data.attachments.filter(f => f.name.startsWith('screen-recording-'));
                                            setData('attachments', [...existingRecordings, ...Array.from(e.target.files)]);
                                        }
                                    }}
                                    className="w-full bg-slate-950 border border-slate-800 text-slate-400 text-xs rounded-xl file:mr-4 file:py-2 file:px-4 file:rounded-l-xl file:border-0 file:text-xs file:font-semibold file:bg-slate-800 file:text-slate-200 hover:file:bg-slate-700 cursor-pointer"
                                />
                            </div>

                            {Object.keys(errors).length > 0 && (
                                <div className="p-3 bg-rose-500/10 border border-rose-500/20 rounded-xl text-rose-300 text-xs space-y-1">
                                    <p className="font-bold">Form Validation Errors:</p>
                                    {Object.entries(errors).map(([key, err]) => (
                                        <p key={key}>• {err}</p>
                                    ))}
                                </div>
                            )}

                            {/* Sticky Footer with Submit Button */}
                            <div className="pt-3 border-t border-slate-800 flex items-center justify-between shrink-0 sticky bottom-0 bg-slate-900 z-10">
                                <span className="text-[11px] text-slate-400">
                                    {data.attachments.length > 0 ? `${data.attachments.length} file(s) attached` : 'No files attached'}
                                </span>
                                <div className="flex items-center space-x-2">
                                    <button
                                        type="button"
                                        onClick={() => setReportIssueModalOpen(false)}
                                        className="px-4 py-2.5 rounded-xl text-xs font-medium text-slate-400 hover:text-white hover:bg-slate-800 transition-colors"
                                    >
                                        Cancel
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={processing}
                                        className="px-6 py-2.5 rounded-xl text-xs font-bold bg-rose-600 hover:bg-rose-500 disabled:opacity-50 text-white shadow-lg shadow-rose-500/25 transition-all"
                                    >
                                        {processing ? 'Submitting Issue...' : 'Submit Issue'}
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
