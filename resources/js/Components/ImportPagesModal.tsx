import React, { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import {
    AlertCircle,
    CheckCircle2,
    Globe,
    Layers,
    Link2,
    Loader2,
    Plus,
    RefreshCw,
    Search,
    Sparkles,
    X,
} from 'lucide-react';

export interface DiscoveredPage {
    url: string;
    title: string;
    description?: string | null;
    image?: string | null;
    features?: string | null;
    suggested_sections: Array<{ title: string; description?: string | null }>;
    already_imported: boolean;
}

interface Props {
    project: { id: number; slug: string; name: string; url?: string | null };
    onClose: () => void;
}

export default function ImportPagesModal({ project, onClose }: Props) {
    const [tab, setTab] = useState<'crawl' | 'urls'>('crawl');
    const [domainUrl, setDomainUrl] = useState(project.url || '');
    const [maxPages, setMaxPages] = useState<number>(100);
    const [bulkText, setBulkText] = useState('');
    const [fetchBulkMetadata, setFetchBulkMetadata] = useState(true);
    const [capturePreference, setCapturePreference] = useState<'video' | 'screenshots'>('video');

    const [scanning, setScanning] = useState(false);
    const [importing, setImporting] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const [crawlId, setCrawlId] = useState<string | null>(null);
    const [discoveredPages, setDiscoveredPages] = useState<DiscoveredPage[]>([]);
    const [selectedUrls, setSelectedUrls] = useState<Set<string>>(new Set());
    const [totalScanned, setTotalScanned] = useState(0);
    const [remainingQueued, setRemainingQueued] = useState(0);
    const [hasMore, setHasMore] = useState(false);
    const [filterText, setFilterText] = useState('');

    const extractError = (err: unknown): string => {
        if (err && typeof err === 'object' && 'response' in err) {
            const response = (err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response;
            const first = response?.data?.errors ? Object.values(response.data.errors).flat()[0] : undefined;
            if (first) return first;
            if (response?.data?.message) return response.data.message;
        }
        return err instanceof Error ? err.message : 'Could not scan the requested URL.';
    };

    const runDomainScan = async (continueExisting = false) => {
        setError(null);
        if (!continueExisting && !domainUrl.trim()) {
            setError('Enter a domain or homepage URL (e.g. https://example.com).');
            return;
        }

        setScanning(true);
        try {
            const payload = continueExisting && crawlId
                ? { mode: 'crawl', crawl_id: crawlId, batch_size: 25 }
                : { mode: 'crawl', url: domainUrl.trim(), batch_size: 25, max_pages: maxPages };

            const response = await window.axios.post(route('projects.pages.discover', project.slug), payload);
            const incoming: DiscoveredPage[] = response.data.pages ?? [];

            setCrawlId(response.data.crawl_id ?? null);
            setTotalScanned(Number(response.data.total_scanned ?? incoming.length));
            setRemainingQueued(Number(response.data.remaining_queued ?? 0));
            setHasMore(Boolean(response.data.has_more));

            if (continueExisting) {
                setDiscoveredPages((prev) => {
                    const existingSet = new Set(prev.map((p) => p.url));
                    const fresh = incoming.filter((p) => !existingSet.has(p.url));
                    return [...prev, ...fresh];
                });
                setSelectedUrls((prev) => {
                    const next = new Set(prev);
                    incoming.forEach((p) => {
                        if (!p.already_imported) {
                            next.add(p.url);
                        }
                    });
                    return next;
                });
            } else {
                setDiscoveredPages(incoming);
                setSelectedUrls(new Set(incoming.filter((p) => !p.already_imported).map((p) => p.url)));
                if (incoming.length === 0) {
                    setError('No HTML pages were found at that URL. If this site is a client-side SPA or behind login, use the "Bulk Paste URLs" tab.');
                }
            }
        } catch (err) {
            setError(extractError(err));
        } finally {
            setScanning(false);
        }
    };

    const runBulkPreview = async () => {
        setError(null);
        const lines = bulkText
            .split(/\r?\n/)
            .map((line) => line.trim())
            .filter(Boolean);

        if (lines.length === 0) {
            setError('Paste at least one URL (one per line).');
            return;
        }

        setScanning(true);
        try {
            const response = await window.axios.post(route('projects.pages.discover', project.slug), {
                mode: 'urls',
                urls: lines.slice(0, 100),
                fetch_metadata: fetchBulkMetadata,
            });
            const incoming: DiscoveredPage[] = response.data.pages ?? [];
            setCrawlId(null);
            setHasMore(false);
            setRemainingQueued(0);
            setTotalScanned(incoming.length);
            setDiscoveredPages(incoming);
            setSelectedUrls(new Set(incoming.filter((p) => !p.already_imported).map((p) => p.url)));
        } catch (err) {
            setError(extractError(err));
        } finally {
            setScanning(false);
        }
    };

    const filteredPages = useMemo(() => {
        const needle = filterText.trim().toLowerCase();
        if (!needle) return discoveredPages;
        return discoveredPages.filter(
            (page) =>
                page.title.toLowerCase().includes(needle) ||
                page.url.toLowerCase().includes(needle),
        );
    }, [discoveredPages, filterText]);

    const importablePages = useMemo(
        () => discoveredPages.filter((p) => !p.already_imported),
        [discoveredPages],
    );

    const toggleUrl = (url: string) => {
        setSelectedUrls((prev) => {
            const next = new Set(prev);
            if (next.has(url)) {
                next.delete(url);
            } else {
                next.add(url);
            }
            return next;
        });
    };

    const selectAllImportable = () => {
        setSelectedUrls(new Set(importablePages.map((p) => p.url)));
    };

    const deselectAll = () => {
        setSelectedUrls(new Set());
    };

    const submitImport = () => {
        const chosen = discoveredPages
            .filter((page) => !page.already_imported && selectedUrls.has(page.url))
            .map((page) => ({
                title: page.title,
                url: page.url,
                description: page.description ?? null,
                image: page.image ?? null,
                features: page.features ?? null,
                suggested_sections: page.suggested_sections ?? [],
            }));

        if (chosen.length === 0) {
            setError('Select at least one new page to import.');
            return;
        }

        setImporting(true);
        router.post(
            route('projects.pages.bulk-import', project.slug),
            {
                capture_preference: capturePreference,
                pages: chosen,
            },
            {
                preserveScroll: true,
                onSuccess: () => onClose(),
                onError: (errors) => {
                    const first = Object.values(errors)[0];
                    setError(first || 'Failed to import selected pages.');
                },
                onFinish: () => setImporting(false),
            },
        );
    };

    const selectedCount = discoveredPages.filter((p) => !p.already_imported && selectedUrls.has(p.url)).length;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/85 p-4 backdrop-blur-sm overflow-y-auto">
            <div className="my-auto flex max-h-[90vh] w-full max-w-3xl flex-col rounded-3xl border border-slate-800 bg-slate-900 p-6 shadow-2xl">
                <div className="flex items-center justify-between border-b border-slate-800 pb-4 shrink-0">
                    <div>
                        <h2 className="flex items-center gap-2 text-base font-bold text-white">
                            <Sparkles className="h-5 w-5 text-indigo-400" />
                            <span>Discover & Import Pages</span>
                        </h2>
                        <p className="mt-1 text-xs text-slate-400">
                            Automatically pull pages, titles, descriptions, and suggested sections from a domain or paste URLs in bulk.
                        </p>
                    </div>
                    <button type="button" onClick={onClose} className="rounded-lg p-1 text-slate-400 hover:text-white">
                        <X className="h-5 w-5" />
                    </button>
                </div>

                {/* Mode Tabs */}
                <div className="flex items-center gap-2 border-b border-slate-800 py-3 shrink-0">
                    <button
                        type="button"
                        onClick={() => {
                            setTab('crawl');
                            setError(null);
                        }}
                        className={`inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold transition ${
                            tab === 'crawl'
                                ? 'bg-indigo-600 text-white'
                                : 'bg-slate-950 text-slate-400 hover:text-white border border-slate-800'
                        }`}
                    >
                        <Globe className="h-3.5 w-3.5" />
                        <span>Scan Domain</span>
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            setTab('urls');
                            setError(null);
                        }}
                        className={`inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-semibold transition ${
                            tab === 'urls'
                                ? 'bg-indigo-600 text-white'
                                : 'bg-slate-950 text-slate-400 hover:text-white border border-slate-800'
                        }`}
                    >
                        <Link2 className="h-3.5 w-3.5" />
                        <span>Bulk Paste URLs</span>
                    </button>
                </div>

                <div className="flex-1 space-y-4 overflow-y-auto py-4">
                    {tab === 'crawl' ? (
                        <div className="space-y-3 rounded-2xl border border-slate-800 bg-slate-950/60 p-4">
                            <div className="grid gap-3 sm:grid-cols-12">
                                <div className="sm:col-span-7">
                                    <label className="mb-1 block text-xs font-semibold text-slate-300">
                                        Website Domain / Starting URL *
                                    </label>
                                    <input
                                        type="text"
                                        placeholder="https://example.com"
                                        value={domainUrl}
                                        onChange={(event) => setDomainUrl(event.target.value)}
                                        className="w-full rounded-xl border border-slate-800 bg-slate-900 px-3.5 py-2 text-sm text-slate-200"
                                    />
                                </div>
                                <div className="sm:col-span-2">
                                    <label className="mb-1 block text-xs font-semibold text-slate-300">Max Pages</label>
                                    <select
                                        value={maxPages}
                                        onChange={(event) => setMaxPages(Number(event.target.value))}
                                        className="w-full rounded-xl border border-slate-800 bg-slate-900 px-3 py-2 text-sm text-slate-200"
                                    >
                                        <option value={25}>25</option>
                                        <option value={50}>50</option>
                                        <option value={100}>100</option>
                                    </select>
                                </div>
                                <div className="sm:col-span-3 flex items-end">
                                    <button
                                        type="button"
                                        onClick={() => void runDomainScan(false)}
                                        disabled={scanning}
                                        className="w-full inline-flex items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 py-2 text-xs font-bold text-white hover:bg-indigo-500 disabled:opacity-50"
                                    >
                                        {scanning ? <Loader2 className="h-4 w-4 animate-spin" /> : <Globe className="h-4 w-4" />}
                                        <span>{scanning ? 'Scanning…' : 'Scan Domain'}</span>
                                    </button>
                                </div>
                            </div>
                            <p className="text-[11px] text-slate-500">
                                Checks sitemap.xml and crawls internal pages in batches of 25. For larger sites, click <strong>Scan Next Batch</strong> below to pull additional new pages without repeating previous results.
                            </p>
                        </div>
                    ) : (
                        <div className="space-y-3 rounded-2xl border border-slate-800 bg-slate-950/60 p-4">
                            <div>
                                <label className="mb-1 block text-xs font-semibold text-slate-300">
                                    Paste URLs (one per line, up to 100)
                                </label>
                                <textarea
                                    rows={4}
                                    placeholder={"https://example.com/dashboard\nhttps://example.com/settings\nhttps://example.com/billing"}
                                    value={bulkText}
                                    onChange={(event) => setBulkText(event.target.value)}
                                    className="w-full rounded-xl border border-slate-800 bg-slate-900 px-3.5 py-2 text-xs font-mono text-slate-200"
                                />
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <label className="inline-flex items-center gap-2 text-xs text-slate-300">
                                    <input
                                        type="checkbox"
                                        checked={fetchBulkMetadata}
                                        onChange={(event) => setFetchBulkMetadata(event.target.checked)}
                                        className="rounded border-slate-700 bg-slate-900 text-indigo-600"
                                    />
                                    <span>Fetch page titles, descriptions & sections automatically</span>
                                </label>
                                <button
                                    type="button"
                                    onClick={() => void runBulkPreview()}
                                    disabled={scanning}
                                    className="inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2 text-xs font-bold text-white hover:bg-indigo-500 disabled:opacity-50"
                                >
                                    {scanning ? <Loader2 className="h-4 w-4 animate-spin" /> : <Link2 className="h-4 w-4" />}
                                    <span>{scanning ? 'Loading…' : 'Load URLs'}</span>
                                </button>
                            </div>
                        </div>
                    )}

                    {error && (
                        <div className="flex items-center gap-2 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-200">
                            <AlertCircle className="h-4 w-4 shrink-0 text-rose-400" />
                            <span>{error}</span>
                        </div>
                    )}

                    {/* Discovered Results */}
                    {discoveredPages.length > 0 && (
                        <div className="space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div className="flex flex-wrap items-center gap-2 text-xs">
                                    <span className="font-bold text-white">
                                        {discoveredPages.length} page(s) found
                                    </span>
                                    <span className="text-slate-400">
                                        ({selectedCount} selected to import)
                                    </span>
                                    <button
                                        type="button"
                                        onClick={selectAllImportable}
                                        className="font-semibold text-indigo-400 hover:text-indigo-300"
                                    >
                                        Select All New
                                    </button>
                                    <button
                                        type="button"
                                        onClick={deselectAll}
                                        className="font-semibold text-slate-400 hover:text-slate-200"
                                    >
                                        Deselect All
                                    </button>
                                </div>

                                <div className="relative w-full sm:w-56">
                                    <Search className="pointer-events-none absolute left-3 top-2.5 h-3.5 w-3.5 text-slate-500" />
                                    <input
                                        type="text"
                                        placeholder="Filter discovered pages..."
                                        value={filterText}
                                        onChange={(event) => setFilterText(event.target.value)}
                                        className="w-full rounded-xl border border-slate-800 bg-slate-950 pl-8 pr-3 py-1.5 text-xs text-slate-200"
                                    />
                                </div>
                            </div>

                            <div className="max-h-72 space-y-2 overflow-y-auto pr-1">
                                {filteredPages.map((page) => {
                                    const checked = !page.already_imported && selectedUrls.has(page.url);
                                    return (
                                        <label
                                            key={page.url}
                                            className={`flex items-start gap-3 rounded-xl border p-3 text-xs transition ${
                                                page.already_imported
                                                    ? 'border-slate-800/60 bg-slate-950/30 opacity-60 cursor-not-allowed'
                                                    : checked
                                                        ? 'border-indigo-500/40 bg-indigo-500/5 cursor-pointer'
                                                        : 'border-slate-800 bg-slate-950/60 hover:border-slate-700 cursor-pointer'
                                            }`}
                                        >
                                            <input
                                                type="checkbox"
                                                disabled={page.already_imported}
                                                checked={checked}
                                                onChange={() => toggleUrl(page.url)}
                                                className="mt-0.5 rounded border-slate-700 bg-slate-900 text-indigo-600"
                                            />
                                            <div className="min-w-0 flex-1 space-y-1">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="font-bold text-white truncate">{page.title}</span>
                                                    {page.already_imported && (
                                                        <span className="inline-flex items-center gap-1 rounded-full bg-emerald-500/10 border border-emerald-500/30 px-2 py-0.5 text-[10px] font-semibold text-emerald-300">
                                                            <CheckCircle2 className="h-3 w-3" />
                                                            Already in project
                                                        </span>
                                                    )}
                                                    {page.suggested_sections.length > 0 && (
                                                        <span className="inline-flex items-center gap-1 rounded-full bg-slate-800 px-2 py-0.5 text-[10px] text-slate-300">
                                                            <Layers className="h-2.5 w-2.5 text-indigo-400" />
                                                            {page.suggested_sections.length} section suggestion(s)
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="truncate font-mono text-[11px] text-indigo-300">{page.url}</p>
                                                {page.description && (
                                                    <p className="line-clamp-2 text-[11px] text-slate-400">{page.description}</p>
                                                )}
                                            </div>
                                        </label>
                                    );
                                })}
                            </div>

                            {tab === 'crawl' && hasMore && (
                                <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-indigo-500/20 bg-indigo-500/5 px-4 py-2.5 text-xs">
                                    <span className="text-slate-300">
                                        Scanned <strong>{totalScanned}</strong>/{maxPages} pages ·{' '}
                                        <strong>{remainingQueued}</strong> more URL(s) discovered in queue
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => void runDomainScan(true)}
                                        disabled={scanning}
                                        className="inline-flex items-center gap-1.5 rounded-lg bg-slate-800 px-3 py-1.5 text-xs font-semibold text-indigo-300 hover:bg-slate-700 disabled:opacity-50"
                                    >
                                        {scanning ? (
                                            <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                        ) : (
                                            <RefreshCw className="h-3.5 w-3.5" />
                                        )}
                                        <span>{scanning ? 'Scanning Next Pool…' : 'Scan Next Batch'}</span>
                                    </button>
                                </div>
                            )}
                        </div>
                    )}
                </div>

                {/* Footer Import Bar */}
                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-800 pt-4 shrink-0">
                    <div className="flex items-center gap-2 text-xs">
                        <span className="font-semibold text-slate-400">Default capture:</span>
                        <select
                            value={capturePreference}
                            onChange={(event) => setCapturePreference(event.target.value as 'video' | 'screenshots')}
                            className="rounded-lg border border-slate-800 bg-slate-950 px-2.5 py-1.5 text-xs text-slate-200"
                        >
                            <option value="video">Video recording</option>
                            <option value="screenshots">Screenshots</option>
                        </select>
                    </div>

                    <div className="flex items-center gap-2">
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded-xl px-4 py-2 text-xs font-medium text-slate-400 hover:text-white"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            onClick={submitImport}
                            disabled={importing || selectedCount === 0}
                            className="inline-flex items-center gap-1.5 rounded-xl bg-emerald-600 px-5 py-2 text-xs font-bold text-white hover:bg-emerald-500 disabled:opacity-40"
                        >
                            <Plus className="h-4 w-4" />
                            <span>{importing ? 'Importing…' : `Import Selected (${selectedCount})`}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    );
}
