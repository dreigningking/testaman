import React, { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { AlertCircle, CheckCircle2, Loader2, RefreshCw, UploadCloud, X } from 'lucide-react';

export interface SubmissionUploadPayload {
    projectSlug: string;
    pathSlug: string;
    pageId: number;
    pageTitle: string;
    testProfileId: number;
    testerProfileId: number | null;
    detectedScreenWidth: number | null;
    detectedScreenHeight: number | null;
    startedAt: string | null;
    feedback: string;
    tag: 'ISSUE' | 'SUCCESS' | 'UNCLEAR';
    sectionId: string;
    files: File[];
    chunkSizeBytes: number;
}

export interface UploadJob {
    id: string;
    pageTitle: string;
    status: 'uploading' | 'submitting' | 'queued' | 'failed';
    progress: number;
    totalBytes: number;
    error?: string;
    payload: SubmissionUploadPayload;
}

interface UploadManagerContextValue {
    jobs: UploadJob[];
    enqueueSubmissionUpload: (payload: SubmissionUploadPayload) => void;
    retryJob: (jobId: string) => void;
    dismissJob: (jobId: string) => void;
}

const UploadManagerContext = createContext<UploadManagerContextValue | null>(null);

const generateUploadUuid = (): string => {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID().replaceAll('-', '');
    }

    return `${Date.now()}_${Math.random().toString(36).slice(2, 12)}`;
};

const extractErrorMessage = (error: unknown): string => {
    if (error && typeof error === 'object' && 'response' in error) {
        const response = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response;
        const firstFieldError = response?.data?.errors
            ? Object.values(response.data.errors).flat()[0]
            : undefined;
        if (firstFieldError) {
            return firstFieldError;
        }
        if (response?.data?.message) {
            return response.data.message;
        }
    }

    if (error instanceof Error) {
        return error.message;
    }

    return 'Upload failed. Check your connection and retry.';
};

export function UploadManagerProvider({ children }: { children: React.ReactNode }) {
    const [jobs, setJobs] = useState<UploadJob[]>([]);
    const activeCount = jobs.filter((job) => job.status === 'uploading' || job.status === 'submitting').length;
    const jobsRef = useRef(jobs);
    jobsRef.current = jobs;

    useEffect(() => {
        if (activeCount === 0) {
            return;
        }

        const handleBeforeUnload = (event: BeforeUnloadEvent) => {
            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', handleBeforeUnload);
        return () => window.removeEventListener('beforeunload', handleBeforeUnload);
    }, [activeCount]);

    const updateJob = useCallback((jobId: string, patch: Partial<UploadJob>) => {
        setJobs((prev) => prev.map((job) => (job.id === jobId ? { ...job, ...patch } : job)));
    }, []);

    const dismissJob = useCallback((jobId: string) => {
        setJobs((prev) => prev.filter((job) => job.id !== jobId));
    }, []);

    const runUploadJob = useCallback(
        async (jobId: string, payload: SubmissionUploadPayload) => {
            const totalBytes = payload.files.reduce((sum, file) => sum + file.size, 0) || 1;
            const chunkSize = Math.max(payload.chunkSizeBytes || 5 * 1024 * 1024, 512 * 1024);

            updateJob(jobId, { status: 'uploading', progress: 0, error: undefined });

            try {
                const stagedUploadIds: number[] = [];
                let completedBytes = 0;

                for (const file of payload.files) {
                    const uploadUuid = generateUploadUuid();
                    const totalChunks = Math.max(1, Math.ceil(file.size / chunkSize));
                    let uploadId: number | null = null;

                    for (let chunkIndex = 0; chunkIndex < totalChunks; chunkIndex++) {
                        const start = chunkIndex * chunkSize;
                        const end = Math.min(file.size, start + chunkSize);
                        const chunkBlob = file.slice(start, end);
                        const chunkLength = chunkBlob.size;

                        const formData = new FormData();
                        formData.append('upload_uuid', uploadUuid);
                        formData.append('chunk_index', String(chunkIndex));
                        formData.append('total_chunks', String(totalChunks));
                        formData.append('original_name', file.name);
                        formData.append('client_mime_type', file.type || 'application/octet-stream');
                        formData.append('total_size', String(file.size));
                        formData.append('chunk', chunkBlob, `chunk_${chunkIndex}`);

                        const response = await window.axios.post(
                            route('projects.submissions.upload-chunk', payload.projectSlug),
                            formData,
                            {
                                headers: { 'Content-Type': 'multipart/form-data' },
                                onUploadProgress: (progressEvent) => {
                                    const loaded = Math.min(progressEvent.loaded ?? 0, chunkLength);
                                    const pct = Math.min(95, Math.round(((completedBytes + loaded) / totalBytes) * 95));
                                    updateJob(jobId, { progress: pct });
                                },
                            },
                        );

                        uploadId = Number(response.data.upload_id);
                        completedBytes += chunkLength;
                        updateJob(jobId, {
                            progress: Math.min(95, Math.round((completedBytes / totalBytes) * 95)),
                        });
                    }

                    if (uploadId === null) {
                        throw new Error(`Could not confirm upload for ${file.name}.`);
                    }

                    stagedUploadIds.push(uploadId);
                }

                updateJob(jobId, { status: 'submitting', progress: 98 });

                await window.axios.post(
                    route('projects.paths.submissions.store', [payload.projectSlug, payload.pathSlug]),
                    {
                        page_id: payload.pageId,
                        test_profile_id: payload.testProfileId,
                        ...(payload.testerProfileId ? { tester_profile_id: payload.testerProfileId } : {}),
                        detected_screen_width: payload.detectedScreenWidth,
                        detected_screen_height: payload.detectedScreenHeight,
                        started_at: payload.startedAt,
                        feedback: payload.feedback,
                        tag: payload.tag,
                        section_id: payload.sectionId ? Number(payload.sectionId) : null,
                        staged_upload_ids: stagedUploadIds,
                    },
                    { headers: { Accept: 'application/json' } },
                );

                updateJob(jobId, { status: 'queued', progress: 100 });

                router.reload({ only: ['submissions', 'submittedPageIds'] });

                setTimeout(() => {
                    setJobs((prev) => prev.filter((item) => item.id !== jobId || item.status !== 'queued'));
                }, 6000);
            } catch (error) {
                updateJob(jobId, {
                    status: 'failed',
                    error: extractErrorMessage(error),
                });
            }
        },
        [updateJob],
    );

    const enqueueSubmissionUpload = useCallback(
        (payload: SubmissionUploadPayload) => {
            const jobId = generateUploadUuid();
            const totalBytes = payload.files.reduce((sum, file) => sum + file.size, 0);

            setJobs((prev) => [
                ...prev,
                {
                    id: jobId,
                    pageTitle: payload.pageTitle,
                    status: 'uploading',
                    progress: 0,
                    totalBytes,
                    payload,
                },
            ]);

            void runUploadJob(jobId, payload);
        },
        [runUploadJob],
    );

    const retryJob = useCallback(
        (jobId: string) => {
            const target = jobsRef.current.find((job) => job.id === jobId);
            if (!target) {
                return;
            }
            void runUploadJob(jobId, target.payload);
        },
        [runUploadJob],
    );

    return (
        <UploadManagerContext.Provider value={{ jobs, enqueueSubmissionUpload, retryJob, dismissJob }}>
            {children}

            {jobs.length > 0 && (
                <div className="fixed bottom-5 right-5 z-[60] flex w-80 max-w-[calc(100vw-2rem)] flex-col gap-2.5">
                    {jobs.map((job) => (
                        <div
                            key={job.id}
                            className="rounded-2xl border border-slate-700/80 bg-slate-900/95 p-3.5 text-xs text-slate-200 shadow-2xl backdrop-blur-xl space-y-2"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div className="flex items-center gap-2 min-w-0">
                                    {job.status === 'uploading' || job.status === 'submitting' ? (
                                        <Loader2 className="h-4 w-4 shrink-0 animate-spin text-indigo-400" />
                                    ) : job.status === 'queued' ? (
                                        <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-400" />
                                    ) : (
                                        <AlertCircle className="h-4 w-4 shrink-0 text-rose-400" />
                                    )}
                                    <div className="min-w-0">
                                        <p className="truncate font-bold text-white">{job.pageTitle}</p>
                                        <p className="text-[11px] text-slate-400">
                                            {job.status === 'uploading' &&
                                                `Uploading ${(job.totalBytes / (1024 * 1024)).toFixed(1)} MB… ${job.progress}%`}
                                            {job.status === 'submitting' && 'Queueing submission…'}
                                            {job.status === 'queued' && 'Submitted! Processing in background.'}
                                            {job.status === 'failed' && 'Upload failed'}
                                        </p>
                                    </div>
                                </div>

                                {(job.status === 'queued' || job.status === 'failed') && (
                                    <button
                                        type="button"
                                        onClick={() => dismissJob(job.id)}
                                        className="rounded p-1 text-slate-500 hover:text-white"
                                        aria-label="Dismiss upload status"
                                    >
                                        <X className="h-3.5 w-3.5" />
                                    </button>
                                )}
                            </div>

                            {(job.status === 'uploading' || job.status === 'submitting') && (
                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-slate-800">
                                    <div
                                        className="h-full rounded-full bg-gradient-to-r from-indigo-500 to-emerald-400 transition-all duration-200"
                                        style={{ width: `${job.progress}%` }}
                                    />
                                </div>
                            )}

                            {job.status === 'failed' && (
                                <div className="space-y-2">
                                    {job.error && <p className="text-[11px] text-rose-300">{job.error}</p>}
                                    <button
                                        type="button"
                                        onClick={() => retryJob(job.id)}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-indigo-500"
                                    >
                                        <RefreshCw className="h-3 w-3" />
                                        <span>Retry Upload</span>
                                    </button>
                                </div>
                            )}

                            {job.status === 'uploading' && (
                                <p className="flex items-center gap-1 text-[10px] text-slate-500">
                                    <UploadCloud className="h-3 w-3" />
                                    <span>You can keep testing other pages while this uploads.</span>
                                </p>
                            )}
                        </div>
                    ))}
                </div>
            )}
        </UploadManagerContext.Provider>
    );
}

export function useUploadManager(): UploadManagerContextValue {
    const context = useContext(UploadManagerContext);
    if (!context) {
        throw new Error('useUploadManager must be used within UploadManagerProvider');
    }

    return context;
}
