import React, { useState } from 'react';
import { Head, router, useForm, Link } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import ImportPagesModal from '@/Components/ImportPagesModal';
import { 
  FileText, 
  Plus, 
  Globe, 
  Trash2, 
  Edit3, 
  ChevronUp, 
  ChevronDown, 
  Layers, 
  X,
  HelpCircle,
  CheckSquare,
  Sparkles
} from 'lucide-react';

interface Section {
    id: number;
    title: string;
    description?: string;
    features?: string;
    display_order: number;
}

interface IssueCounts {
    total: number;
    pending: number;
    assigned: number;
    in_progress: number;
    resolved: number;
}

interface SuggestedSection {
    title: string;
    description?: string | null;
}

interface PageItem {
    id: number;
    title: string;
    description?: string;
    url?: string;
    image?: string;
    instructions?: string;
    features?: string;
    suggested_sections?: SuggestedSection[] | null;
    capture_preference: 'video' | 'screenshots';
    display_order: number;
    sections: Section[];
    issue_counts: IssueCounts;
}

interface Props {
    project: any;
    pages: PageItem[];
    userRole: 'ADMIN' | 'TESTER' | 'DEVELOPER';
}

export default function Pages({ project, pages, userRole }: Props) {
    const [createPageModalOpen, setCreatePageModalOpen] = useState(false);
    const [importModalOpen, setImportModalOpen] = useState(false);
    const [editingPage, setEditingPage] = useState<PageItem | null>(null);
    const [sectionModalPage, setSectionModalPage] = useState<PageItem | null>(null);
    const [editingSection, setEditingSection] = useState<Section | null>(null);
    const [selectedSuggestions, setSelectedSuggestions] = useState<Set<string>>(new Set());
    const [bulkAddingSections, setBulkAddingSections] = useState(false);

    const { data: pageData, setData: setPageData, post: postPage, put: putPage, delete: deletePage, processing: pageProcessing, errors: pageErrors, reset: resetPage } = useForm({
        title: '',
        description: '',
        url: '',
        instructions: '',
        image: '',
        features: '',
        capture_preference: 'video' as 'video' | 'screenshots',
    });

    const { data: sectionData, setData: setSectionData, post: postSection, put: putSection, processing: sectionProcessing, errors: sectionErrors, reset: resetSection } = useForm({
        title: '',
        description: '',
        features: '',
    });
    const canEdit = userRole === 'ADMIN' || userRole === 'DEVELOPER';

    const submitCreatePage = (e: React.FormEvent) => {
        e.preventDefault();
        postPage(route('projects.pages.store', project.slug), {
            onSuccess: () => {
                setCreatePageModalOpen(false);
                resetPage();
            }
        });
    };

    const submitEditPage = (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingPage) return;
        putPage(route('projects.pages.update', [project.slug, editingPage.id]), {
            onSuccess: () => {
                setEditingPage(null);
                setCreatePageModalOpen(false);
                resetPage();
            }
        });
    };

    const submitAddSection = (e: React.FormEvent) => {
        e.preventDefault();
        if (!sectionModalPage) return;
        const options = {
            onSuccess: () => {
                setSectionModalPage(null);
                setEditingSection(null);
                resetSection();
            },
        };

        if (editingSection) {
            putSection(route('sections.update', editingSection.id), options);
        } else {
            postSection(route('sections.store', sectionModalPage.id), options);
        }
    };

    const handleMovePage = (index: number, direction: 'up' | 'down') => {
        const newPages = [...pages];
        const targetIndex = direction === 'up' ? index - 1 : index + 1;
        if (targetIndex < 0 || targetIndex >= newPages.length) return;

        const temp = newPages[index];
        newPages[index] = newPages[targetIndex];
        newPages[targetIndex] = temp;

        const orders = newPages.map((p, idx) => ({
            id: p.id,
            display_order: idx + 1,
        }));

        router.post(route('projects.pages.reorder', project.slug), { orders });
    };

    return (
        <AuthenticatedLayout project={project} userRole={userRole}>
            <Head title={`${project.name} - Testing Pages`} />

            <div className="space-y-8">
                {/* Top Title Banner */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-extrabold text-white tracking-tight flex items-center gap-2">
                            <FileText className="w-7 h-7 text-indigo-400" />
                            <span>Project Pages & Sections</span>
                        </h1>
                        <p className="text-sm text-slate-400 mt-1">
                            Define the pages, sequence order, and instructions that testers must validate.
                        </p>
                    </div>

                    {canEdit && (
                        <div className="flex flex-wrap items-center gap-2.5">
                            <button
                                type="button"
                                onClick={() => setImportModalOpen(true)}
                                className="inline-flex items-center space-x-2 bg-emerald-600/15 hover:bg-emerald-600/25 border border-emerald-500/30 text-emerald-300 font-semibold text-sm px-4 py-2.5 rounded-xl transition-all"
                            >
                                <Sparkles className="w-4 h-4" />
                                <span>Import from Domain / URLs</span>
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    setEditingPage(null);
                                    resetPage();
                                    setCreatePageModalOpen(true);
                                }}
                                className="inline-flex items-center space-x-2 bg-indigo-600 hover:bg-indigo-500 text-white font-semibold text-sm px-4 py-2.5 rounded-xl shadow-lg shadow-indigo-500/25 transition-all"
                            >
                                <Plus className="w-4 h-4" />
                                <span>Add New Page</span>
                            </button>
                        </div>
                    )}
                </div>

                {/* Page Sequence List */}
                {pages.length > 0 ? (
                    <div className="space-y-4">
                        {pages.map((page, index) => (
                            <div
                                key={page.id}
                                className="bg-slate-900/60 border border-slate-800 rounded-2xl p-6 transition-all space-y-4 hover:border-slate-700"
                            >
                                <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
                                    {/* Page Number & Title */}
                                    <div className="flex items-start space-x-4">
                                        <div className="w-9 h-9 rounded-xl bg-indigo-600/20 border border-indigo-500/30 text-indigo-300 font-extrabold text-sm flex items-center justify-center shrink-0">
                                            {index + 1}
                                        </div>

                                        <div className="space-y-1">
                                            <div className="flex items-center space-x-3">
                                                <h3 className="text-base font-bold text-white">{page.title}</h3>
                                                {page.url && (
                                                    <a
                                                        href={page.url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="text-xs text-indigo-400 hover:underline flex items-center space-x-1"
                                                    >
                                                        <Globe className="w-3.5 h-3.5" />
                                                        <span className="max-w-[200px] truncate">{page.url}</span>
                                                    </a>
                                                )}
                                            </div>
                                            <p className="text-xs text-slate-400">{page.description || 'No description'}</p>
                                        </div>
                                    </div>

                                    {/* Issue Badges & Admin Actions */}
                                    <div className="flex items-center space-x-4 self-end md:self-center">
                                        {userRole !== 'TESTER' && page.issue_counts && (
                                            <div className="flex items-center space-x-2 text-xs bg-slate-950/60 px-3 py-1.5 rounded-xl border border-slate-800">
                                                <CheckSquare className="w-4 h-4 text-indigo-400" />
                                                <span className="text-slate-300 font-semibold">{page.issue_counts.total} Issues</span>
                                                <span className="text-rose-400 font-medium">({page.issue_counts.pending} pending)</span>
                                            </div>
                                        )}

                                        {canEdit && (
                                            <div className="flex items-center space-x-1 border-l border-slate-800 pl-3">
                                                <button
                                                    onClick={() => handleMovePage(index, 'up')}
                                                    disabled={index === 0}
                                                    className="p-1.5 rounded-lg text-slate-400 hover:text-white hover:bg-slate-800 disabled:opacity-30 disabled:pointer-events-none"
                                                >
                                                    <ChevronUp className="w-4 h-4" />
                                                </button>
                                                <button
                                                    onClick={() => handleMovePage(index, 'down')}
                                                    disabled={index === pages.length - 1}
                                                    className="p-1.5 rounded-lg text-slate-400 hover:text-white hover:bg-slate-800 disabled:opacity-30 disabled:pointer-events-none"
                                                >
                                                    <ChevronDown className="w-4 h-4" />
                                                </button>
                                                <button
                                                    onClick={() => {
                                                        setEditingPage(page);
                                                        setPageData({
                                                            title: page.title,
                                                            description: page.description || '',
                                                            url: page.url || '',
                                                            instructions: page.instructions || '',
                                                            image: page.image || '',
                                                            features: page.features || '',
                                                            capture_preference: page.capture_preference || 'video',
                                                        });
                                                        setCreatePageModalOpen(true);
                                                    }}
                                                    className="p-1.5 rounded-lg text-slate-400 hover:text-indigo-400 hover:bg-slate-800"
                                                >
                                                    <Edit3 className="w-4 h-4" />
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => router.post(route('projects.pages.duplicate', [project.slug, page.id]))}
                                                    className="p-1.5 rounded-lg text-slate-400 hover:text-indigo-400 hover:bg-slate-800"
                                                    title="Duplicate page"
                                                >
                                                    <Plus className="w-4 h-4" />
                                                </button>
                                                <button
                                                    onClick={() => {
                                                        if (confirm(`Delete page "${page.title}"?`)) {
                                                            deletePage(route('projects.pages.destroy', [project.slug, page.id]));
                                                        }
                                                    }}
                                                    className="p-1.5 rounded-lg text-slate-400 hover:text-rose-400 hover:bg-slate-800"
                                                >
                                                    <Trash2 className="w-4 h-4" />
                                                </button>
                                            </div>
                                        )}
                                    </div>
                                </div>

                                {/* Testing Instructions Box */}
                                {page.instructions && (
                                    <div className="bg-indigo-500/5 border border-indigo-500/20 rounded-xl p-3 text-xs text-indigo-300 flex items-start space-x-2">
                                        <HelpCircle className="w-4 h-4 text-indigo-400 shrink-0 mt-0.5" />
                                        <div>
                                            <span className="font-semibold block mb-0.5">Testing Instructions:</span>
                                            <p className="text-slate-300 leading-relaxed">{page.instructions}</p>
                                        </div>
                                    </div>
                                )}
                                {page.features && (
                                    <div className="rounded-xl border border-emerald-500/20 bg-emerald-500/5 p-3 text-xs text-emerald-200">
                                        <span className="mb-0.5 block font-semibold">Features to discover:</span>
                                        <p className="text-slate-300">{page.features}</p>
                                    </div>
                                )}

                                {/* Sub-Sections List */}
                                <div className="pt-2 border-t border-slate-800/60 space-y-2">
                                    <div className="flex items-center justify-between">
                                        <span className="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center space-x-1.5">
                                            <Layers className="w-3.5 h-3.5 text-indigo-400" />
                                            <span>Page Sections ({page.sections.length})</span>
                                        </span>

                                        {canEdit && (
                                            <button
                                                onClick={() => {
                                                    setSectionModalPage(page);
                                                    setEditingSection(null);
                                                    resetSection();
                                                }}
                                                className="text-xs text-indigo-400 hover:text-indigo-300 font-medium flex items-center space-x-1"
                                            >
                                                <Plus className="w-3.5 h-3.5" />
                                                <span>Add Section</span>
                                            </button>
                                        )}
                                    </div>

                                    {page.sections.length > 0 ? (
                                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                            {page.sections.map((sec) => (
                                                <div
                                                    key={sec.id}
                                                    className="bg-slate-950/60 border border-slate-800/60 rounded-xl p-3 flex items-start justify-between gap-2"
                                                >
                                                    <div>
                                                        <h4 className="text-xs font-bold text-slate-200">{sec.title}</h4>
                                                        {sec.description && (
                                                            <p className="text-[11px] text-slate-400 mt-0.5">{sec.description}</p>
                                                        )}
                                                        {sec.features && (
                                                            <p className="text-[11px] text-indigo-300 mt-1">{sec.features}</p>
                                                        )}
                                                    </div>
                                                    {canEdit && (
                                                        <div className="flex items-center gap-1">
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    setSectionModalPage(page);
                                                                    setEditingSection(sec);
                                                                    setSectionData({
                                                                        title: sec.title,
                                                                        description: sec.description || '',
                                                                        features: sec.features || '',
                                                                    });
                                                                }}
                                                                className="p-1 text-slate-500 hover:text-indigo-400"
                                                                aria-label={`Edit ${sec.title}`}
                                                            >
                                                                <Edit3 className="h-3.5 w-3.5" />
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() => router.post(route('sections.duplicate', sec.id))}
                                                                className="p-1 text-slate-500 hover:text-indigo-400"
                                                                aria-label={`Duplicate ${sec.title}`}
                                                            >
                                                                <Plus className="h-3.5 w-3.5" />
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() => {
                                                                    if (confirm(`Delete section "${sec.title}"?`)) {
                                                                        router.delete(route('sections.destroy', sec.id));
                                                                    }
                                                                }}
                                                                className="p-1 text-slate-500 hover:text-rose-400"
                                                                aria-label={`Delete ${sec.title}`}
                                                            >
                                                                <X className="h-3.5 w-3.5" />
                                                            </button>
                                                        </div>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-[11px] text-slate-500 italic">No sub-sections added yet.</p>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                ) : (
                    <div className="bg-slate-900/40 border border-slate-800 rounded-2xl p-12 text-center max-w-lg mx-auto space-y-4">
                        <FileText className="w-10 h-10 text-slate-600 mx-auto" />
                        <h3 className="text-base font-bold text-white">No Pages Configured</h3>
                        <p className="text-xs text-slate-400">
                            Add pages in sequential order so testers can follow the structured testing workflow.
                        </p>
                        {canEdit && (
                            <div className="flex flex-wrap items-center justify-center gap-2.5">
                                <button
                                    type="button"
                                    onClick={() => setImportModalOpen(true)}
                                    className="inline-flex items-center space-x-2 bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-semibold px-4 py-2.5 rounded-xl"
                                >
                                    <Sparkles className="w-4 h-4" />
                                    <span>Import from Domain / URLs</span>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setCreatePageModalOpen(true)}
                                    className="inline-flex items-center space-x-2 bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-semibold px-4 py-2.5 rounded-xl"
                                >
                                    <Plus className="w-4 h-4" />
                                    <span>Create First Page</span>
                                </button>
                            </div>
                        )}
                    </div>
                )}
            </div>

            {/* Create Page Modal */}
            {createPageModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm">
                    <div className="bg-slate-900 border border-slate-800 w-full max-w-lg rounded-2xl p-6 space-y-4">
                        <div className="flex items-center justify-between pb-3 border-b border-slate-800">
                            <h2 className="text-base font-bold text-white">{editingPage ? 'Edit Page' : 'Add New Page'}</h2>
                            <button onClick={() => setCreatePageModalOpen(false)} className="text-slate-400 hover:text-white">
                                <X className="w-5 h-5" />
                            </button>
                        </div>

                        <form onSubmit={editingPage ? submitEditPage : submitCreatePage} className="space-y-4">
                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Page Title *</label>
                                <input
                                    type="text"
                                    required
                                    placeholder="e.g. Login Page"
                                    value={pageData.title}
                                    onChange={(e) => setPageData('title', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                />
                                {pageErrors.title && <p className="mt-1 text-xs text-rose-400">{pageErrors.title}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Description</label>
                                <textarea
                                    rows={2}
                                    placeholder="Overview of what this page is for..."
                                    value={pageData.description}
                                    onChange={(e) => setPageData('description', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                />
                                {pageErrors.description && <p className="mt-1 text-xs text-rose-400">{pageErrors.description}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Target Page URL</label>
                                <input
                                    type="url"
                                    placeholder="https://example.com/login"
                                    value={pageData.url}
                                    onChange={(e) => setPageData('url', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                />
                                {pageErrors.url && <p className="mt-1 text-xs text-rose-400">{pageErrors.url}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Testing Instructions</label>
                                <textarea
                                    rows={3}
                                    placeholder="What specific buttons, links, or forms should testers verify?"
                                    value={pageData.instructions}
                                    onChange={(e) => setPageData('instructions', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                />
                                {pageErrors.instructions && <p className="mt-1 text-xs text-rose-400">{pageErrors.instructions}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Features to discover</label>
                                <textarea
                                    rows={2}
                                    placeholder="List the features and interactions testers should discover..."
                                    value={pageData.features}
                                    onChange={(e) => setPageData('features', e.target.value)}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                />
                                {pageErrors.features && <p className="mt-1 text-xs text-rose-400">{pageErrors.features}</p>}
                            </div>

                            <div>
                                <label className="block text-xs font-semibold text-slate-300 mb-1">Preferred capture</label>
                                <select
                                    value={pageData.capture_preference}
                                    onChange={(e) => setPageData('capture_preference', e.target.value as 'video' | 'screenshots')}
                                    className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                >
                                    <option value="video">Video recording (default)</option>
                                    <option value="screenshots">Screenshots</option>
                                </select>
                                {pageErrors.capture_preference && <p className="mt-1 text-xs text-rose-400">{pageErrors.capture_preference}</p>}
                            </div>

                            <div className="pt-3 border-t border-slate-800 flex justify-end space-x-2">
                                <button
                                    type="button"
                                    onClick={() => setCreatePageModalOpen(false)}
                                    className="px-4 py-2 rounded-xl text-xs font-medium text-slate-400 hover:text-white"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    disabled={pageProcessing}
                                    className="px-5 py-2 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-500 text-white"
                                >
                                    {editingPage ? 'Update Page' : 'Save Page'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Add Section Modal */}
            {sectionModalPage && (() => {
                const existingLower = new Set(
                    sectionModalPage.sections.map((s) => s.title.trim().toLowerCase()),
                );
                const unusedSuggestions = !editingSection
                    ? (sectionModalPage.suggested_sections ?? []).filter(
                          (sug) => !existingLower.has(sug.title.trim().toLowerCase()),
                      )
                    : [];

                const toggleSuggestion = (title: string) => {
                    setSelectedSuggestions((prev) => {
                        const next = new Set(prev);
                        if (next.has(title)) {
                            next.delete(title);
                        } else {
                            next.add(title);
                        }
                        return next;
                    });
                };

                const addSelectedSuggestions = () => {
                    const chosen = unusedSuggestions
                        .filter((sug) => selectedSuggestions.has(sug.title))
                        .map((sug) => ({
                            title: sug.title,
                            description: sug.description ?? null,
                        }));
                    if (chosen.length === 0) return;

                    setBulkAddingSections(true);
                    router.post(
                        route('sections.bulk-store', sectionModalPage.id),
                        { sections: chosen },
                        {
                            preserveScroll: true,
                            onSuccess: () => {
                                setSelectedSuggestions(new Set());
                                setSectionModalPage(null);
                                setEditingSection(null);
                                resetSection();
                            },
                            onFinish: () => setBulkAddingSections(false),
                        },
                    );
                };

                return (
                    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm overflow-y-auto">
                        <div className="my-auto max-h-[90vh] overflow-y-auto bg-slate-900 border border-slate-800 w-full max-w-lg rounded-2xl p-6 space-y-4">
                            <div className="flex items-center justify-between pb-3 border-b border-slate-800">
                                <h2 className="text-base font-bold text-white">{editingSection ? 'Edit' : 'Add'} Section on {sectionModalPage.title}</h2>
                                <button
                                    type="button"
                                    onClick={() => {
                                        setSectionModalPage(null);
                                        setEditingSection(null);
                                        setSelectedSuggestions(new Set());
                                    }}
                                    className="text-slate-400 hover:text-white"
                                >
                                    <X className="w-5 h-5" />
                                </button>
                            </div>

                            {unusedSuggestions.length > 0 && (
                                <div className="space-y-2.5 rounded-2xl border border-indigo-500/25 bg-indigo-500/5 p-4">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="flex items-center gap-1.5 text-xs font-bold text-indigo-300">
                                            <Sparkles className="h-3.5 w-3.5" />
                                            <span>Detected Sections from Page ({unusedSuggestions.length})</span>
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setSelectedSuggestions(
                                                    selectedSuggestions.size === unusedSuggestions.length
                                                        ? new Set()
                                                        : new Set(unusedSuggestions.map((s) => s.title)),
                                                )
                                            }
                                            className="text-[11px] font-semibold text-indigo-400 hover:text-indigo-300"
                                        >
                                            {selectedSuggestions.size === unusedSuggestions.length ? 'Clear All' : 'Select All'}
                                        </button>
                                    </div>
                                    <div className="max-h-44 space-y-1.5 overflow-y-auto pr-1">
                                        {unusedSuggestions.map((sug) => {
                                            const isChecked = selectedSuggestions.has(sug.title);
                                            return (
                                                <div
                                                    key={sug.title}
                                                    className="flex items-start justify-between gap-2 rounded-xl border border-slate-800/80 bg-slate-950/70 px-3 py-2 text-xs"
                                                >
                                                    <label className="flex flex-1 cursor-pointer items-start gap-2 min-w-0">
                                                        <input
                                                            type="checkbox"
                                                            checked={isChecked}
                                                            onChange={() => toggleSuggestion(sug.title)}
                                                            className="mt-0.5 rounded border-slate-700 bg-slate-900 text-indigo-600"
                                                        />
                                                        <div className="min-w-0">
                                                            <p className="font-semibold text-slate-200 truncate">{sug.title}</p>
                                                            {sug.description && (
                                                                <p className="text-[11px] text-slate-400 line-clamp-1">{sug.description}</p>
                                                            )}
                                                        </div>
                                                    </label>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setSectionData({
                                                                title: sug.title,
                                                                description: sug.description || '',
                                                                features: '',
                                                            })
                                                        }
                                                        className="shrink-0 text-[10px] font-semibold text-indigo-400 hover:text-indigo-300"
                                                    >
                                                        Edit below
                                                    </button>
                                                </div>
                                            );
                                        })}
                                    </div>
                                    <div className="flex justify-end">
                                        <button
                                            type="button"
                                            disabled={bulkAddingSections || selectedSuggestions.size === 0}
                                            onClick={addSelectedSuggestions}
                                            className="inline-flex items-center gap-1.5 rounded-xl bg-indigo-600 px-3.5 py-1.5 text-xs font-bold text-white hover:bg-indigo-500 disabled:opacity-40"
                                        >
                                            <Plus className="h-3.5 w-3.5" />
                                            <span>
                                                {bulkAddingSections
                                                    ? 'Adding…'
                                                    : `Add Selected (${selectedSuggestions.size})`}
                                            </span>
                                        </button>
                                    </div>
                                </div>
                            )}

                            <form onSubmit={submitAddSection} className="space-y-4">
                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">
                                        {unusedSuggestions.length > 0 ? 'Or add a custom section title *' : 'Section Title *'}
                                    </label>
                                    <input
                                        type="text"
                                        required
                                        placeholder="e.g. Header Navigation Bar"
                                        value={sectionData.title}
                                        onChange={(e) => setSectionData('title', e.target.value)}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                    />
                                    {sectionErrors.title && <p className="mt-1 text-xs text-rose-400">{sectionErrors.title}</p>}
                                </div>

                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">Description</label>
                                    <textarea
                                        rows={2}
                                        placeholder="Specific details about this section..."
                                        value={sectionData.description}
                                        onChange={(e) => setSectionData('description', e.target.value)}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                    />
                                    {sectionErrors.description && <p className="mt-1 text-xs text-rose-400">{sectionErrors.description}</p>}
                                </div>

                                <div>
                                    <label className="block text-xs font-semibold text-slate-300 mb-1">Features to discover</label>
                                    <textarea
                                        rows={2}
                                        value={sectionData.features}
                                        onChange={(e) => setSectionData('features', e.target.value)}
                                        className="w-full bg-slate-950 border border-slate-800 rounded-xl px-3.5 py-2 text-sm text-slate-200"
                                    />
                                    {sectionErrors.features && <p className="mt-1 text-xs text-rose-400">{sectionErrors.features}</p>}
                                </div>

                                <div className="pt-3 border-t border-slate-800 flex justify-end space-x-2">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setSectionModalPage(null);
                                            setEditingSection(null);
                                            setSelectedSuggestions(new Set());
                                        }}
                                        className="px-4 py-2 rounded-xl text-xs font-medium text-slate-400 hover:text-white"
                                    >
                                        Cancel
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={sectionProcessing}
                                        className="px-5 py-2 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-500 text-white"
                                    >
                                        {editingSection ? 'Update Section' : 'Save Section'}
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                );
            })()}

            {importModalOpen && (
                <ImportPagesModal
                    project={project}
                    onClose={() => setImportModalOpen(false)}
                />
            )}
        </AuthenticatedLayout>
    );
}
