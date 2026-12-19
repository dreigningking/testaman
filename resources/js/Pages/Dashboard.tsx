import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import { ArrowRight, Building2, FolderKanban, MessageSquareText } from 'lucide-react';

interface OrganizationSummary {
    id: number;
    name: string;
    logo?: string | null;
    role: string;
    projects_count: number;
    members_count: number;
    has_active_subscription?: boolean;
}

interface ProjectSummary {
    id: number;
    slug: string;
    name: string;
    url: string | null;
    organization: string | null;
    role: string;
}

interface SubmissionSummary {
    id: number;
    user_id: number;
    project_id: number;
    project_slug: string;
    project_name: string;
    page_title: string;
    tester_name: string;
    submitted_at: string;
    feedback: string;
}

interface Props {
    organizations: OrganizationSummary[];
    projects: ProjectSummary[];
    submissions: SubmissionSummary[];
    currentUserId: number;
}

export default function Dashboard({ organizations, projects, submissions, currentUserId }: Props) {
    return (
        <AuthenticatedLayout
            header={
                <h2 className="text-xl font-semibold leading-tight text-white">
                    Dashboard
                </h2>
            }
        >
            <Head title="Dashboard" />

            <div className="py-12">
                <div className="mx-auto max-w-7xl space-y-8 sm:px-6 lg:px-8">
                    <section className="grid gap-6 lg:grid-cols-2">
                        <div className="rounded-2xl border border-slate-800 bg-slate-900/70 p-6">
                            <div className="mb-5 flex items-center justify-between">
                                <h2 className="flex items-center gap-2 text-lg font-bold text-white">
                                    <Building2 className="h-5 w-5 text-indigo-300" />
                                    Recent organizations
                                </h2>
                                <Link href={route('organizations.index')} className="text-sm text-indigo-300 hover:text-indigo-200">
                                    View all
                                </Link>
                            </div>
                            {organizations.length > 0 ? (
                                <ul className="space-y-3">
                                    {organizations.map((organization) => (
                                        <li key={organization.id}>
                                            <Link
                                                href={
                                                    organization.has_active_subscription === false
                                                        ? route('organizations.subscription.show', organization.id)
                                                        : route('projects.index', { organization_id: organization.id })
                                                }
                                                className="flex items-center justify-between rounded-xl bg-slate-950/60 p-4 transition hover:bg-slate-800"
                                            >
                                                <div className="flex items-center gap-3 min-w-0">
                                                    {organization.logo ? (
                                                        <img src={organization.logo} alt="" className="h-9 w-9 shrink-0 rounded-lg object-cover" />
                                                    ) : (
                                                        <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-500/10 text-indigo-300">
                                                            <Building2 className="h-4 w-4" />
                                                        </div>
                                                    )}
                                                    <div className="min-w-0">
                                                        <p className="truncate font-semibold text-white">{organization.name}</p>
                                                        <p className="mt-1 text-xs text-slate-400">
                                                            {organization.projects_count} projects · {organization.members_count} members
                                                        </p>
                                                    </div>
                                                </div>
                                                <span className="text-xs uppercase text-indigo-300">{organization.role}</span>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <EmptyState
                                    message="No organizations yet."
                                    href={route('organizations.index')}
                                    action="Create an organization"
                                />
                            )}
                        </div>

                        <div className="rounded-2xl border border-slate-800 bg-slate-900/70 p-6">
                            <div className="mb-5 flex items-center justify-between">
                                <h2 className="flex items-center gap-2 text-lg font-bold text-white">
                                    <FolderKanban className="h-5 w-5 text-indigo-300" />
                                    Recent projects
                                </h2>
                                <Link href={route('projects.index')} className="text-sm text-indigo-300 hover:text-indigo-200">
                                    View all
                                </Link>
                            </div>
                            {projects.length > 0 ? (
                                <ul className="space-y-3">
                                    {projects.map((project) => (
                                        <li key={project.id}>
                                            <Link
                                                href={route('projects.show', project.slug)}
                                                className="flex items-center justify-between rounded-xl bg-slate-950/60 p-4 transition hover:bg-slate-800"
                                            >
                                                <div className="min-w-0">
                                                    <p className="truncate font-semibold text-white">{project.name}</p>
                                                    <p className="mt-1 truncate text-xs text-slate-400">
                                                        {project.organization ?? 'Organization'} · {project.role}
                                                    </p>
                                                </div>
                                                <ArrowRight className="ml-3 h-4 w-4 shrink-0 text-slate-500" />
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <EmptyState
                                    message="You are not on any project teams yet."
                                    href={route('organizations.index')}
                                    action="Browse organizations"
                                />
                            )}
                        </div>
                    </section>

                    <section className="rounded-2xl border border-slate-800 bg-slate-900/70 p-6">
                        <div className="mb-5 flex items-center justify-between">
                            <h2 className="flex items-center gap-2 text-lg font-bold text-white">
                                <MessageSquareText className="h-5 w-5 text-indigo-300" />
                                Recent submissions
                            </h2>
                            <Link href={route('projects.index')} className="text-sm text-indigo-300 hover:text-indigo-200">
                                Browse projects
                            </Link>
                        </div>
                        {submissions.length > 0 ? (
                            <ul className="divide-y divide-slate-800">
                                {submissions.map((submission) => (
                                    <li key={submission.id} className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
                                        <div className="min-w-0">
                                            <p className="font-semibold text-white">
                                                {submission.project_name} <span className="text-slate-500">/</span> {submission.page_title}
                                            </p>
                                            <p className="mt-1 text-sm text-slate-400">
                                                {submission.user_id === currentUserId ? 'You' : submission.tester_name}
                                                {' · '}
                                                {new Date(submission.submitted_at).toLocaleString()}
                                            </p>
                                            <p className="mt-2 line-clamp-2 text-sm text-slate-300">{submission.feedback}</p>
                                        </div>
                                        <Link
                                            href={route('projects.submissions.index', submission.project_slug)}
                                            className="shrink-0 text-sm font-semibold text-indigo-300 hover:text-indigo-200"
                                        >
                                            View submissions
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <p className="rounded-xl bg-slate-950/60 p-4 text-sm text-slate-400">
                                Submissions from your projects will appear here.
                            </p>
                        )}
                    </section>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

function EmptyState({ message, href, action }: { message: string; href: string; action: string }) {
    return (
        <div className="rounded-xl bg-slate-950/60 p-4">
            <p className="text-sm text-slate-400">{message}</p>
            <Link href={href} className="mt-3 inline-flex items-center gap-2 text-sm font-semibold text-indigo-300 hover:text-indigo-200">
                {action}
                <ArrowRight className="h-4 w-4" />
            </Link>
        </div>
    );
}
