import React, { useState, useRef, useEffect } from 'react';
import { Video, Disc, StopCircle, Trash2, CheckCircle2, AlertCircle, Play, Mic, Monitor, ShieldAlert, ExternalLink, Volume2 } from 'lucide-react';

interface Props {
    onRecordingComplete: (file: File) => void;
    onClearRecording?: () => void;
}

export default function ScreenRecorder({ onRecordingComplete, onClearRecording }: Props) {
    const [isRecording, setIsRecording] = useState(false);
    const [recordingTime, setRecordingTime] = useState(0);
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

    const stopCaptureStreams = () => {
        streamRef.current?.getTracks().forEach((track) => track.stop());
        sourceStreamsRef.current.forEach((stream) => stream.getTracks().forEach((track) => track.stop()));
        sourceStreamsRef.current = [];
        streamRef.current = null;
    };

    useEffect(() => {
        const hasMediaDevices = typeof navigator !== 'undefined' && 
            !!navigator.mediaDevices && 
            typeof navigator.mediaDevices.getDisplayMedia === 'function';
        
        setIsSupported(hasMediaDevices);

        return () => {
            if (timerIntervalRef.current) clearInterval(timerIntervalRef.current);
            if (audioCtxRef.current) {
                void audioCtxRef.current.close();
            }
            stopCaptureStreams();
        };
    }, []);

    const startRecording = async () => {
        setErrorMsg(null);
        recordedChunksRef.current = [];
        setHasAudioTrack(false);
        sourceStreamsRef.current = [];

        if (!navigator.mediaDevices || typeof navigator.mediaDevices.getDisplayMedia !== 'function') {
            setIsSupported(false);
            setErrorMsg('Screen recording requires HTTPS or http://localhost:8000.');
            return;
        }

        try {
            // Request screen display media (tab, window, or desktop) with audio
            const displayStream = await navigator.mediaDevices.getDisplayMedia({
                video: {
                    width: { ideal: 1920 },
                    height: { ideal: 1080 },
                    frameRate: { ideal: 30 }
                },
                audio: true,
            });
            sourceStreamsRef.current.push(displayStream);

            // Web Audio API Context for mixing Microphone + System Audio into 1 clean track
            const audioCtx = new AudioContext();
            audioCtxRef.current = audioCtx;
            const audioDestination = audioCtx.createMediaStreamDestination();
            let audioCount = 0;

            // 1. Connect display/system audio if shared by user
            if (displayStream.getAudioTracks().length > 0) {
                const displayAudioSource = audioCtx.createMediaStreamSource(new MediaStream(displayStream.getAudioTracks()));
                displayAudioSource.connect(audioDestination);
                audioCount++;
            }

            // 2. Request microphone audio and mix together
            try {
                if (navigator.mediaDevices && typeof navigator.mediaDevices.getUserMedia === 'function') {
                    const micStream = await navigator.mediaDevices.getUserMedia({ audio: true });
                    sourceStreamsRef.current.push(micStream);
                    if (micStream.getAudioTracks().length > 0) {
                        const micAudioSource = audioCtx.createMediaStreamSource(micStream);
                        micAudioSource.connect(audioDestination);
                        audioCount++;
                    }
                }
            } catch (micErr) {
                console.log('Microphone audio track not added:', micErr);
                setErrorMsg('Screen recording is active, but microphone audio was not allowed. You can continue without voice audio.');
            }

            setHasAudioTrack(audioCount > 0);

            // Create final combined stream with video track + single mixed audio track
            const finalAudioTracks = audioDestination.stream.getAudioTracks();
            const tracksToCombine = [
                ...displayStream.getVideoTracks(),
                ...finalAudioTracks
            ];

            const combinedStream = new MediaStream(tracksToCombine);
            streamRef.current = combinedStream;

            // Detect supported MIME types for video & audio recording
            let mimeType = 'video/webm;codecs=vp9,opus';
            if (typeof MediaRecorder !== 'undefined' && !MediaRecorder.isTypeSupported(mimeType)) {
                mimeType = 'video/webm;codecs=vp8,opus';
                if (!MediaRecorder.isTypeSupported(mimeType)) {
                    mimeType = 'video/webm';
                }
            }

            const mediaRecorder = new MediaRecorder(combinedStream, { mimeType });
            mediaRecorderRef.current = mediaRecorder;

            mediaRecorder.ondataavailable = (event) => {
                if (event.data && event.data.size > 0) {
                    recordedChunksRef.current.push(event.data);
                }
            };

            mediaRecorder.onstop = () => {
                if (timerIntervalRef.current) clearInterval(timerIntervalRef.current);

                const blob = new Blob(recordedChunksRef.current, { type: 'video/webm' });
                if (blob.size === 0) {
                    setErrorMsg('The browser did not provide any recording data. Try recording again or attach a screenshot.');
                    setIsRecording(false);
                    stopCaptureStreams();
                    return;
                }

                const file = new File([blob], `screen-recording-${Date.now()}.webm`, { type: 'video/webm' });
                
                const url = URL.createObjectURL(blob);
                setVideoPreviewUrl(url);
                setRecordedFile(file);
                setIsRecording(false);
                onRecordingComplete(file);

                stopCaptureStreams();
                if (audioCtxRef.current) {
                    void audioCtxRef.current.close();
                }
            };

            // If user stops sharing via native browser bar ("Stop Sharing")
            displayStream.getVideoTracks()[0].onended = () => {
                if (mediaRecorderRef.current && mediaRecorderRef.current.state !== 'inactive') {
                    mediaRecorderRef.current.stop();
                }
            };

            mediaRecorder.start(1000); // collect 1s chunks
            setIsRecording(true);
            setRecordingTime(0);

            timerIntervalRef.current = setInterval(() => {
                setRecordingTime(prev => prev + 1);
            }, 1000);

        } catch (err: unknown) {
            console.error('Error starting screen recording:', err);
            const message = err instanceof Error ? err.message : 'Could not start screen recording.';
            setErrorMsg(err instanceof DOMException && err.name === 'NotAllowedError'
                ? 'Screen sharing was denied or canceled. Allow screen sharing in your browser, or attach a screenshot instead.'
                : message);
            stopCaptureStreams();
        }
    };

    const stopRecording = () => {
        if (mediaRecorderRef.current && mediaRecorderRef.current.state !== 'inactive') {
            mediaRecorderRef.current.stop();
        }
    };

    const clearRecording = () => {
        if (videoPreviewUrl) {
            URL.revokeObjectURL(videoPreviewUrl);
        }
        setVideoPreviewUrl(null);
        setRecordedFile(null);
        setRecordingTime(0);
        if (onClearRecording) onClearRecording();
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
                        <span>REC {formatTime(recordingTime)}</span>
                    </div>
                )}
            </div>

            {/* Insecure Context / Unsupported Warning */}
            {!isSupported && (
                <div className="bg-amber-500/10 border border-amber-500/20 text-amber-300 text-xs p-3 rounded-xl space-y-2">
                    <div className="flex items-center space-x-2 font-bold text-amber-400">
                        <ShieldAlert className="w-4 h-4 shrink-0" />
                        <span>Browser Security Notice</span>
                    </div>
                    <p className="text-[11px] leading-relaxed text-slate-300">
                        Live screen recording requires a <strong>Secure Origin</strong> (<code className="bg-slate-900 px-1 py-0.5 rounded text-amber-300">localhost</code> or <code className="bg-slate-900 px-1 py-0.5 rounded text-amber-300">HTTPS</code>).
                    </p>
                    <div className="pt-1">
                        <a
                            href={`http://localhost:${typeof window !== 'undefined' ? window.location.port || '8000' : '8000'}${typeof window !== 'undefined' ? window.location.pathname : ''}`}
                            className="inline-flex items-center space-x-1 bg-amber-500/20 hover:bg-amber-500/30 text-amber-300 px-2.5 py-1 rounded-lg text-[11px] font-semibold border border-amber-500/30 transition-colors"
                        >
                            <span>Open via http://localhost:{typeof window !== 'undefined' ? window.location.port || '8000' : '8000'}</span>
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

            {/* Actions & Preview state */}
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
                            <span>{hasAudioTrack ? 'Capturing Screen + Mixed Audio...' : 'Capturing Screen...'}</span>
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
                            <span>Screen Recording Ready ({recordedFile ? (recordedFile.size / (1024 * 1024)).toFixed(2) : 0} MB)</span>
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
