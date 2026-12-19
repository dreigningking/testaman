import React, { useState, useRef, useEffect } from 'react';
import { Video, Disc, StopCircle, Trash2, CheckCircle2, AlertCircle, Mic, Monitor, ShieldAlert, ExternalLink, Volume2 } from 'lucide-react';

interface Props {
    onRecordingComplete: (file: File) => void;
    onClearRecording?: () => void;
    resetKey?: number;
}

export default function ScreenRecorder({ onRecordingComplete, onClearRecording, resetKey = 0 }: Props) {
    const [isRecording, setIsRecording] = useState(false);
    const [recordingTime, setRecordingTime] = useState(0);
    const [recordedBytes, setRecordedBytes] = useState(0);
    const [videoPreviewUrl, setVideoPreviewUrl] = useState<string | null>(null);
    const [recordedFile, setRecordedFile] = useState<File | null>(null);
    const [errorMsg, setErrorMsg] = useState<string | null>(null);
    const [isSupported, setIsSupported] = useState<boolean>(true);
    const [hasAudioTrack, setHasAudioTrack] = useState<boolean>(false);

    const mediaRecorderRef = useRef<MediaRecorder | null>(null);
    const recordedChunksRef = useRef<Blob[]>([]);
    const timerIntervalRef = useRef<ReturnType<typeof setInterval> | null>(null);
    const streamRef = useRef<MediaStream | null>(null);
    const sourceStreamsRef = useRef<MediaStream[]>([]);
    const audioCtxRef = useRef<AudioContext | null>(null);
    const previewUrlRef = useRef<string | null>(null);
    const onRecordingCompleteRef = useRef(onRecordingComplete);
    const onClearRecordingRef = useRef(onClearRecording);

    useEffect(() => {
        onRecordingCompleteRef.current = onRecordingComplete;
        onClearRecordingRef.current = onClearRecording;
    }, [onRecordingComplete, onClearRecording]);

    const stopCaptureStreams = () => {
        streamRef.current?.getTracks().forEach((track) => track.stop());
        sourceStreamsRef.current.forEach((stream) => stream.getTracks().forEach((track) => track.stop()));
        sourceStreamsRef.current = [];
        streamRef.current = null;
    };

    useEffect(() => {
        const hasMediaDevices =
            typeof navigator !== 'undefined' &&
            !!navigator.mediaDevices &&
            typeof navigator.mediaDevices.getDisplayMedia === 'function' &&
            typeof MediaRecorder !== 'undefined';

        setIsSupported(hasMediaDevices);

        return () => {
            if (timerIntervalRef.current) clearInterval(timerIntervalRef.current);
            if (previewUrlRef.current) {
                URL.revokeObjectURL(previewUrlRef.current);
                previewUrlRef.current = null;
            }
            if (audioCtxRef.current) {
                void audioCtxRef.current.close();
                audioCtxRef.current = null;
            }
            stopCaptureStreams();
        };
    }, []);

    useEffect(() => {
        if (resetKey === 0) {
            return;
        }
        if (previewUrlRef.current) {
            URL.revokeObjectURL(previewUrlRef.current);
            previewUrlRef.current = null;
        }
        setVideoPreviewUrl(null);
        setRecordedFile(null);
        setRecordingTime(0);
    }, [resetKey]);

    const pickSupportedMimeType = (withAudio: boolean): string | undefined => {
        if (typeof MediaRecorder === 'undefined' || typeof MediaRecorder.isTypeSupported !== 'function') {
            return undefined;
        }

        const candidates = withAudio
            ? ['video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm', 'video/mp4']
            : ['video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm', 'video/mp4'];

        return candidates.find((candidate) => MediaRecorder.isTypeSupported(candidate));
    };

    const startRecording = async () => {
        setErrorMsg(null);
        recordedChunksRef.current = [];
        setHasAudioTrack(false);
        sourceStreamsRef.current = [];

        if (
            !navigator.mediaDevices ||
            typeof navigator.mediaDevices.getDisplayMedia !== 'function' ||
            typeof MediaRecorder === 'undefined'
        ) {
            setIsSupported(false);
            setErrorMsg('Screen recording requires a modern browser over HTTPS or localhost.');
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
                throw new Error('No video track was captured from the selected screen.');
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
                setErrorMsg('Screen recording is active without microphone audio.');
            }

            const tracksToCombine: MediaStreamTrack[] = [...videoTracks];
            const hasAudio = audioSourceStreams.length > 0;
            setHasAudioTrack(hasAudio);

            if (hasAudio) {
                if (audioSourceStreams.length === 1) {
                    tracksToCombine.push(...audioSourceStreams[0].getAudioTracks());
                } else {
                    const audioCtx = new AudioContext();
                    audioCtxRef.current = audioCtx;
                    if (audioCtx.state === 'suspended') {
                        await audioCtx.resume();
                    }
                    const audioDestination = audioCtx.createMediaStreamDestination();
                    for (const src of audioSourceStreams) {
                        audioCtx.createMediaStreamSource(src).connect(audioDestination);
                    }
                    tracksToCombine.push(...audioDestination.stream.getAudioTracks());
                }
            }

            const combinedStream = new MediaStream(tracksToCombine);
            streamRef.current = combinedStream;

            const selectedMime = pickSupportedMimeType(hasAudio);
            const recorderOptions: MediaRecorderOptions = {
                videoBitsPerSecond: 1_500_000,
                ...(hasAudio ? { audioBitsPerSecond: 96_000 } : {}),
                ...(selectedMime ? { mimeType: selectedMime } : {}),
            };
            const mediaRecorder = new MediaRecorder(combinedStream, recorderOptions);
            mediaRecorderRef.current = mediaRecorder;

            mediaRecorder.ondataavailable = (event) => {
                if (event.data && event.data.size > 0) {
                    recordedChunksRef.current.push(event.data);
                    setRecordedBytes((prev) => prev + event.data.size);
                }
            };

            mediaRecorder.onstop = () => {
                if (timerIntervalRef.current) {
                    clearInterval(timerIntervalRef.current);
                    timerIntervalRef.current = null;
                }

                const resolvedMime = (mediaRecorder.mimeType || selectedMime || 'video/webm').toLowerCase();
                const isMp4 = resolvedMime.includes('mp4');
                const normalizedMime = isMp4 ? 'video/mp4' : 'video/webm';
                const extension = isMp4 ? 'mp4' : 'webm';

                const blob = new Blob(recordedChunksRef.current, { type: normalizedMime });
                if (blob.size === 0) {
                    setErrorMsg('The browser did not provide any recording data. Try recording again or capture a screenshot.');
                    setIsRecording(false);
                    stopCaptureStreams();
                    return;
                }

                const file = new File([blob], `screen-recording-${Date.now()}.${extension}`, {
                    type: normalizedMime,
                });

                if (previewUrlRef.current) {
                    URL.revokeObjectURL(previewUrlRef.current);
                }
                const url = URL.createObjectURL(blob);
                previewUrlRef.current = url;
                setVideoPreviewUrl(url);
                setRecordedFile(file);
                setIsRecording(false);
                onRecordingCompleteRef.current(file);

                stopCaptureStreams();
                if (audioCtxRef.current) {
                    void audioCtxRef.current.close();
                    audioCtxRef.current = null;
                }
            };

            videoTracks[0].onended = () => {
                if (mediaRecorderRef.current && mediaRecorderRef.current.state !== 'inactive') {
                    mediaRecorderRef.current.stop();
                }
            };

            mediaRecorder.start(1000);
            setIsRecording(true);
            setRecordingTime(0);
            setRecordedBytes(0);

            timerIntervalRef.current = setInterval(() => {
                setRecordingTime((prev) => prev + 1);
            }, 1000);
        } catch (err: unknown) {
            const message = err instanceof Error ? err.message : 'Could not start screen recording.';
            setErrorMsg(
                err instanceof DOMException && err.name === 'NotAllowedError'
                    ? 'Screen sharing was denied or canceled. Allow screen sharing in your browser, or capture/attach a screenshot instead.'
                    : message,
            );
            stopCaptureStreams();
            if (audioCtxRef.current) {
                void audioCtxRef.current.close();
                audioCtxRef.current = null;
            }
        }
    };

    const stopRecording = () => {
        if (mediaRecorderRef.current && mediaRecorderRef.current.state !== 'inactive') {
            mediaRecorderRef.current.stop();
        }
    };

    const clearRecording = () => {
        if (previewUrlRef.current) {
            URL.revokeObjectURL(previewUrlRef.current);
            previewUrlRef.current = null;
        }
        setVideoPreviewUrl(null);
        setRecordedFile(null);
        setRecordingTime(0);
        if (onClearRecordingRef.current) {
            onClearRecordingRef.current();
        }
    };

    const formatTime = (seconds: number) => {
        const mins = Math.floor(seconds / 60);
        const secs = seconds % 60;
        return `${mins.toString().padStart(2, '0')}:${secs.toString().padStart(2, '0')}`;
    };

    return (
        <div className="bg-slate-950/80 border border-slate-800 rounded-2xl p-4 space-y-3">
            <div className="flex items-center justify-between">
                <div className="flex items-center space-x-2">
                    <Monitor className="w-4 h-4 text-indigo-400" />
                    <span className="text-xs font-bold text-white">Screen & Audio Recorder</span>
                </div>
                {isRecording && (
                    <div className="flex items-center space-x-2 bg-rose-500/20 border border-rose-500/30 px-3 py-1 rounded-full text-rose-400 text-xs font-mono font-bold animate-pulse">
                        <Disc className="w-3.5 h-3.5 animate-spin" />
                        <span>
                            REC {formatTime(recordingTime)} · {(recordedBytes / (1024 * 1024)).toFixed(1)} MB
                        </span>
                    </div>
                )}
            </div>

            {!isSupported && (
                <div className="bg-amber-500/10 border border-amber-500/20 text-amber-300 text-xs p-3 rounded-xl space-y-2">
                    <div className="flex items-center space-x-2 font-bold text-amber-400">
                        <ShieldAlert className="w-4 h-4 shrink-0" />
                        <span>Browser Security Notice</span>
                    </div>
                    <p className="text-[11px] leading-relaxed text-slate-300">
                        Live screen recording requires a <strong>Secure Origin</strong> (
                        <code className="bg-slate-900 px-1 py-0.5 rounded text-amber-300">localhost</code> or{' '}
                        <code className="bg-slate-900 px-1 py-0.5 rounded text-amber-300">HTTPS</code>).
                    </p>
                    <div className="pt-1">
                        <a
                            href={`http://localhost:${typeof window !== 'undefined' ? window.location.port || '8000' : '8000'}${typeof window !== 'undefined' ? window.location.pathname : ''}`}
                            className="inline-flex items-center space-x-1 bg-amber-500/20 hover:bg-amber-500/30 text-amber-300 px-2.5 py-1 rounded-lg text-[11px] font-semibold border border-amber-500/30 transition-colors"
                        >
                            <span>
                                Open via http://localhost:{typeof window !== 'undefined' ? window.location.port || '8000' : '8000'}
                            </span>
                            <ExternalLink className="w-3 h-3" />
                        </a>
                    </div>
                </div>
            )}

            {errorMsg && isSupported && (
                <div className="flex items-center space-x-2 bg-rose-500/10 border border-rose-500/20 text-rose-300 text-xs p-2.5 rounded-xl">
                    <AlertCircle className="w-4 h-4 shrink-0 text-rose-400" />
                    <span>{errorMsg}</span>
                </div>
            )}

            {isSupported && !isRecording && !videoPreviewUrl && (
                <div className="space-y-2">
                    <p className="text-[11px] text-slate-400">
                        Choose the target website tab in the browser picker. If the browser offers audio sharing, enable it; microphone access will be requested separately.
                    </p>
                    <button
                        type="button"
                        onClick={startRecording}
                        className="w-full inline-flex items-center justify-center space-x-2 bg-gradient-to-r from-rose-600 via-rose-500 to-indigo-600 hover:from-rose-500 hover:to-indigo-500 text-white font-semibold text-xs py-2.5 px-4 rounded-xl shadow-lg shadow-rose-500/20 transition-all hover:scale-[1.01]"
                    >
                        <Video className="w-4 h-4" />
                        <span>Start Screen Recording</span>
                    </button>
                </div>
            )}

            {isRecording && (
                <div className="space-y-3 pt-1">
                    <div className="bg-slate-900 border border-slate-800 rounded-xl p-3 flex items-center justify-between text-xs">
                        <div className="flex items-center space-x-2 text-slate-300">
                            {hasAudioTrack ? (
                                <Volume2 className="w-4 h-4 text-emerald-400 animate-pulse" />
                            ) : (
                                <Mic className="w-4 h-4 text-indigo-400 animate-pulse" />
                            )}
                            <span>{hasAudioTrack ? 'Capturing Screen + Audio...' : 'Capturing Screen...'}</span>
                        </div>
                        <button
                            type="button"
                            onClick={stopRecording}
                            className="inline-flex items-center space-x-1.5 bg-rose-600 hover:bg-rose-500 text-white font-bold text-xs px-3.5 py-1.5 rounded-lg shadow-md transition-colors"
                        >
                            <StopCircle className="w-4 h-4" />
                            <span>Stop & Save Clip</span>
                        </button>
                    </div>
                </div>
            )}

            {videoPreviewUrl && !isRecording && (
                <div className="space-y-2 pt-1 animate-in fade-in duration-200">
                    <div className="flex items-center justify-between text-xs text-slate-300">
                        <span className="flex items-center space-x-1.5 text-emerald-400 font-semibold">
                            <CheckCircle2 className="w-4 h-4" />
                            <span>
                                Screen Recording Ready ({recordedFile ? (recordedFile.size / (1024 * 1024)).toFixed(2) : 0} MB)
                            </span>
                        </span>
                        <button
                            type="button"
                            onClick={clearRecording}
                            className="text-xs text-rose-400 hover:text-rose-300 font-semibold flex items-center space-x-1"
                        >
                            <Trash2 className="w-3.5 h-3.5" />
                            <span>Remove Clip</span>
                        </button>
                    </div>

                    <div className="relative rounded-xl overflow-hidden border border-slate-800 bg-slate-950 max-h-48 flex items-center justify-center">
                        <video
                            src={videoPreviewUrl}
                            controls
                            autoPlay={false}
                            playsInline
                            className="w-full max-h-48 object-contain rounded-xl"
                        />
                    </div>
                </div>
            )}
        </div>
    );
}
