import React, { useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import {
    AlertTriangle,
    ArrowLeft,
    CheckCircle2,
    FileText,
    Loader2,
    MessageSquare,
    Send,
    Trash2,
    X,
} from 'lucide-react';

interface Attachment {
    id: number;
    original_name: string;
    mime_type: string;
    file_size: number;
    url: string;
}

interface CommentItem {
    id: number;
    body: string;
    created_at: string;
    user: { id: number; name: string };
}

interface LinkedIssue {
    id: number;
    issue_code: string;
    title: string;
    status: string;
}

interface Submission {
    id: number;
    feedback: string;
    tag: 'ISSUE' | 'SUCCESS' | 'UNCLEAR';
    review_status: 'PENDING_REVIEW' | 'REVIEWED' | 'ISSUE_RAISED';
    processing_status?: 'PROCESSING' | 'READY' | 'FAILED';
    processing_error?: string | null;
    detected_screen_width?: number | null;
    detected_screen_height?: number | null;
    submitted_at: string;
    user_id: number;
    issues_count?: number;
    user: { name: string };
    reviewed_by?: { name: string } | null;
    test_profile: { name?: string | null; device_type: string; operating_system: string; browser?: string | null };
    test_path?: { name: string } | null;
    page: { title: string };
    section?: { title: string } | null;
    attachments: Attachment[];
    comments: CommentItem[];
    issues?: LinkedIssue[];
}

interface Developer {
    id: number;
    name: string;
    email: string;
}

interface Props {
    project: { id: number; slug: string; name: string };
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    currentUserId: number;
    developers?: Developer[];
    filters?: { tag?: string; review_status?: string };
    submissions: {
        data: Submission[];
        links: Array<{ url: string | null; label: string; active: boolean }>;
        current_page: number;
        last_page: number;
    };
}

const tagStyles: Record<string, { label: string; classes: string }> = {
    ISSUE: { label: 'Possible Issue', classes: 'bg-rose-500/10 text-rose-300 border-rose-500/30' },
    SUCCESS: { label: 'Success', classes: 'bg-emerald-500/10 text-emerald-300 border-emerald-500/30' },
    UNCLEAR: { label: 'Unclear', classes: 'bg-amber-500/10 text-amber-300 border-amber-500/30' },
};

const reviewStyles: Record<string, { label: string; classes: string }> = {
    PENDING_REVIEW: { label: 'Pending Review', classes: 'bg-slate-800 text-slate-300 border-slate-700' },
    REVIEWED: { label: 'Reviewed', classes: 'bg-emerald-500/10 text-emerald-300 border-emerald-500/30' },
    ISSUE_RAISED: { label: 'Issue Raised', classes: 'bg-indigo-500/10 text-indigo-300 border-indigo-500/30' },
};

export default function Submissions({
    project,
    userRole,
    currentUserId,
    developers = [],
    filters = {},
    submissions,
}: Props) {
    const isReviewer = userRole === 'ADMIN' || userRole === 'DEVELOPER';
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;
    const actionError = pageErrors.submission || pageErrors.body;

    const [previewImage, setPreviewImage] = useState<Attachment | null>(null);
    const [commentDrafts, setCommentDrafts] = useState<Record<number, string>>({});
    const [raisingFor, setRaisingFor] = useState<Submission | null>(null);

    const issueForm = useForm({
        test_submission_id: '' as number | '',
        title: '',
        description: '',
        assigned_to_id: '',
    });

    const applyFilter = (key: 'tag' | 'review_status', value: string) => {
        const nextFilters: Record<string, string> = {
            ...filters,
            [key]: value,
        };
        if (!nextFilters.tag) delete nextFilters.tag;
        if (!nextFilters.review_status) delete nextFilters.review_status;

        router.get(route('projects.submissions.index', project.slug), nextFilters, {
            preserveState: true,
            replace: true,
        });
    };

    const openRaiseIssueModal = (submission: Submission) => {
        issueForm.clearErrors();
        setRaisingFor(submission);
        issueForm.setData({
            test_submission_id: submission.id,
            title: `${submission.page.title}${submission.section ? ` (${submission.section.title})` : ''} issue`,
            description: submission.feedback,
            assigned_to_id: '',
        });
    };

    const closeRaiseIssueModal = () => {
        setRaisingFor(null);
        issueForm.clearErrors();
    };

    const submitRaiseIssue = (event: React.FormEvent) => {
        event.preventDefault();
        issueForm.post(route('issues.store'), {
            preserveScroll: true,
            onSuccess: () => {
                setRaisingFor(null);
                issueForm.reset();
            },
        });
    };

    const submitComment = (event: React.FormEvent, submissionId: number) => {
        event.preventDefault();
        const body = (commentDrafts[submissionId] ?? '').trim();
        if (!body) return;

        router.post(
            route('test-submissions.comments.store', submissionId),
            { body },
            {
                preserveScroll: true,
                onSuccess: () => setCommentDrafts((prev) => ({ ...prev, [submissionId]: '' })),
            },
        );
    };

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`${project.name} - Test Submissions`} />

            <div className="mx-auto max-w-5xl space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-extrabold text-white">
                            <FileText className="h-7 w-7 text-emerald-400" />
                            {userRole === 'TESTER' ? 'My test submissions' : 'Test submissions & review'}
                        </h1>
                        <p className="mt-1 text-sm text-slate-400">
                            {isReviewer
                                ? 'Watch tester recordings, reply with feedback, mark reviewed, or raise tracked issues.'
                                : `${project.name} · View your recordings and feedback from the project team.`}
                        </p>
                    </div>
                    <Link
                        href={route('projects.show', project.slug)}
                        className="inline-flex items-center gap-2 rounded-xl border border-slate-700 bg-slate-800 px-3 py-2 text-xs font-semibold text-slate-200 hover:bg-slate-700"
                    >
                        <ArrowLeft className="h-4 w-4" />
                        Project
                    </Link>
                </div>

                {actionError && (
                    <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-200">
                        {actionError}
                    </div>
                )}

                {/* Filter Bar */}
                <div className="flex flex-wrap items-center gap-3 rounded-2xl border border-slate-800 bg-slate-900/60 p-4 text-xs">
                    <div className="flex items-center gap-2">
                        <span className="font-semibold text-slate-400">Tag:</span>
                        {(['', 'ISSUE', 'SUCCESS', 'UNCLEAR'] as const).map((tag) => (
                            <button
                                key={tag || 'all'}
                                type="button"
                                onClick={() => applyFilter('tag', tag)}
                                className={`rounded-lg px-2.5 py-1 font-semibold transition ${
                                    (filters.tag ?? '') === tag
                                        ? 'bg-indigo-600 text-white'
                                        : 'bg-slate-950 text-slate-400 hover:text-slate-200'
                                }`}
                            >
                                {tag === '' ? 'All' : tagStyles[tag].label}
                            </button>
                        ))}
                    </div>

                    <div className="flex items-center gap-2 sm:ml-auto">
                        <span className="font-semibold text-slate-400">Review:</span>
                        <select
                            value={filters.review_status ?? ''}
                            onChange={(event) => applyFilter('review_status', event.target.value)}
                            className="rounded-lg border border-slate-800 bg-slate-950 px-3 py-1.5 text-xs text-slate-200"
                        >
                            <option value="">All statuses</option>
                            <option value="PENDING_REVIEW">Pending Review</option>
                            <option value="REVIEWED">Reviewed</option>
                            <option value="ISSUE_RAISED">Issue Raised</option>
                        </select>
                    </div>
                </div>

                {submissions.data.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-700 bg-slate-900/50 p-8 text-center text-sm text-slate-400">
                        No test submissions match your filters.
                    </div>
                ) : (
                    submissions.data.map((submission) => {
                        const tagBadge = tagStyles[submission.tag] ?? tagStyles.ISSUE;
                        const reviewBadge = reviewStyles[submission.review_status] ?? reviewStyles.PENDING_REVIEW;
                        const isProcessing = submission.processing_status === 'PROCESSING';
                        const isFailed = submission.processing_status === 'FAILED';
                        const canDelete =
                            submission.user_id === currentUserId &&
                            (submission.issues_count ?? 0) === 0 &&
                            !isProcessing;

                        return (
                            <article key={submission.id} className="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/60 p-5 shadow-xl">
                                <header className="flex flex-col gap-3 border-b border-slate-800 pb-4 sm:flex-row sm:items-start sm:justify-between">
                                    <div className="space-y-1.5">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className={`rounded-full border px-2.5 py-0.5 text-[10px] font-bold uppercase ${tagBadge.classes}`}>
                                                {tagBadge.label}
                                            </span>
                                            <span className={`rounded-full border px-2.5 py-0.5 text-[10px] font-bold uppercase ${reviewBadge.classes}`}>
                                                {reviewBadge.label}
                                            </span>
                                            {isProcessing && (
                                                <span className="inline-flex items-center gap-1 rounded-full border border-indigo-500/30 bg-indigo-500/10 px-2.5 py-0.5 text-[10px] font-bold uppercase text-indigo-300">
                                                    <Loader2 className="h-3 w-3 animate-spin" />
                                                    <span>Processing Media</span>
                                                </span>
                                            )}
                                            {isFailed && (
                                                <span className="rounded-full border border-rose-500/30 bg-rose-500/10 px-2.5 py-0.5 text-[10px] font-bold uppercase text-rose-300">
                                                    Media Failed
                                                </span>
                                            )}
                                            {submission.detected_screen_width && submission.detected_screen_height && (
                                                <span className="rounded border border-slate-800 bg-slate-950 px-2 py-0.5 font-mono text-[10px] text-slate-400">
                                                    {submission.detected_screen_width}×{submission.detected_screen_height}px
                                                </span>
                                            )}
                                        </div>
                                        <h2 className="text-sm font-bold text-white">
                                            {submission.page.title}
                                            {submission.section ? ` · ${submission.section.title}` : ''}
                                        </h2>
                                        <p className="text-xs text-slate-400">
                                            {submission.user.name} · {submission.test_path?.name ?? 'Project pages'} ·{' '}
                                            {submission.test_profile.name ||
                                                `${submission.test_profile.device_type} / ${submission.test_profile.operating_system}`}
                                        </p>
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2 text-xs text-slate-500">
                                        <time className="font-mono text-[11px]">
                                            {new Date(submission.submitted_at).toLocaleString()}
                                        </time>

                                        {isReviewer && submission.review_status === 'PENDING_REVIEW' && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.post(route('test-submissions.review', submission.id), {}, { preserveScroll: true })
                                                }
                                                className="inline-flex items-center gap-1 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-1.5 text-xs font-semibold text-emerald-300 hover:bg-emerald-500/20"
                                            >
                                                <CheckCircle2 className="h-3.5 w-3.5" />
                                                <span>Mark Reviewed</span>
                                            </button>
                                        )}

                                        {isReviewer && !isProcessing && !isFailed && (
                                            <button
                                                type="button"
                                                onClick={() => openRaiseIssueModal(submission)}
                                                className="inline-flex items-center gap-1 rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-500"
                                            >
                                                <AlertTriangle className="h-3.5 w-3.5" />
                                                <span>Raise Issue</span>
                                            </button>
                                        )}

                                        {canDelete && (
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    if (confirm('Delete this submission and its attachments?')) {
                                                        router.delete(route('test-submissions.destroy', submission.id));
                                                    }
                                                }}
                                                className="rounded-lg p-1.5 text-slate-400 hover:bg-rose-500/10 hover:text-rose-300"
                                                aria-label="Delete your submission"
                                            >
                                                <Trash2 className="h-4 w-4" />
                                            </button>
                                        )}
                                    </div>
                                </header>

                                <p className="whitespace-pre-wrap text-sm leading-relaxed text-slate-200">{submission.feedback}</p>

                                {isProcessing && (
                                    <div className="flex items-center gap-2 rounded-xl border border-indigo-500/20 bg-indigo-500/5 px-4 py-3 text-xs text-indigo-200">
                                        <Loader2 className="h-4 w-4 animate-spin text-indigo-400" />
                                        <span>Recording/screenshots are being assembled and verified in the background…</span>
                                    </div>
                                )}

                                {isFailed && submission.processing_error && (
                                    <div className="rounded-xl border border-rose-500/30 bg-rose-500/10 px-4 py-3 text-xs text-rose-200">
                                        Media processing failed: {submission.processing_error}
                                    </div>
                                )}

                                {/* Inline Video & Screenshot Playback */}
                                {submission.attachments.length > 0 && (
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        {submission.attachments.map((attachment) => {
                                            const isImage = attachment.mime_type.startsWith('image/');
                                            return (
                                                <div
                                                    key={attachment.id}
                                                    className="overflow-hidden rounded-2xl border border-slate-800 bg-slate-950/70"
                                                >
                                                    {isImage ? (
                                                        <button
                                                            type="button"
                                                            onClick={() => setPreviewImage(attachment)}
                                                            className="block w-full bg-slate-950"
                                                        >
                                                            <img
                                                                src={attachment.url}
                                                                alt={attachment.original_name}
                                                                className="max-h-64 w-full object-contain hover:opacity-90 transition"
                                                            />
                                                        </button>
                                                    ) : (
                                                        <video
                                                            controls
                                                            preload="metadata"
                                                            playsInline
                                                            className="max-h-64 w-full bg-black"
                                                        >
                                                            <source src={attachment.url} type={attachment.mime_type} />
                                                            Your browser does not support video playback.
                                                        </video>
                                                    )}
                                                    <div className="flex items-center justify-between gap-2 border-t border-slate-800 px-3 py-2 text-[11px] text-slate-400">
                                                        <span className="truncate">{attachment.original_name}</span>
                                                        <span className="shrink-0 font-mono">
                                                            {(attachment.file_size / 1024 / 1024).toFixed(1)} MB
                                                        </span>
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}

                                {/* Linked Issues (Reviewers & Developers only) */}
                                {isReviewer && submission.issues && submission.issues.length > 0 && (
                                    <div className="flex flex-wrap items-center gap-2 rounded-xl border border-indigo-500/20 bg-indigo-500/5 px-3.5 py-2.5 text-xs">
                                        <span className="font-semibold text-indigo-300">Raised Issues:</span>
                                        {submission.issues.map((iss) => (
                                            <Link
                                                key={iss.id}
                                                href={route('issues.show', iss.id)}
                                                className="inline-flex items-center gap-1.5 rounded-lg border border-indigo-500/30 bg-slate-950 px-2.5 py-1 font-semibold text-white hover:border-indigo-400"
                                            >
                                                <span className="font-mono text-[10px] text-indigo-300">{iss.issue_code}</span>
                                                <span className="truncate max-w-[200px]">{iss.title}</span>
                                                <span className="text-[10px] text-slate-400">({iss.status})</span>
                                            </Link>
                                        ))}
                                    </div>
                                )}

                                {/* Feedback Conversation Thread */}
                                <div className="space-y-3 border-t border-slate-800 pt-4">
                                    <div className="flex items-center gap-2 text-xs font-bold text-slate-300">
                                        <MessageSquare className="h-4 w-4 text-indigo-400" />
                                        <span>Feedback & Discussion ({submission.comments.length})</span>
                                    </div>

                                    {submission.comments.length > 0 && (
                                        <div className="space-y-2">
                                            {submission.comments.map((comment) => (
                                                <div
                                                    key={comment.id}
                                                    className="rounded-xl border border-slate-800/80 bg-slate-950/60 px-3.5 py-2.5 text-xs space-y-1"
                                                >
                                                    <div className="flex items-center justify-between gap-2">
                                                        <span className="font-bold text-slate-200">{comment.user.name}</span>
                                                        <span className="font-mono text-[10px] text-slate-500">
                                                            {new Date(comment.created_at).toLocaleString()}
                                                        </span>
                                                    </div>
                                                    <p className="whitespace-pre-wrap text-slate-300">{comment.body}</p>
                                                </div>
                                            ))}
                                        </div>
                                    )}

                                    <form onSubmit={(event) => submitComment(event, submission.id)} className="flex gap-2">
                                        <input
                                            type="text"
                                            maxLength={5000}
                                            placeholder={
                                                isReviewer
                                                    ? 'Send feedback or ask the tester a follow-up question...'
                                                    : 'Reply to the project team about this submission...'
                                            }
                                            value={commentDrafts[submission.id] ?? ''}
                                            onChange={(event) =>
                                                setCommentDrafts((prev) => ({ ...prev, [submission.id]: event.target.value }))
                                            }
                                            className="min-w-0 flex-1 rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2 text-xs text-slate-200"
                                        />
                                        <button
                                            type="submit"
                                            className="inline-flex shrink-0 items-center gap-1.5 rounded-xl bg-slate-800 px-3.5 py-2 text-xs font-semibold text-white hover:bg-slate-700"
                                        >
                                            <Send className="h-3.5 w-3.5" />
                                            <span>Send</span>
                                        </button>
                                    </form>
                                </div>
                            </article>
                        );
                    })
                )}

                {submissions.last_page > 1 && (
                    <nav className="flex justify-center gap-2">
                        {submissions.links.map((link, index) => (
                            <button
                                key={`${link.label}-${index}`}
                                type="button"
                                disabled={!link.url}
                                onClick={() => link.url && router.visit(link.url)}
                                className={`rounded-lg px-3 py-2 text-xs ${link.active ? 'bg-indigo-600 text-white' : 'bg-slate-800 text-slate-300'} disabled:opacity-40`}
                            >
                                {link.label.replace('&laquo;', '←').replace('&raquo;', '→').replace(/<[^>]*>/g, '')}
                            </button>
                        ))}
                    </nav>
                )}
            </div>

            {/* Image Lightbox Modal */}
            {previewImage && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/90 p-4 backdrop-blur-md">
                    <div className="relative max-w-4xl w-full rounded-3xl border border-slate-800 bg-slate-900 p-5 space-y-3">
                        <div className="flex items-center justify-between border-b border-slate-800 pb-3">
                            <span className="text-sm font-bold text-white truncate">{previewImage.original_name}</span>
                            <button type="button" onClick={() => setPreviewImage(null)} className="text-slate-400 hover:text-white p-1">
                                <X className="h-5 w-5" />
                            </button>
                        </div>
                        <div className="flex max-h-[75vh] items-center justify-center overflow-auto rounded-2xl bg-slate-950 p-2">
                            <img src={previewImage.url} alt={previewImage.original_name} className="max-h-[70vh] object-contain rounded-xl" />
                        </div>
                    </div>
                </div>
            )}

            {/* Raise Issue From Submission Modal */}
            {raisingFor && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm overflow-y-auto">
                    <div className="my-auto w-full max-w-lg rounded-3xl border border-slate-800 bg-slate-900 p-6 shadow-2xl space-y-4">
                        <div className="flex items-center justify-between border-b border-slate-800 pb-3">
                            <div>
                                <h2 className="text-base font-bold text-white">Raise Issue from Submission</h2>
                                <p className="text-xs text-slate-400">
                                    {raisingFor.page.title} · Recorded by {raisingFor.user.name}
                                </p>
                            </div>
                            <button type="button" onClick={closeRaiseIssueModal} className="text-slate-400 hover:text-white p-1">
                                <X className="h-5 w-5" />
                            </button>
                        </div>

                        <form onSubmit={submitRaiseIssue} className="space-y-4">
                            {issueForm.errors.test_submission_id && (
                                <p className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
                                    {issueForm.errors.test_submission_id}
                                </p>
                            )}
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-slate-300">Issue Title *</label>
                                <input
                                    type="text"
                                    required
                                    maxLength={255}
                                    value={issueForm.data.title}
                                    onChange={(event) => issueForm.setData('title', event.target.value)}
                                    className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                />
                                {issueForm.errors.title && <p className="mt-1 text-xs text-rose-400">{issueForm.errors.title}</p>}
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-semibold text-slate-300">Technical Description *</label>
                                <textarea
                                    rows={4}
                                    required
                                    value={issueForm.data.description}
                                    onChange={(event) => issueForm.setData('description', event.target.value)}
                                    className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                />
                                {issueForm.errors.description && (
                                    <p className="mt-1 text-xs text-rose-400">{issueForm.errors.description}</p>
                                )}
                            </div>

                            {userRole === 'ADMIN' && (
                                <div>
                                    <label className="mb-1 block text-xs font-semibold text-slate-300">
                                        Assign to Developer (Optional)
                                    </label>
                                    <select
                                        value={issueForm.data.assigned_to_id}
                                        onChange={(event) => issueForm.setData('assigned_to_id', event.target.value)}
                                        className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                    >
                                        <option value="">Leave unassigned (Pending)</option>
                                        {developers.map((dev) => (
                                            <option key={dev.id} value={dev.id}>
                                                {dev.name} ({dev.email})
                                            </option>
                                        ))}
                                    </select>
                                    {issueForm.errors.assigned_to_id && (
                                        <p className="mt-1 text-xs text-rose-400">{issueForm.errors.assigned_to_id}</p>
                                    )}
                                </div>
                            )}

                            <p className="text-[11px] text-slate-400">
                                All {raisingFor.attachments.length} recording/screenshot attachment(s) from this submission will automatically be linked on the Issue page.
                            </p>

                            <div className="flex justify-end gap-2 border-t border-slate-800 pt-3">
                                <button
                                    type="button"
                                    onClick={closeRaiseIssueModal}
                                    className="rounded-xl px-4 py-2 text-xs font-medium text-slate-400 hover:text-white"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={issueForm.processing}
                                    className="rounded-xl bg-rose-600 px-5 py-2 text-xs font-bold text-white hover:bg-rose-500 disabled:opacity-50"
                                >
                                    {issueForm.processing ? 'Raising…' : 'Raise Issue'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
