import React, { useEffect, useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import {
    ChevronLeft,
    ChevronRight,
    Globe,
    HelpCircle,
    Layers,
    X,
    CheckCircle2,
    FileText,
    KeyRound,
    Copy,
    Check,
    Trash2,
    Camera,
} from 'lucide-react';
import ScreenRecorder from '@/Components/ScreenRecorder';

interface Section {
    id: number;
    title: string;
    description?: string;
    features?: string;
}

interface SubmissionItem {
    id: number;
    feedback: string;
    tag: 'ISSUE' | 'SUCCESS' | 'UNCLEAR';
    submitted_at: string;
    section?: Section | null;
    attachments: Array<{
        id: number;
        original_name: string;
        mime_type: string;
        url: string;
    }>;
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
    submissions: SubmissionItem[];
    pageProgress: PageProgress;
    submissionLimits: {
        max_attachments: number;
        max_attachment_size_mb: number;
    };
}

const tagBadges: Record<string, { label: string; classes: string }> = {
    ISSUE: { label: 'Possible Issue', classes: 'bg-rose-500/10 text-rose-300 border-rose-500/30' },
    SUCCESS: { label: 'Success', classes: 'bg-emerald-500/10 text-emerald-300 border-emerald-500/30' },
    UNCLEAR: { label: 'Unclear', classes: 'bg-amber-500/10 text-amber-300 border-amber-500/30' },
};

export default function Runner({
    session,
    project,
    userRole,
    currentPage,
    submissions,
    pageProgress,
    submissionLimits,
}: Props) {
    const [submissionModalOpen, setSubmissionModalOpen] = useState(false);
    const [copiedField, setCopiedField] = useState<string | null>(null);
    const [screenshotError, setScreenshotError] = useState<string | null>(null);
    const [capturingScreenshot, setCapturingScreenshot] = useState(false);
    const [recorderResetKey, setRecorderResetKey] = useState(0);

    const {
        data: submissionData,
        setData: setSubmissionData,
        post: postSubmission,
        processing: submissionProcessing,
        errors: submissionErrors,
        reset: resetSubmission,
        clearErrors: clearSubmissionErrors,
    } = useForm({
        feedback: '',
        tag: 'ISSUE' as 'ISSUE' | 'SUCCESS' | 'UNCLEAR',
        section_id: '',
        attachments: [] as File[],
    });

    useEffect(() => {
        resetSubmission();
        clearSubmissionErrors();
        setScreenshotError(null);
        setSubmissionModalOpen(false);
    }, [currentPage.id]);

    const appendAttachments = (incoming: File[]) => {
        if (incoming.length === 0) {
            return;
        }
        setSubmissionData((prev) => ({
            ...prev,
            attachments: [...prev.attachments, ...incoming],
        }));
    };

    const captureScreenshot = async () => {
        setScreenshotError(null);
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getDisplayMedia !== 'function') {
            setScreenshotError('Live screenshot capture requires HTTPS or localhost. You can still upload or paste an image.');
            return;
        }

        setCapturingScreenshot(true);
        let stream: MediaStream | null = null;
        try {
            stream = await navigator.mediaDevices.getDisplayMedia({
                video: { width: { ideal: 1920 }, height: { ideal: 1080 } },
                audio: false,
            });
            const video = document.createElement('video');
            video.srcObject = stream;
            video.muted = true;
            await new Promise<void>((resolve, reject) => {
                video.onloadedmetadata = () => {
                    video.play().then(() => resolve()).catch(reject);
                };
                video.onerror = () => reject(new Error('Could not read display frame.'));
            });
            await new Promise((resolve) => requestAnimationFrame(() => resolve(undefined)));

            const width = video.videoWidth || 1280;
            const height = video.videoHeight || 720;
            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const ctx = canvas.getContext('2d');
            if (!ctx) {
                throw new Error('Could not initialize canvas for screenshot.');
            }
            ctx.drawImage(video, 0, 0, width, height);

            const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/png'));
            if (!blob) {
                throw new Error('Could not encode captured screenshot.');
            }

            const file = new File([blob], `screenshot-${Date.now()}.png`, { type: 'image/png' });
            appendAttachments([file]);
        } catch (err: unknown) {
            if (err instanceof DOMException && err.name === 'NotAllowedError') {
                setScreenshotError('Screen capture was canceled.');
            } else {
                setScreenshotError(err instanceof Error ? err.message : 'Screenshot capture failed.');
            }
        } finally {
            stream?.getTracks().forEach((track) => track.stop());
            setCapturingScreenshot(false);
        }
    };

    const handleModalPaste = (event: React.ClipboardEvent) => {
        const items = event.clipboardData?.items;
        if (!items) {
            return;
        }
        const pastedImages: File[] = [];
        for (const item of Array.from(items)) {
            if (item.kind === 'file' && ['image/png', 'image/jpeg', 'image/webp'].includes(item.type)) {
                const raw = item.getAsFile();
                if (raw) {
                    const ext = item.type === 'image/jpeg' ? 'jpg' : item.type === 'image/webp' ? 'webp' : 'png';
                    pastedImages.push(new File([raw], `pasted-screenshot-${Date.now()}.${ext}`, { type: item.type }));
                }
            }
        }
        if (pastedImages.length > 0) {
            appendAttachments(pastedImages);
            setScreenshotError(null);
        }
    };

    const submitFeedback = (event: React.FormEvent) => {
        event.preventDefault();
        postSubmission(route('test-submissions.store', session.id), {
            forceFormData: true,
            onSuccess: () => {
                setSubmissionModalOpen(false);
                resetSubmission();
                clearSubmissionErrors();
                setScreenshotError(null);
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
        clearSubmissionErrors();
        setScreenshotError(null);
        setSubmissionModalOpen(false);
    };

    const copyText = (field: string, value: string) => {
        void navigator.clipboard?.writeText(value);
        setCopiedField(field);
        setTimeout(() => setCopiedField(null), 1500);
    };

    const progressPercentage = Math.round((pageProgress.current_index / pageProgress.total_pages) * 100);
    const credentials = session.test_profile?.test_credentials as
        | { email?: string; password?: string; notes?: string }
        | null
        | undefined;

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`Testing Page ${pageProgress.current_index}/${pageProgress.total_pages}: ${currentPage.title}`} />

            <div className="space-y-6 pb-24 max-w-5xl mx-auto">
                {/* Session Top Bar & Progress Bar */}
                <div className="bg-slate-900/80 border border-slate-800 rounded-3xl p-6 space-y-4 shadow-xl">
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                        <div className="space-y-1">
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="text-[11px] font-bold uppercase tracking-wider text-indigo-400 bg-indigo-500/10 px-2.5 py-0.5 rounded-md border border-indigo-500/20">
                                    PAGE {pageProgress.current_index} OF {pageProgress.total_pages}
                                </span>
                                <span className="text-xs text-slate-400">
                                    Profile: {session.test_profile?.name || `${session.test_profile?.device_type} (${session.test_profile?.operating_system})`}
                                </span>
                                {session.detected_screen_width && session.detected_screen_height && (
                                    <span className="text-[11px] font-mono text-slate-400 bg-slate-950 px-2 py-0.5 rounded border border-slate-800">
                                        {session.detected_screen_width}×{session.detected_screen_height}px
                                    </span>
                                )}
                            </div>
                            <h1 className="text-2xl font-extrabold text-white tracking-tight">{currentPage.title}</h1>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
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
                                type="button"
                                onClick={() => {
                                    if (confirm('Discard this test session?')) {
                                        router.post(route('test-sessions.abandon', session.id));
                                    }
                                }}
                                className="inline-flex items-center space-x-1.5 bg-rose-500/10 hover:bg-rose-500/20 text-rose-300 border border-rose-500/30 text-xs font-semibold px-3.5 py-2 rounded-xl transition-colors"
                            >
                                <X className="w-3.5 h-3.5" />
                                <span>Discard Session</span>
                            </button>

                            <button
                                type="button"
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

                {/* Test Account Credentials Panel */}
                {credentials && (credentials.email || credentials.password || credentials.notes) && (
                    <div className="rounded-3xl border border-amber-500/25 bg-amber-500/5 p-5 space-y-3">
                        <div className="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-amber-300">
                            <KeyRound className="h-4 w-4" />
                            <span>Test Account Credentials for This Profile</span>
                        </div>
                        <div className="grid gap-3 sm:grid-cols-2 text-xs">
                            {credentials.email && (
                                <div className="flex items-center justify-between gap-2 rounded-xl border border-slate-800 bg-slate-950/70 px-3.5 py-2.5">
                                    <div className="min-w-0">
                                        <span className="block text-[10px] uppercase text-slate-500">Email / Username</span>
                                        <span className="font-mono text-slate-200 truncate block">{credentials.email}</span>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => copyText('email', credentials.email!)}
                                        className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-800 hover:text-white"
                                        aria-label="Copy test email"
                                    >
                                        {copiedField === 'email' ? <Check className="h-3.5 w-3.5 text-emerald-400" /> : <Copy className="h-3.5 w-3.5" />}
                                    </button>
                                </div>
                            )}
                            {credentials.password && (
                                <div className="flex items-center justify-between gap-2 rounded-xl border border-slate-800 bg-slate-950/70 px-3.5 py-2.5">
                                    <div className="min-w-0">
                                        <span className="block text-[10px] uppercase text-slate-500">Password</span>
                                        <span className="font-mono text-slate-200 truncate block">{credentials.password}</span>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => copyText('password', credentials.password!)}
                                        className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-800 hover:text-white"
                                        aria-label="Copy test password"
                                    >
                                        {copiedField === 'password' ? <Check className="h-3.5 w-3.5 text-emerald-400" /> : <Copy className="h-3.5 w-3.5" />}
                                    </button>
                                </div>
                            )}
                        </div>
                        {credentials.notes && <p className="text-xs text-slate-300">{credentials.notes}</p>}
                    </div>
                )}

                {/* Page Details & Instructions */}
                <div className="bg-slate-900/60 border border-slate-800 rounded-3xl p-6 sm:p-8 space-y-6">
                    {currentPage.description && (
                        <p className="text-sm text-slate-300 leading-relaxed">{currentPage.description}</p>
                    )}

                    {currentPage.instructions ? (
                        <div className="bg-indigo-500/10 border border-indigo-500/20 rounded-2xl p-5 text-xs space-y-2">
                            <div className="flex items-center space-x-2 text-indigo-300 font-bold text-sm">
                                <HelpCircle className="w-4 h-4 text-indigo-400" />
                                <span>Testing Instructions</span>
                            </div>
                            <p className="text-slate-200 leading-relaxed whitespace-pre-line">{currentPage.instructions}</p>
                        </div>
                    ) : (
                        <div className="bg-slate-950/40 border border-slate-800/60 rounded-2xl p-4 text-xs text-slate-400">
                            Perform general usability and visual layout inspection on this page.
                        </div>
                    )}

                    {currentPage.features && (
                        <div className="bg-emerald-500/10 border border-emerald-500/20 rounded-2xl p-5 text-xs space-y-2">
                            <div className="font-bold text-sm text-emerald-300">Features to Discover</div>
                            <p className="text-slate-200 leading-relaxed whitespace-pre-line">{currentPage.features}</p>
                        </div>
                    )}

                    {currentPage.sections && currentPage.sections.length > 0 && (
                        <div className="space-y-3 pt-2">
                            <h3 className="text-xs font-bold text-slate-400 uppercase tracking-wider flex items-center space-x-1.5">
                                <Layers className="w-4 h-4 text-indigo-400" />
                                <span>Sections to Check ({currentPage.sections.length})</span>
                            </h3>

                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                {currentPage.sections.map((sec: Section) => (
                                    <div key={sec.id} className="bg-slate-950/60 border border-slate-800/60 rounded-xl p-3.5 space-y-1">
                                        <h4 className="text-xs font-bold text-white">{sec.title}</h4>
                                        {sec.description && <p className="text-[11px] text-slate-400">{sec.description}</p>}
                                        {sec.features && <p className="text-[11px] text-emerald-300 pt-1">{sec.features}</p>}
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </div>

                {/* Tester's Submissions on This Page */}
                <div className="bg-slate-900/60 border border-slate-800 rounded-3xl p-6 space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="text-base font-bold text-white flex items-center space-x-2">
                            <FileText className="w-5 h-5 text-emerald-400" />
                            <span>Your Submissions on this Page ({submissions.length})</span>
                        </h2>

                        <button
                            type="button"
                            onClick={() => setSubmissionModalOpen(true)}
                            className="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-emerald-500/20 transition-colors hover:bg-emerald-500"
                        >
                            <FileText className="h-4 w-4" />
                            <span>Record & Submit Feedback</span>
                        </button>
                    </div>

                    {submissions.length > 0 ? (
                        <div className="space-y-3">
                            {submissions.map((sub) => {
                                const badge = tagBadges[sub.tag] ?? tagBadges.ISSUE;
                                return (
                                    <div key={sub.id} className="rounded-2xl border border-slate-800/80 bg-slate-950/60 p-4 space-y-2">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex items-center gap-2">
                                                <span className={`rounded-full border px-2.5 py-0.5 text-[10px] font-bold uppercase ${badge.classes}`}>
                                                    {badge.label}
                                                </span>
                                                {sub.section && (
                                                    <span className="rounded bg-indigo-500/10 px-2 py-0.5 text-[10px] text-indigo-300">
                                                        Section: {sub.section.title}
                                                    </span>
                                                )}
                                            </div>
                                            <span className="text-[11px] font-mono text-slate-500">
                                                {new Date(sub.submitted_at).toLocaleTimeString()}
                                            </span>
                                        </div>
                                        <p className="text-xs text-slate-200 whitespace-pre-wrap">{sub.feedback}</p>
                                        <p className="text-[11px] text-slate-500">
                                            {sub.attachments.length} recording/screenshot file(s) attached
                                        </p>
                                    </div>
                                );
                            })}
                        </div>
                    ) : (
                        <p className="text-xs text-slate-500 text-center py-4">
                            No submissions recorded on this page yet. Record your walkthrough and tag your observation.
                        </p>
                    )}
                </div>
            </div>

            {/* Bottom Sticky Navigation Bar */}
            <div className="fixed bottom-0 left-0 right-0 z-40 bg-slate-900/90 backdrop-blur-md border-t border-slate-800 py-3 px-4 shadow-2xl">
                <div className="max-w-5xl mx-auto flex items-center justify-between">
                    <button
                        type="button"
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
                        type="button"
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

            {/* Submit Feedback Modal */}
            {submissionModalOpen && (
                <div
                    onPaste={handleModalPaste}
                    className="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-950/80 p-4 backdrop-blur-md"
                >
                    <div className="my-auto flex max-h-[90vh] w-full max-w-xl flex-col rounded-3xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-slate-800 pb-3">
                            <div>
                                <h2 className="text-base font-bold text-white">Submit test recording & notes</h2>
                                <p className="mt-1 text-xs text-slate-400">
                                    {currentPage.title} · {session.test_profile?.name || session.test_profile?.device_type}
                                </p>
                            </div>
                            <button type="button" onClick={discardFeedback} className="rounded-lg p-1 text-slate-400 hover:text-white" aria-label="Discard feedback">
                                <X className="h-5 w-5" />
                            </button>
                        </div>

                        <form onSubmit={submitFeedback} className="flex-1 space-y-4 overflow-y-auto py-4">
                            <div>
                                <label className="mb-1.5 block text-xs font-semibold text-slate-300">How would you tag this observation? *</label>
                                <div className="grid grid-cols-3 gap-2">
                                    {([
                                        { id: 'ISSUE', label: 'Possible Issue', active: 'border-rose-500 bg-rose-500/15 text-rose-200' },
                                        { id: 'SUCCESS', label: 'Success', active: 'border-emerald-500 bg-emerald-500/15 text-emerald-200' },
                                        { id: 'UNCLEAR', label: 'Unclear', active: 'border-amber-500 bg-amber-500/15 text-amber-200' },
                                    ] as const).map((option) => (
                                        <button
                                            key={option.id}
                                            type="button"
                                            onClick={() => setSubmissionData('tag', option.id)}
                                            className={`rounded-xl border px-3 py-2 text-xs font-bold transition ${
                                                submissionData.tag === option.id
                                                    ? option.active
                                                    : 'border-slate-800 bg-slate-950 text-slate-400 hover:text-slate-200'
                                            }`}
                                        >
                                            {option.label}
                                        </button>
                                    ))}
                                </div>
                                {submissionErrors.tag && <p className="mt-1 text-xs text-rose-400">{submissionErrors.tag}</p>}
                            </div>

                            <div>
                                <label htmlFor="test-feedback" className="mb-1 block text-xs font-semibold text-slate-300">What did you observe? *</label>
                                <textarea
                                    id="test-feedback"
                                    value={submissionData.feedback}
                                    onChange={(event) => setSubmissionData('feedback', event.target.value)}
                                    required
                                    maxLength={10000}
                                    rows={4}
                                    placeholder="Describe what you tried, what happened, and anything that felt broken or unclear."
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
                                    <p className="text-xs font-semibold text-slate-300">Video capture (choose the target tab or screen)</p>
                                    <ScreenRecorder
                                        resetKey={recorderResetKey}
                                        onRecordingComplete={(file) => appendAttachments([file])}
                                        onClearRecording={() =>
                                            setSubmissionData((prev) => ({
                                                ...prev,
                                                attachments: prev.attachments.filter((file) => !file.name.startsWith('screen-recording-')),
                                            }))
                                        }
                                    />
                                </div>
                            )}

                            <div className="space-y-2">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <label htmlFor="test-feedback-files" className="text-xs font-semibold text-slate-300">
                                        {currentPage.capture_preference === 'screenshots'
                                            ? 'Capture or attach screenshots (Ctrl+V paste supported)'
                                            : 'Capture screenshot or add files (Ctrl+V paste supported)'}
                                    </label>
                                    <button
                                        type="button"
                                        onClick={captureScreenshot}
                                        disabled={capturingScreenshot}
                                        className="inline-flex items-center gap-1.5 rounded-lg border border-indigo-500/30 bg-indigo-500/15 px-3 py-1.5 text-xs font-semibold text-indigo-300 hover:bg-indigo-500/25 disabled:opacity-50"
                                    >
                                        <Camera className="h-3.5 w-3.5" />
                                        <span>{capturingScreenshot ? 'Capturing…' : 'Capture Screenshot'}</span>
                                    </button>
                                </div>
                                {screenshotError && <p className="text-xs text-amber-300">{screenshotError}</p>}
                                <input
                                    id="test-feedback-files"
                                    type="file"
                                    multiple
                                    accept={
                                        currentPage.capture_preference === 'screenshots'
                                            ? 'image/jpeg,image/png,image/webp'
                                            : 'image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime'
                                    }
                                    onChange={(event) => {
                                        if (event.target.files) {
                                            appendAttachments(Array.from(event.target.files));
                                            event.target.value = '';
                                        }
                                    }}
                                    className="w-full cursor-pointer rounded-xl border border-slate-800 bg-slate-950 text-xs text-slate-400 file:mr-4 file:rounded-l-xl file:border-0 file:bg-slate-800 file:px-4 file:py-2 file:text-xs file:font-semibold file:text-slate-200 hover:file:bg-slate-700"
                                />
                                {submissionData.attachments.length > 0 && (
                                    <ul className="mt-2 space-y-1">
                                        {submissionData.attachments.map((file, idx) => (
                                            <li key={`${file.name}-${idx}`} className="flex items-center justify-between rounded-lg bg-slate-950/70 px-3 py-1.5 text-xs text-slate-300">
                                                <span className="truncate">{file.name}</span>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        if (file.name.startsWith('screen-recording-')) {
                                                            setRecorderResetKey((prev) => prev + 1);
                                                        }
                                                        setSubmissionData((prev) => ({
                                                            ...prev,
                                                            attachments: prev.attachments.filter((_, i) => i !== idx),
                                                        }));
                                                    }}
                                                    className="ml-2 text-slate-500 hover:text-rose-400"
                                                    aria-label={`Remove ${file.name}`}
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                {submissionErrors.attachments && <p className="mt-1 text-xs text-rose-400">{submissionErrors.attachments}</p>}
                                {Object.entries(submissionErrors)
                                    .filter(([field]) => field.startsWith('attachments.'))
                                    .map(([field, message]) => (
                                        <p key={field} className="mt-1 text-xs text-rose-400">{message}</p>
                                    ))}
                                <p className="mt-1 text-[11px] text-slate-500">
                                    {submissionData.attachments.length} attachment(s) selected. At least one file is required; maximum {submissionLimits.max_attachments} files, {submissionLimits.max_attachment_size_mb} MB each.
                                </p>
                            </div>

                            <div className="sticky bottom-0 flex justify-end gap-2 border-t border-slate-800 bg-slate-900 pt-3">
                                <button type="button" onClick={discardFeedback} className="rounded-xl px-4 py-2.5 text-xs font-medium text-slate-400 hover:text-white">
                                    Discard
                                </button>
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
        </AuthenticatedLayout>
    );
}
