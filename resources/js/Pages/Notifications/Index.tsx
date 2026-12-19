import React from 'react';
import { Head, router } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Bell, CheckCircle2 } from 'lucide-react';

interface NotificationItem {
    id: number;
    title: string;
    message: string;
    is_read: boolean;
    link?: string;
    created_at: string;
}

interface Props {
    notifications: {
        data: NotificationItem[];
        links: Array<{ url: string | null; label: string; active: boolean }>;
        current_page?: number;
        last_page?: number;
    };
}

export default function Index({ notifications }: Props) {
    const markAllRead = () => {
        router.post(route('notifications.read-all'), {}, { preserveScroll: true });
    };

    const markOneRead = (id: number) => {
        router.post(route('notifications.read', id), {}, { preserveScroll: true });
    };

    return (
        <AuthenticatedLayout>
            <Head title="Notifications" />

            <div className="space-y-8 max-w-4xl mx-auto">
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-extrabold text-white tracking-tight flex items-center gap-2">
                            <Bell className="w-7 h-7 text-indigo-400" />
                            <span>Notifications</span>
                        </h1>
                        <p className="text-sm text-slate-400 mt-1">
                            Stay updated on issue assignments, status updates, and invitations.
                        </p>
                    </div>

                    {notifications.data.some((n) => !n.is_read) && (
                        <button
                            type="button"
                            onClick={markAllRead}
                            className="inline-flex items-center space-x-1.5 bg-slate-800 hover:bg-slate-700 text-slate-200 text-xs font-semibold px-4 py-2.5 rounded-xl border border-slate-700 transition-colors"
                        >
                            <CheckCircle2 className="w-4 h-4 text-emerald-400" />
                            <span>Mark All as Read</span>
                        </button>
                    )}
                </div>

                <div className="bg-slate-900/60 border border-slate-800 rounded-3xl overflow-hidden shadow-xl divide-y divide-slate-800/60">
                    {notifications.data.length > 0 ? (
                        notifications.data.map((n) => (
                            <div
                                key={n.id}
                                onClick={() => markOneRead(n.id)}
                                className={`p-5 flex items-start justify-between gap-4 transition-colors cursor-pointer ${
                                    !n.is_read ? 'bg-indigo-500/5 hover:bg-indigo-500/10' : 'hover:bg-slate-800/40'
                                }`}
                            >
                                <div className="space-y-1">
                                    <div className="flex items-center space-x-2">
                                        {!n.is_read && (
                                            <span className="w-2 h-2 rounded-full bg-indigo-500 shrink-0" />
                                        )}
                                        <h3 className="text-xs font-bold text-white">{n.title}</h3>
                                    </div>
                                    <p className="text-xs text-slate-300">{n.message}</p>
                                </div>

                                <span className="text-[10px] text-slate-500 font-mono shrink-0">
                                    {new Date(n.created_at).toLocaleString()}
                                </span>
                            </div>
                        ))
                    ) : (
                        <div className="p-12 text-center text-slate-500 text-xs">
                            No notifications received yet.
                        </div>
                    )}
                </div>

                {(notifications.last_page ?? 1) > 1 && (
                    <nav aria-label="Notifications pagination" className="flex justify-center gap-2">
                        {notifications.links.map((link, index) => (
                            <button
                                key={`${link.label}-${index}`}
                                type="button"
                                disabled={!link.url}
                                onClick={() => link.url && router.visit(link.url)}
                                className={`rounded-lg px-3 py-2 text-xs font-semibold ${
                                    link.active ? 'bg-indigo-600 text-white' : 'bg-slate-800 text-slate-300 hover:bg-slate-700'
                                } disabled:opacity-40`}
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
