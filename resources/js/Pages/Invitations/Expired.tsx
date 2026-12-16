import React from 'react';
import { Head, Link } from '@inertiajs/react';
import { Clock, FolderKanban } from 'lucide-react';

interface Invitation {
    project?: { name: string };
    organization?: { name: string };
}

interface Props {
    invitation: Invitation;
}

export default function Expired({ invitation }: Props) {
    const workspaceName = invitation.project?.name ?? invitation.organization?.name ?? 'this workspace';

    return (
        <div className="flex min-h-screen items-center justify-center bg-slate-950 p-4 text-slate-100">
            <Head title="Invitation expired" />
            <div className="w-full max-w-md space-y-5 rounded-3xl border border-slate-800 bg-slate-900 p-8 text-center shadow-2xl">
                <div className="mx-auto flex h-16 w-16 items-center justify-center rounded-3xl border border-amber-500/20 bg-amber-500/10 text-amber-300">
                    <Clock className="h-8 w-8" />
                </div>
                <div>
                    <h1 className="text-2xl font-extrabold text-white">Invitation expired</h1>
                    <p className="mt-2 text-sm text-slate-400">
                        The invitation to join {workspaceName} is no longer valid. Ask an administrator to send a new one.
                    </p>
                </div>
                <Link
                    href={route('organizations.index')}
                    className="inline-flex items-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-xs font-semibold text-white hover:bg-indigo-500"
                >
                    <FolderKanban className="h-4 w-4" />
                    Back to organizations
                </Link>
            </div>
        </div>
    );
}
