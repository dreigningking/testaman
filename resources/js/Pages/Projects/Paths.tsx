import React, { useMemo, useState } from 'react';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import {
    AlertCircle,
    ArrowRight,
    Check,
    CheckCircle2,
    Edit3,
    FileText,
    PlayCircle,
    Plus,
    Search,
    Smartphone,
    Trash2,
    X,
} from 'lucide-react';

interface TestPathSummary {
    id: number;
    slug: string;
    name: string;
    pages_count: number;
    user_tests_count: number;
}

interface Props {
    project: { id: number; slug: string; name: string };
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
    paths: TestPathSummary[];
    profilesCount: number;
}

export default function Paths({ project, userRole, paths, profilesCount }: Props) {
    const pageErrors = (usePage().props.errors ?? {}) as Record<string, string>;
    const actionError = pageErrors.error || pageErrors.test_path_id;

    const [searchTerm, setSearchTerm] = useState('');
    const [editingPathId, setEditingPathId] = useState<number | null>(null);
    const [editingPathName, setEditingPathName] = useState('');
    const { data, setData, post, processing, errors, reset } = useForm({ name: '' });
    const canEdit = userRole === 'ADMIN' || userRole === 'DEVELOPER';

    const filteredPaths = useMemo(() => {
        const needle = searchTerm.trim().toLowerCase();
        if (!needle) {
            return paths;
        }
        return paths.filter((path) => path.name.toLowerCase().includes(needle));
    }, [paths, searchTerm]);

    const savePathName = (event: React.FormEvent, pathSlug: string) => {
        event.preventDefault();
        router.put(
            route('projects.paths.update', [project.slug, pathSlug]),
            { name: editingPathName },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setEditingPathId(null);
                    setEditingPathName('');
                },
            },
        );
    };

    const createPath = (event: React.FormEvent) => {
        event.preventDefault();
        post(route('projects.paths.store', project.slug), {
            onSuccess: () => reset(),
        });
    };

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`${project.name} - Testing Paths`} />

            <div className="mx-auto max-w-6xl space-y-8">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 className="flex items-center gap-2 text-2xl font-extrabold text-white">
                            <PlayCircle className="h-7 w-7 text-indigo-400" />
                            <span>Testing paths</span>
                        </h1>
                        <p className="mt-1 text-sm text-slate-400">
                            Select a testing path to view its pages, required test profiles, and your testing progress.
                        </p>
                    </div>
                    <div className="flex items-center gap-2 text-xs text-slate-400">
                        <span className="inline-flex items-center gap-1.5 rounded-xl border border-slate-800 bg-slate-900/70 px-3 py-1.5">
                            <PlayCircle className="h-3.5 w-3.5 text-indigo-400" />
                            <span>
                                <strong className="text-white">{paths.length}</strong> {paths.length === 1 ? 'path' : 'paths'}
                            </span>
                        </span>
                        <span className="inline-flex items-center gap-1.5 rounded-xl border border-slate-800 bg-slate-900/70 px-3 py-1.5">
                            <Smartphone className="h-3.5 w-3.5 text-purple-400" />
                            <span>
                                <strong className="text-white">{profilesCount}</strong>{' '}
                                {profilesCount === 1 ? 'required profile' : 'required profiles'}
                            </span>
                        </span>
                    </div>
                </div>

                {actionError && (
                    <div className="flex items-center gap-2 rounded-xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-200">
                        <AlertCircle className="h-4 w-4 shrink-0" />
                        <span>{actionError}</span>
                    </div>
                )}

                {canEdit && (
                    <form
                        onSubmit={createPath}
                        className="flex flex-col gap-3 rounded-2xl border border-slate-800 bg-slate-900/60 p-5 sm:flex-row"
                    >
                        <div className="flex-1">
                            <label htmlFor="path-name" className="mb-1 block text-xs font-semibold text-slate-300">
                                Create a new testing path
                            </label>
                            <input
                                id="path-name"
                                value={data.name}
                                onChange={(event) => setData('name', event.target.value)}
                                required
                                maxLength={255}
                                placeholder="e.g. New customer checkout"
                                className="w-full rounded-xl border border-slate-700 bg-slate-950 px-3.5 py-2.5 text-sm text-slate-100"
                            />
                            {errors.name && <p className="mt-1 text-xs text-rose-400">{errors.name}</p>}
                        </div>
                        <button
                            type="submit"
                            disabled={processing}
                            className="inline-flex items-center justify-center gap-2 self-end rounded-xl bg-indigo-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                        >
                            <Plus className="h-4 w-4" />
                            <span>{processing ? 'Creating…' : 'Create path'}</span>
                        </button>
                    </form>
                )}

                {paths.length > 5 && (
                    <div className="relative max-w-md">
                        <Search className="pointer-events-none absolute left-3.5 top-2.5 h-4 w-4 text-slate-500" />
                        <input
                            type="text"
                            placeholder="Search testing paths..."
                            value={searchTerm}
                            onChange={(event) => setSearchTerm(event.target.value)}
                            className="w-full rounded-xl border border-slate-800 bg-slate-900/80 py-2 pl-10 pr-4 text-sm text-slate-200 placeholder-slate-500"
                        />
                    </div>
                )}

                {paths.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-700 bg-slate-900/50 p-10 text-center text-sm text-slate-400">
                        No testing paths have been configured yet.
                    </div>
                ) : filteredPaths.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-slate-700 bg-slate-900/50 p-8 text-center text-sm text-slate-400">
                        No testing paths match “{searchTerm}”.
                    </div>
                ) : (
                    <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                        {filteredPaths.map((path) => (
                            <div
                                key={path.id}
                                className="group flex flex-col justify-between rounded-2xl border border-slate-800 bg-slate-900/60 p-5 transition hover:border-indigo-500/50 hover:shadow-xl hover:shadow-indigo-500/5"
                            >
                                <div className="space-y-4">
                                    <div className="flex items-start justify-between gap-2">
                                        {editingPathId === path.id ? (
                                            <div className="min-w-0 flex-1 space-y-1">
                                                <form
                                                    onSubmit={(event) => savePathName(event, path.slug)}
                                                    className="flex items-center gap-1.5"
                                                >
                                                    <input
                                                        type="text"
                                                        required
                                                        maxLength={255}
                                                        value={editingPathName}
                                                        onChange={(event) => setEditingPathName(event.target.value)}
                                                        className="min-w-0 flex-1 rounded-xl border border-slate-700 bg-slate-950 px-3 py-1.5 text-sm text-slate-100"
                                                    />
                                                    <button
                                                        type="submit"
                                                        className="rounded-lg bg-indigo-600 p-1.5 text-white hover:bg-indigo-500"
                                                        aria-label="Save path name"
                                                    >
                                                        <Check className="h-4 w-4" />
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setEditingPathId(null);
                                                            setEditingPathName('');
                                                        }}
                                                        className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-800 hover:text-white"
                                                        aria-label="Cancel rename"
                                                    >
                                                        <X className="h-4 w-4" />
                                                    </button>
                                                </form>
                                                {pageErrors.name && (
                                                    <p className="text-xs text-rose-400">{pageErrors.name}</p>
                                                )}
                                            </div>
                                        ) : (
                                            <Link
                                                href={route('projects.paths.show', [project.slug, path.slug])}
                                                className="min-w-0 flex-1"
                                            >
                                                <h2 className="truncate text-base font-bold text-white transition group-hover:text-indigo-300">
                                                    {path.name}
                                                </h2>
                                                <p className="mt-0.5 truncate font-mono text-[11px] text-slate-500">
                                                    /{path.slug}
                                                </p>
                                            </Link>
                                        )}

                                        {canEdit && editingPathId !== path.id && (
                                            <div className="flex shrink-0 items-center gap-1">
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setEditingPathId(path.id);
                                                        setEditingPathName(path.name);
                                                    }}
                                                    className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-800 hover:text-indigo-300"
                                                    aria-label={`Rename ${path.name}`}
                                                >
                                                    <Edit3 className="h-4 w-4" />
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        if (confirm(`Delete the "${path.name}" path?`)) {
                                                            router.delete(
                                                                route('projects.paths.destroy', [project.slug, path.slug]),
                                                            );
                                                        }
                                                    }}
                                                    className="rounded-lg p-1.5 text-slate-400 hover:bg-rose-500/10 hover:text-rose-300"
                                                    aria-label={`Delete ${path.name}`}
                                                >
                                                    <Trash2 className="h-4 w-4" />
                                                </button>
                                            </div>
                                        )}
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2 text-xs">
                                        <span className="inline-flex items-center gap-1.5 rounded-lg border border-slate-800 bg-slate-950/70 px-2.5 py-1 text-slate-300">
                                            <FileText className="h-3.5 w-3.5 text-indigo-400" />
                                            <span>
                                                {path.pages_count} {path.pages_count === 1 ? 'page' : 'pages'}
                                            </span>
                                        </span>
                                        <span
                                            className={`inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 ${
                                                path.user_tests_count > 0
                                                    ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300'
                                                    : 'border-slate-800 bg-slate-950/70 text-slate-400'
                                            }`}
                                        >
                                            <CheckCircle2 className="h-3.5 w-3.5" />
                                            <span>
                                                {path.user_tests_count}{' '}
                                                {path.user_tests_count === 1 ? 'test' : 'tests'} done
                                            </span>
                                        </span>
                                    </div>
                                </div>

                                <div className="mt-5 border-t border-slate-800/80 pt-3.5">
                                    <Link
                                        href={route('projects.paths.show', [project.slug, path.slug])}
                                        className="inline-flex w-full items-center justify-between rounded-xl bg-slate-800/80 px-3.5 py-2 text-xs font-semibold text-indigo-300 transition hover:bg-indigo-600 hover:text-white"
                                    >
                                        <span>Open Path Details</span>
                                        <ArrowRight className="h-4 w-4 transition-transform group-hover:translate-x-0.5" />
                                    </Link>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </AuthenticatedLayout>
    );
}
