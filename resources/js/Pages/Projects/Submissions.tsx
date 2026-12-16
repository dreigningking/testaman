import React from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { ArrowLeft, FileText, Image, Trash2, Video } from 'lucide-react';

interface Attachment {
    id: number;
    original_name: string;
    mime_type: string;
    file_size: number;
    url: string;
}

interface Submission {
    id: number;
    feedback: string;
    submitted_at: string;
    user_id: number;
    user: { name: string };
    test_profile: { device_type: string; operating_system: string; browser?: string | null };
    test_path?: { name: string } | null;
    page: { title: string };
    section?: { title: string } | null;
    attachments: Attachment[];
}

interface Props {
    project: { id: number; name: string };
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    currentUserId: number;
    submissions: {
        data: Submission[];
        links: Array<{ url: string | null; label: string; active: boolean }>;
        current_page: number;
        last_page: number;
    };
}

export default function Submissions({ project, userRole, currentUserId, submissions }: Props) {
    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`${project.name} - Test Submissions`} />
            <div className="mx-auto max-w-5xl space-y-6">
                <div className="flex items-center justify-between gap-4">
                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-extrabold text-white">
                            <FileText className="h-7 w-7 text-emerald-400" />
                            {userRole === 'TESTER' ? 'My test submissions' : 'Test submissions'}
                        </h1>
                        <p className="mt-1 text-sm text-slate-400">{project.name}</p>
                    </div>
                    <Link href={route('projects.show', project.id)} className="inline-flex items-center gap-2 rounded-xl border border-slate-700 bg-slate-800 px-3 py-2 text-xs font-semibold text-slate-200 hover:bg-slate-700">
                        <ArrowLeft className="h-4 w-4" />
                        Project
                    </Link>
                </div>

                {submissions.data.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-700 bg-slate-900/50 p-8 text-center text-sm text-slate-400">
                        No test submissions yet.
                    </div>
                ) : submissions.data.map((submission) => (
                    <article key={submission.id} className="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/60 p-5">
                        <header className="flex flex-col gap-2 border-b border-slate-800 pb-3 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <h2 className="text-sm font-bold text-white">{submission.page.title}{submission.section ? ` · ${submission.section.title}` : ''}</h2>
                                <p className="mt-1 text-xs text-slate-400">
                                    {submission.user.name} · {submission.test_path?.name ?? 'Project pages'} · {submission.test_profile.device_type} / {submission.test_profile.operating_system}
                                </p>
                            </div>
                            <div className="flex items-center gap-3 text-xs text-slate-500">
                                <time>{new Date(submission.submitted_at).toLocaleString()}</time>
                                {submission.user_id === currentUserId && (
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
                        <div className="grid gap-3 sm:grid-cols-2">
                            {submission.attachments.map((attachment) => (
                                <a
                                    key={attachment.id}
                                    href={attachment.url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="flex items-center gap-3 overflow-hidden rounded-xl border border-slate-800 bg-slate-950/60 p-3 text-xs text-slate-300 hover:border-indigo-500/40"
                                >
                                    {attachment.mime_type.startsWith('image/')
                                        ? <Image className="h-5 w-5 shrink-0 text-indigo-300" />
                                        : <Video className="h-5 w-5 shrink-0 text-rose-300" />}
                                    <span className="min-w-0 flex-1 truncate">{attachment.original_name}</span>
                                    <span className="shrink-0 text-slate-500">{(attachment.file_size / 1024 / 1024).toFixed(1)} MB</span>
                                </a>
                            ))}
                        </div>
                    </article>
                ))}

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
        </AuthenticatedLayout>
    );
}
