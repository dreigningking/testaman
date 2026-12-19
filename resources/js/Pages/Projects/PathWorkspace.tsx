import React, { useEffect, useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { useUploadManager } from '@/Contexts/UploadManagerContext';
import {
    AlertCircle,
    ArrowLeft,
    Camera,
    Check,
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    Copy,
    Disc,
    FileText,
    Globe,
    HelpCircle,
    KeyRound,
    Layers,
    Loader2,
    Mic,
    Play,
    StopCircle,
    Trash2,
    Upload,
    Volume2,
    X,
} from 'lucide-react';

interface Section {
    id: number;
    title: string;
    description?: string;
    features?: string;
}

interface PathPageSummary {
    id: number;
    title: string;
    capture_preference: 'video' | 'screenshots';
}

interface SubmissionItem {
    id: number;
    feedback: string;
    tag: 'ISSUE' | 'SUCCESS' | 'UNCLEAR';
    processing_status?: 'PROCESSING' | 'READY' | 'FAILED';
    processing_error?: string | null;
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
    previous_page_id?: number | null;
    next_page_id?: number | null;
    is_first: boolean;
    is_last: boolean;
}

interface Props {
    project: { id: number; slug: string; name: string };
    path: { id: number; slug: string; name: string };
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    projectProfile: any;
    testerProfile?: any | null;
    pages: PathPageSummary[];
    submittedPageIds: number[];
    currentPage: any;
    submissions: SubmissionItem[];
    pageProgress: PageProgress;
    submissionLimits: {
        max_attachments: number;
        max_attachment_size_mb: number;
        chunk_size_bytes: number;
    };
}

const tagBadges: Record<string, { label: string; classes: string }> = {
    ISSUE: { label: 'Possible Issue', classes: 'bg-rose-500/10 text-rose-300 border-rose-500/30' },
    SUCCESS: { label: 'Success', classes: 'bg-emerald-500/10 text-emerald-300 border-emerald-500/30' },
    UNCLEAR: { label: 'Unclear', classes: 'bg-amber-500/10 text-amber-300 border-amber-500/30' },
};

const pickSupportedMimeType = (withAudio: boolean): string | undefined => {
    if (typeof MediaRecorder === 'undefined' || typeof MediaRecorder.isTypeSupported !== 'function') {
        return undefined;
    }

    const candidates = withAudio
        ? ['video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm', 'video/mp4']
        : ['video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm', 'video/mp4'];

    return candidates.find((candidate) => MediaRecorder.isTypeSupported(candidate));
};

export default function PathWorkspace({
    project,
    path,
    userRole,
    projectProfile,
    testerProfile,
    pages,
    submittedPageIds,
    currentPage,
    submissions,
    pageProgress,
    submissionLimits,
}: Props) {
    const { enqueueSubmissionUpload } = useUploadManager();

    const [copiedField, setCopiedField] = useState<string | null>(null);
    const [captureError, setCaptureError] = useState<string | null>(null);

    // Live recording state
    const [isRecording, setIsRecording] = useState(false);
    const [recordingSeconds, setRecordingSeconds] = useState(0);
    const [recordedBytes, setRecordedBytes] = useState(0);
    const [hasAudioTrack, setHasAudioTrack] = useState(false);
    const [capturingScreenshot, setCapturingScreenshot] = useState(false);

    // Post-test submission modal state (shown ONLY after capture completes or fallback upload)
    const [submissionModalOpen, setSubmissionModalOpen] = useState(false);
    const [testStartedAt, setTestStartedAt] = useState<string | null>(null);
    const [capturedFiles, setCapturedFiles] = useState<File[]>([]);
    const [previewUrls, setPreviewUrls] = useState<Record<number, string>>({});
    const [tag, setTag] = useState<'ISSUE' | 'SUCCESS' | 'UNCLEAR'>('ISSUE');
    const [sectionId, setSectionId] = useState('');
    const [feedback, setFeedback] = useState('');
    const [formError, setFormError] = useState<string | null>(null);

    const mediaRecorderRef = useRef<MediaRecorder | null>(null);
    const chunksRef = useRef<Blob[]>([]);
    const timerRef = useRef<ReturnType<typeof setInterval> | null>(null);
    const streamRef = useRef<MediaStream | null>(null);
    const sourceStreamsRef = useRef<MediaStream[]>([]);
    const audioCtxRef = useRef<AudioContext | null>(null);
    const cancelledRecordingRef = useRef(false);

    const liveScreenWidth = typeof window !== 'undefined' ? window.screen.width : null;
    const liveScreenHeight = typeof window !== 'undefined' ? window.screen.height : null;

    const isScreenshotsOnly = currentPage.capture_preference === 'screenshots';
    const maxBytes = submissionLimits.max_attachment_size_mb * 1024 * 1024;

    const stopCaptureStreams = () => {
        streamRef.current?.getTracks().forEach((track) => track.stop());
        sourceStreamsRef.current.forEach((stream) => stream.getTracks().forEach((track) => track.stop()));
        sourceStreamsRef.current = [];
        streamRef.current = null;
        if (audioCtxRef.current) {
            void audioCtxRef.current.close();
            audioCtxRef.current = null;
        }
    };

    useEffect(() => {
        return () => {
            if (timerRef.current) clearInterval(timerRef.current);
            stopCaptureStreams();
        };
    }, []);

    // Manage object URLs for captured file previews cleanly
    useEffect(() => {
        const urls: Record<number, string> = {};
        capturedFiles.forEach((file, idx) => {
            urls[idx] = URL.createObjectURL(file);
        });
        setPreviewUrls(urls);

        return () => {
            Object.values(urls).forEach((url) => URL.revokeObjectURL(url));
        };
    }, [capturedFiles]);

    // Poll subtly if any submission on this page is still PROCESSING in the background queue
    const hasProcessingSubmissions = submissions.some((s) => s.processing_status === 'PROCESSING');
    useEffect(() => {
        if (!hasProcessingSubmissions) {
            return;
        }
        const interval = setInterval(() => {
            router.reload({ only: ['submissions', 'submittedPageIds'] });
        }, 3000);
        return () => clearInterval(interval);
    }, [hasProcessingSubmissions]);

    // Reset modal/capture state when switching pages
    useEffect(() => {
        setSubmissionModalOpen(false);
        setCapturedFiles([]);
        setFeedback('');
        setTag('ISSUE');
        setSectionId('');
        setFormError(null);
        setCaptureError(null);
        setTestStartedAt(null);
    }, [currentPage.id]);

    const goToPage = (pageId: number) => {
        if (isRecording) {
            setCaptureError('Stop or cancel your active recording before switching pages.');
            return;
        }

        router.get(
            route('projects.paths.workspace', [project.slug, path.slug]),
            {
                test_profile_id: projectProfile.id,
                ...(testerProfile?.id ? { tester_profile_id: testerProfile.id } : {}),
                page_id: pageId,
            },
            { preserveScroll: false },
        );
    };

    const startScreenRecording = async () => {
        setCaptureError(null);
        chunksRef.current = [];
        cancelledRecordingRef.current = false;
        setHasAudioTrack(false);

        if (
            !navigator.mediaDevices ||
            typeof navigator.mediaDevices.getDisplayMedia !== 'function' ||
            typeof MediaRecorder === 'undefined'
        ) {
            setCaptureError(
                'Live screen recording requires HTTPS or localhost in a supported browser. Use "Upload / Paste File" instead.',
            );
            return;
        }

        try {
            const displayStream = await navigator.mediaDevices.getDisplayMedia({
                video: {
                    width: { ideal: 1920 },
                    height: { ideal: 1080 },
                    frameRate: { ideal: 15, max: 24 },
                },
                audio: true,
            });
            sourceStreamsRef.current.push(displayStream);

            const videoTracks = displayStream.getVideoTracks();
            if (videoTracks.length === 0) {
                throw new Error('No screen video track was captured.');
            }

            const audioSourceStreams: MediaStream[] = [];
            if (displayStream.getAudioTracks().length > 0) {
                audioSourceStreams.push(new MediaStream(displayStream.getAudioTracks()));
            }

            try {
                if (typeof navigator.mediaDevices.getUserMedia === 'function') {
                    const micStream = await navigator.mediaDevices.getUserMedia({ audio: true });
                    sourceStreamsRef.current.push(micStream);
                    if (micStream.getAudioTracks().length > 0) {
                        audioSourceStreams.push(micStream);
                    }
                }
            } catch {
                // Continue silently without microphone if denied
            }

            const tracks: MediaStreamTrack[] = [...videoTracks];
            const withAudio = audioSourceStreams.length > 0;
            setHasAudioTrack(withAudio);

            if (withAudio) {
                if (audioSourceStreams.length === 1) {
                    tracks.push(...audioSourceStreams[0].getAudioTracks());
                } else {
                    const audioCtx = new AudioContext();
                    audioCtxRef.current = audioCtx;
                    if (audioCtx.state === 'suspended') {
                        await audioCtx.resume();
                    }
                    const dest = audioCtx.createMediaStreamDestination();
                    for (const src of audioSourceStreams) {
                        audioCtx.createMediaStreamSource(src).connect(dest);
                    }
                    tracks.push(...dest.stream.getAudioTracks());
                }
            }

            const combinedStream = new MediaStream(tracks);
            streamRef.current = combinedStream;

            const selectedMime = pickSupportedMimeType(withAudio);
            const recorderOptions: MediaRecorderOptions = {
                videoBitsPerSecond: 1_500_000,
                ...(withAudio ? { audioBitsPerSecond: 96_000 } : {}),
                ...(selectedMime ? { mimeType: selectedMime } : {}),
            };
            const recorder = new MediaRecorder(combinedStream, recorderOptions);
            mediaRecorderRef.current = recorder;

            recorder.ondataavailable = (event) => {
                if (event.data && event.data.size > 0) {
                    chunksRef.current.push(event.data);
                    setRecordedBytes((prev) => prev + event.data.size);
                }
            };

            recorder.onstop = () => {
                if (timerRef.current) {
                    clearInterval(timerRef.current);
                    timerRef.current = null;
                }
                setIsRecording(false);
                stopCaptureStreams();

                if (cancelledRecordingRef.current) {
                    chunksRef.current = [];
                    setRecordedBytes(0);
                    return;
                }

                const resolvedMime = (recorder.mimeType || selectedMime || 'video/webm').toLowerCase();
                const isMp4 = resolvedMime.includes('mp4');
                const normalizedMime = isMp4 ? 'video/mp4' : 'video/webm';
                const extension = isMp4 ? 'mp4' : 'webm';

                const blob = new Blob(chunksRef.current, { type: normalizedMime });
                if (blob.size === 0) {
                    setCaptureError('No video data was captured. Please try starting the test again.');
                    return;
                }

                const file = new File([blob], `screen-recording-${Date.now()}.${extension}`, {
                    type: normalizedMime,
                });

                setCapturedFiles((prev) => [...prev, file]);
                setSubmissionModalOpen(true);
            };

            videoTracks[0].onended = () => {
                if (mediaRecorderRef.current && mediaRecorderRef.current.state !== 'inactive') {
                    mediaRecorderRef.current.stop();
                }
            };

            setTestStartedAt(new Date().toISOString());
            setRecordingSeconds(0);
            setRecordedBytes(0);
            recorder.start(1000);
            setIsRecording(true);

            timerRef.current = setInterval(() => {
                setRecordingSeconds((prev) => prev + 1);
            }, 1000);
        } catch (err: unknown) {
            stopCaptureStreams();
            if (err instanceof DOMException && err.name === 'NotAllowedError') {
                setCaptureError('Screen sharing was canceled. Click "Start Test" when ready to select a window or tab.');
            } else {
                setCaptureError(err instanceof Error ? err.message : 'Could not start screen recording.');
            }
        }
    };

    const stopRecordingAndReview = () => {
        cancelledRecordingRef.current = false;
        if (mediaRecorderRef.current && mediaRecorderRef.current.state !== 'inactive') {
            mediaRecorderRef.current.stop();
        }
    };

    const cancelRecording = () => {
        cancelledRecordingRef.current = true;
        if (mediaRecorderRef.current && mediaRecorderRef.current.state !== 'inactive') {
            mediaRecorderRef.current.stop();
        } else {
            stopCaptureStreams();
            setIsRecording(false);
        }
    };

    const captureScreenshot = async (openModalAfter = true) => {
        setCaptureError(null);
        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getDisplayMedia !== 'function') {
            setCaptureError('Live screenshot capture requires HTTPS or localhost. Use "Upload / Paste File" instead.');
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
            if (!testStartedAt) {
                setTestStartedAt(new Date().toISOString());
            }
            setCapturedFiles((prev) => [...prev, file]);
            if (openModalAfter) {
                setSubmissionModalOpen(true);
            }
        } catch (err: unknown) {
            if (err instanceof DOMException && err.name === 'NotAllowedError') {
                setCaptureError('Screen capture was canceled.');
            } else {
                setCaptureError(err instanceof Error ? err.message : 'Screenshot capture failed.');
            }
        } finally {
            stream?.getTracks().forEach((track) => track.stop());
            setCapturingScreenshot(false);
        }
    };

    const handleStartTest = () => {
        if (isScreenshotsOnly) {
            void captureScreenshot(true);
        } else {
            void startScreenRecording();
        }
    };

    const handleModalPaste = (event: React.ClipboardEvent) => {
        const items = event.clipboardData?.items;
        if (!items) return;

        const pasted: File[] = [];
        for (const item of Array.from(items)) {
            if (item.kind === 'file' && ['image/png', 'image/jpeg', 'image/webp'].includes(item.type)) {
                const raw = item.getAsFile();
                if (raw) {
                    const ext = item.type === 'image/jpeg' ? 'jpg' : item.type === 'image/webp' ? 'webp' : 'png';
                    pasted.push(new File([raw], `pasted-screenshot-${Date.now()}.${ext}`, { type: item.type }));
                }
            }
        }
        if (pasted.length > 0) {
            setCapturedFiles((prev) => [...prev, ...pasted]);
            setFormError(null);
        }
    };

    const submitTest = (event: React.FormEvent) => {
        event.preventDefault();
        setFormError(null);

        if (capturedFiles.length === 0) {
            setFormError('Record a clip or attach at least one screenshot before submitting.');
            return;
        }
        if (capturedFiles.length > submissionLimits.max_attachments) {
            setFormError(`You can attach up to ${submissionLimits.max_attachments} files per test.`);
            return;
        }
        const oversized = capturedFiles.find((file) => file.size > maxBytes);
        if (oversized) {
            setFormError(
                `"${oversized.name}" is ${(oversized.size / (1024 * 1024)).toFixed(1)} MB, which exceeds the ${submissionLimits.max_attachment_size_mb} MB limit.`,
            );
            return;
        }
        if (!feedback.trim()) {
            setFormError('Please describe what you observed during your test.');
            return;
        }

        const filesToUpload = [...capturedFiles];

        // Close modal immediately and transfer + queue in the background!
        setSubmissionModalOpen(false);
        setCapturedFiles([]);
        setFeedback('');
        setTag('ISSUE');
        setSectionId('');
        setFormError(null);

        enqueueSubmissionUpload({
            projectSlug: project.slug,
            pathSlug: path.slug,
            pageId: currentPage.id,
            pageTitle: currentPage.title,
            testProfileId: projectProfile.id,
            testerProfileId: testerProfile?.id ?? null,
            detectedScreenWidth: liveScreenWidth,
            detectedScreenHeight: liveScreenHeight,
            startedAt: testStartedAt,
            feedback: feedback.trim(),
            tag,
            sectionId,
            files: filesToUpload,
            chunkSizeBytes: submissionLimits.chunk_size_bytes,
        });

        setTestStartedAt(null);
    };

    const discardModal = () => {
        if ((feedback.trim() || capturedFiles.length > 0) && !confirm('Discard this test recording and observation?')) {
            return;
        }
        setSubmissionModalOpen(false);
        setCapturedFiles([]);
        setFeedback('');
        setTag('ISSUE');
        setSectionId('');
        setFormError(null);
        setTestStartedAt(null);
    };

    const copyText = (field: string, value: string) => {
        void navigator.clipboard?.writeText(value);
        setCopiedField(field);
        setTimeout(() => setCopiedField(null), 1500);
    };

    const formatTime = (seconds: number) => {
        const mins = Math.floor(seconds / 60);
        const secs = seconds % 60;
        return `${mins.toString().padStart(2, '0')}:${secs.toString().padStart(2, '0')}`;
    };

    const progressPercentage = Math.round((pageProgress.current_index / pageProgress.total_pages) * 100);
    const credentials = projectProfile?.test_credentials as
        | { email?: string; password?: string; notes?: string }
        | null
        | undefined;
    const submittedPageSet = new Set(submittedPageIds);

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`${path.name} — Page ${pageProgress.current_index}/${pageProgress.total_pages}: ${currentPage.title}`} />

            <div className="space-y-6 pb-24 max-w-5xl mx-auto">
                {/* Active Live Recording Bar */}
                {isRecording && (
                    <div className="sticky top-20 z-30 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-rose-500/40 bg-slate-900/95 px-5 py-3.5 shadow-2xl shadow-rose-500/15 backdrop-blur-md">
                        <div className="flex flex-wrap items-center gap-3">
                            <span className="inline-flex items-center gap-2 rounded-full border border-rose-500/40 bg-rose-500/20 px-3 py-1 font-mono text-xs font-bold text-rose-300 animate-pulse">
                                <Disc className="h-3.5 w-3.5 animate-spin" />
                                <span>
                                    REC {formatTime(recordingSeconds)} · {(recordedBytes / (1024 * 1024)).toFixed(1)} MB
                                </span>
                            </span>
                            <span className="inline-flex items-center gap-1.5 text-xs text-slate-300">
                                {hasAudioTrack ? (
                                    <Volume2 className="h-4 w-4 text-emerald-400" />
                                ) : (
                                    <Mic className="h-4 w-4 text-slate-400" />
                                )}
                                <span>{hasAudioTrack ? 'Recording screen + audio' : 'Recording screen'}</span>
                            </span>
                        </div>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={cancelRecording}
                                className="rounded-xl border border-slate-700 px-3.5 py-2 text-xs font-semibold text-slate-300 hover:bg-slate-800 hover:text-white"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                onClick={stopRecordingAndReview}
                                className="inline-flex items-center gap-1.5 rounded-xl bg-rose-600 px-4 py-2 text-xs font-bold text-white shadow-lg shadow-rose-500/25 hover:bg-rose-500"
                            >
                                <StopCircle className="h-4 w-4" />
                                <span>Stop & Submit Test</span>
                            </button>
                        </div>
                    </div>
                )}

                {/* Path Header & Actions */}
                <div className="bg-slate-900/80 border border-slate-800 rounded-3xl p-6 space-y-4 shadow-xl">
                    <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                        <div className="space-y-1.5">
                            <Link
                                href={route('projects.paths.show', [project.slug, path.slug])}
                                className="inline-flex items-center gap-1 text-xs font-semibold text-slate-400 hover:text-indigo-300"
                            >
                                <ArrowLeft className="h-3.5 w-3.5" />
                                <span>Back to {path.name}</span>
                            </Link>
                            <div className="flex flex-wrap items-center gap-2 pt-1">
                                <span className="text-[11px] font-bold uppercase tracking-wider text-indigo-400 bg-indigo-500/10 px-2.5 py-0.5 rounded-md border border-indigo-500/20">
                                    PAGE {pageProgress.current_index} OF {pageProgress.total_pages}
                                </span>
                                <span className="text-xs text-slate-400">
                                    Path: <strong className="text-slate-200">{path.name}</strong>
                                </span>
                                <span className="text-xs text-slate-400">
                                    · Profile: {projectProfile?.name || `${projectProfile?.device_type} (${projectProfile?.operating_system})`}
                                </span>
                                {liveScreenWidth && liveScreenHeight && (
                                    <span className="text-[11px] font-mono text-slate-400 bg-slate-950 px-2 py-0.5 rounded border border-slate-800">
                                        {liveScreenWidth}×{liveScreenHeight}px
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
                                    className="inline-flex items-center space-x-1.5 bg-slate-800 hover:bg-slate-700 text-slate-200 text-xs font-semibold px-3.5 py-2.5 rounded-xl border border-slate-700 transition-colors"
                                >
                                    <Globe className="w-3.5 h-3.5 text-indigo-400" />
                                    <span>Open Target Page</span>
                                </a>
                            )}

                            {!isRecording && (
                                <>
                                    <button
                                        type="button"
                                        onClick={handleStartTest}
                                        disabled={capturingScreenshot}
                                        className="inline-flex items-center gap-2 rounded-xl bg-gradient-to-r from-emerald-600 to-indigo-600 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-emerald-500/20 hover:from-emerald-500 hover:to-indigo-500 disabled:opacity-50"
                                    >
                                        {isScreenshotsOnly ? (
                                            <Camera className="h-4 w-4" />
                                        ) : (
                                            <Play className="h-4 w-4" />
                                        )}
                                        <span>
                                            {capturingScreenshot
                                                ? 'Capturing…'
                                                : isScreenshotsOnly
                                                    ? 'Start Test (Capture Screenshot)'
                                                    : 'Start Test (Record Screen)'}
                                        </span>
                                    </button>

                                    <button
                                        type="button"
                                        onClick={() => {
                                            setTestStartedAt(new Date().toISOString());
                                            setSubmissionModalOpen(true);
                                        }}
                                        className="inline-flex items-center gap-1.5 rounded-xl border border-slate-700 bg-slate-900 px-3 py-2.5 text-xs font-semibold text-slate-300 hover:bg-slate-800 hover:text-white"
                                    >
                                        <Upload className="h-3.5 w-3.5" />
                                        <span>Upload File</span>
                                    </button>
                                </>
                            )}
                        </div>
                    </div>

                    {captureError && (
                        <div className="flex items-center gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-xs text-amber-200">
                            <AlertCircle className="h-4 w-4 shrink-0 text-amber-400" />
                            <span>{captureError}</span>
                        </div>
                    )}

                    {/* Path Stepper */}
                    <div className="space-y-2 pt-2">
                        <div className="flex justify-between text-[11px] font-semibold text-slate-400">
                            <span>Path Progress</span>
                            <span>
                                {submittedPageSet.size}/{pageProgress.total_pages} Pages Tested · {progressPercentage}% Position
                            </span>
                        </div>
                        <div className="w-full h-2 bg-slate-950 rounded-full overflow-hidden">
                            <div
                                className="h-full bg-gradient-to-r from-indigo-500 to-emerald-500 transition-all duration-300 rounded-full"
                                style={{ width: `${progressPercentage}%` }}
                            />
                        </div>
                        <div className="flex flex-wrap gap-1.5 pt-1">
                            {pages.map((p, idx) => {
                                const isCurrent = p.id === currentPage.id;
                                const isDone = submittedPageSet.has(p.id);
                                return (
                                    <button
                                        key={p.id}
                                        type="button"
                                        onClick={() => goToPage(p.id)}
                                        className={`inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-[11px] font-semibold transition ${
                                            isCurrent
                                                ? 'border-indigo-500 bg-indigo-500/20 text-white'
                                                : isDone
                                                    ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300 hover:bg-emerald-500/20'
                                                    : 'border-slate-800 bg-slate-950/60 text-slate-400 hover:text-slate-200'
                                        }`}
                                    >
                                        <span>{idx + 1}. {p.title}</span>
                                        {isDone && <CheckCircle2 className="h-3 w-3 text-emerald-400" />}
                                    </button>
                                );
                            })}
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
                                        {copiedField === 'email' ? (
                                            <Check className="h-3.5 w-3.5 text-emerald-400" />
                                        ) : (
                                            <Copy className="h-3.5 w-3.5" />
                                        )}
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
                                        {copiedField === 'password' ? (
                                            <Check className="h-3.5 w-3.5 text-emerald-400" />
                                        ) : (
                                            <Copy className="h-3.5 w-3.5" />
                                        )}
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
                            Perform general usability and visual layout inspection on this page. Click <strong>Start Test</strong> when you are ready to share your screen or take a screenshot.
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

                {/* Tester's Completed Submissions on This Page */}
                <div className="bg-slate-900/60 border border-slate-800 rounded-3xl p-6 space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <h2 className="text-base font-bold text-white flex items-center space-x-2">
                            <FileText className="w-5 h-5 text-emerald-400" />
                            <span>Your Completed Tests on this Page ({submissions.length})</span>
                        </h2>
                    </div>

                    {submissions.length > 0 ? (
                        <div className="space-y-3">
                            {submissions.map((sub) => {
                                const badge = tagBadges[sub.tag] ?? tagBadges.ISSUE;
                                return (
                                    <div key={sub.id} className="rounded-2xl border border-slate-800/80 bg-slate-950/60 p-4 space-y-2">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <span className={`rounded-full border px-2.5 py-0.5 text-[10px] font-bold uppercase ${badge.classes}`}>
                                                    {badge.label}
                                                </span>
                                                {sub.processing_status === 'PROCESSING' && (
                                                    <span className="inline-flex items-center gap-1 rounded-full border border-indigo-500/30 bg-indigo-500/10 px-2.5 py-0.5 text-[10px] font-bold uppercase text-indigo-300">
                                                        <Loader2 className="h-3 w-3 animate-spin" />
                                                        <span>Processing media…</span>
                                                    </span>
                                                )}
                                                {sub.processing_status === 'FAILED' && (
                                                    <span className="inline-flex items-center gap-1 rounded-full border border-rose-500/30 bg-rose-500/10 px-2.5 py-0.5 text-[10px] font-bold uppercase text-rose-300">
                                                        <AlertCircle className="h-3 w-3" />
                                                        <span>Processing failed</span>
                                                    </span>
                                                )}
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
                                        {sub.processing_status === 'FAILED' && sub.processing_error && (
                                            <p className="text-[11px] text-rose-400">{sub.processing_error}</p>
                                        )}
                                        <p className="text-[11px] text-slate-500">
                                            {sub.processing_status === 'PROCESSING'
                                                ? 'Finalizing uploaded recording/screenshots in background…'
                                                : `${sub.attachments.length} recording/screenshot file(s) attached`}
                                        </p>
                                    </div>
                                );
                            })}
                        </div>
                    ) : (
                        <p className="text-xs text-slate-500 text-center py-4">
                            No tests submitted on this page yet. Click <strong>Start Test</strong> above to record or capture your test.
                        </p>
                    )}
                </div>
            </div>

            {/* Bottom Sticky Navigation Bar */}
            <div className="fixed bottom-0 left-0 right-0 z-40 bg-slate-900/90 backdrop-blur-md border-t border-slate-800 py-3 px-4 shadow-2xl">
                <div className="max-w-5xl mx-auto flex items-center justify-between">
                    <button
                        type="button"
                        onClick={() => pageProgress.previous_page_id && goToPage(pageProgress.previous_page_id)}
                        disabled={pageProgress.is_first || isRecording}
                        className="inline-flex items-center space-x-1.5 bg-slate-800 hover:bg-slate-700 disabled:opacity-40 disabled:pointer-events-none text-slate-200 font-semibold text-xs px-4 py-2.5 rounded-xl border border-slate-700 transition-colors"
                    >
                        <ChevronLeft className="w-4 h-4" />
                        <span>Previous Page</span>
                    </button>

                    <button
                        type="button"
                        onClick={() => pageProgress.next_page_id && goToPage(pageProgress.next_page_id)}
                        disabled={pageProgress.is_last || isRecording}
                        className="inline-flex items-center space-x-1.5 bg-indigo-600 hover:bg-indigo-500 disabled:opacity-40 disabled:pointer-events-none text-white font-semibold text-xs px-4 py-2.5 rounded-xl shadow-lg shadow-indigo-500/25 transition-colors"
                    >
                        <span>Next Page</span>
                        <ChevronRight className="w-4 h-4" />
                    </button>
                </div>
            </div>

            {/* Post-Test Submission Modal (opens AFTER capture completes) */}
            {submissionModalOpen && (
                <div
                    onPaste={handleModalPaste}
                    className="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-950/80 p-4 backdrop-blur-md"
                >
                    <div className="my-auto flex max-h-[90vh] w-full max-w-xl flex-col rounded-3xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
                        <div className="flex items-center justify-between border-b border-slate-800 pb-3">
                            <div>
                                <h2 className="text-base font-bold text-white">Complete & Submit Test</h2>
                                <p className="mt-1 text-xs text-slate-400">
                                    {currentPage.title} · Uploads & processes in the background so you can keep moving.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={discardModal}
                                className="rounded-lg p-1 text-slate-400 hover:text-white"
                                aria-label="Discard test"
                            >
                                <X className="h-5 w-5" />
                            </button>
                        </div>

                        <form onSubmit={submitTest} className="flex-1 space-y-4 overflow-y-auto py-4">
                            {/* Captured Media Preview */}
                            <div className="space-y-2">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="text-xs font-semibold text-slate-300">
                                        Captured Evidence ({capturedFiles.length}/{submissionLimits.max_attachments})
                                    </span>
                                    <div className="flex items-center gap-2">
                                        <button
                                            type="button"
                                            onClick={() => void captureScreenshot(false)}
                                            disabled={capturingScreenshot}
                                            className="inline-flex items-center gap-1 rounded-lg border border-indigo-500/30 bg-indigo-500/15 px-2.5 py-1 text-[11px] font-semibold text-indigo-300 hover:bg-indigo-500/25 disabled:opacity-50"
                                        >
                                            <Camera className="h-3 w-3" />
                                            <span>Add Screenshot</span>
                                        </button>
                                        <label className="inline-flex cursor-pointer items-center gap-1 rounded-lg border border-slate-700 bg-slate-800 px-2.5 py-1 text-[11px] font-semibold text-slate-200 hover:bg-slate-700">
                                            <Upload className="h-3 w-3" />
                                            <span>Add File</span>
                                            <input
                                                type="file"
                                                multiple
                                                className="hidden"
                                                accept={
                                                    isScreenshotsOnly
                                                        ? 'image/jpeg,image/png,image/webp'
                                                        : 'image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime'
                                                }
                                                onChange={(event) => {
                                                    if (event.target.files) {
                                                        setCapturedFiles((prev) => [
                                                            ...prev,
                                                            ...Array.from(event.target.files!),
                                                        ]);
                                                        event.target.value = '';
                                                        setFormError(null);
                                                    }
                                                }}
                                            />
                                        </label>
                                    </div>
                                </div>

                                {capturedFiles.length > 0 ? (
                                    <div className="space-y-2">
                                        {capturedFiles.map((file, idx) => {
                                            const isImg = file.type.startsWith('image/');
                                            const url = previewUrls[idx];
                                            return (
                                                <div
                                                    key={`${file.name}-${idx}`}
                                                    className="overflow-hidden rounded-2xl border border-slate-800 bg-slate-950/70"
                                                >
                                                    {url &&
                                                        (isImg ? (
                                                            <img
                                                                src={url}
                                                                alt={file.name}
                                                                className="max-h-48 w-full object-contain bg-slate-950"
                                                            />
                                                        ) : (
                                                            <video
                                                                src={url}
                                                                controls
                                                                playsInline
                                                                className="max-h-48 w-full bg-black"
                                                            />
                                                        ))}
                                                    <div className="flex items-center justify-between gap-2 border-t border-slate-800 px-3 py-2 text-xs text-slate-300">
                                                        <span className="truncate">
                                                            {file.name} ({(file.size / (1024 * 1024)).toFixed(2)} MB)
                                                        </span>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                setCapturedFiles((prev) => prev.filter((_, i) => i !== idx))
                                                            }
                                                            className="text-slate-500 hover:text-rose-400"
                                                            aria-label={`Remove ${file.name}`}
                                                        >
                                                            <Trash2 className="h-3.5 w-3.5" />
                                                        </button>
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                ) : (
                                    <p className="rounded-xl border border-dashed border-slate-700 p-4 text-center text-xs text-slate-400">
                                        Attach a file, paste a screenshot (Ctrl+V), or click Add Screenshot. Max {submissionLimits.max_attachment_size_mb} MB per file.
                                    </p>
                                )}
                            </div>

                            {/* Tag Selector */}
                            <div>
                                <label className="mb-1.5 block text-xs font-semibold text-slate-300">
                                    How would you tag this observation? *
                                </label>
                                <div className="grid grid-cols-3 gap-2">
                                    {([
                                        { id: 'ISSUE', label: 'Possible Issue', active: 'border-rose-500 bg-rose-500/15 text-rose-200' },
                                        { id: 'SUCCESS', label: 'Success', active: 'border-emerald-500 bg-emerald-500/15 text-emerald-200' },
                                        { id: 'UNCLEAR', label: 'Unclear', active: 'border-amber-500 bg-amber-500/15 text-amber-200' },
                                    ] as const).map((option) => (
                                        <button
                                            key={option.id}
                                            type="button"
                                            onClick={() => setTag(option.id)}
                                            className={`rounded-xl border px-3 py-2 text-xs font-bold transition ${
                                                tag === option.id
                                                    ? option.active
                                                    : 'border-slate-800 bg-slate-950 text-slate-400 hover:text-slate-200'
                                            }`}
                                        >
                                            {option.label}
                                        </button>
                                    ))}
                                </div>
                            </div>

                            {currentPage.sections?.length > 0 && (
                                <div>
                                    <label htmlFor="workspace-section" className="mb-1 block text-xs font-semibold text-slate-300">
                                        Section (optional)
                                    </label>
                                    <select
                                        id="workspace-section"
                                        value={sectionId}
                                        onChange={(event) => setSectionId(event.target.value)}
                                        className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                    >
                                        <option value="">Entire page</option>
                                        {currentPage.sections.map((section: Section) => (
                                            <option key={section.id} value={section.id}>
                                                {section.title}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            <div>
                                <label htmlFor="workspace-feedback" className="mb-1 block text-xs font-semibold text-slate-300">
                                    What did you observe? *
                                </label>
                                <textarea
                                    id="workspace-feedback"
                                    value={feedback}
                                    onChange={(event) => setFeedback(event.target.value)}
                                    required
                                    maxLength={10000}
                                    rows={4}
                                    placeholder="Describe what you tried, what happened, and anything that felt broken or unclear."
                                    className="w-full rounded-xl border border-slate-800 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-200"
                                />
                            </div>

                            {formError && (
                                <p className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-300">
                                    {formError}
                                </p>
                            )}

                            <div className="sticky bottom-0 flex justify-end gap-2 border-t border-slate-800 bg-slate-900 pt-3">
                                <button
                                    type="button"
                                    onClick={discardModal}
                                    className="rounded-xl px-4 py-2.5 text-xs font-medium text-slate-400 hover:text-white"
                                >
                                    Discard
                                </button>
                                <button
                                    type="submit"
                                    className="rounded-xl bg-emerald-600 px-5 py-2.5 text-xs font-bold text-white hover:bg-emerald-500"
                                >
                                    Submit Test
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
