<?php

namespace App\Http\Middleware;

use App\Models\Issue;
use App\Models\IssueAttachment;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Project;
use App\Models\Section;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\TestSubmission;
use App\Models\TestSubmissionAttachment;
use App\Services\SubscriptionExpiryService;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveOrganizationSubscription
{
    public function __construct(
        private readonly SubscriptionExpiryService $expiryService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $organization = $this->organizationForRoute($request);
        if (! $organization) {
            return $next($request);
        }

        $this->expiryService->synchronizeOrganization($organization);

        if ($organization->hasActiveSubscription()) {
            return $next($request);
        }

        if ($organization->isInSubscriptionRecovery()
            && in_array($request->route()?->getName(), [
                'organizations.members.index',
                'organizations.members.destroy',
                'projects.destroy',
            ], true)) {
            return $next($request);
        }

        return redirect()
            ->route('organizations.subscription.show', $organization->id)
            ->with('error', 'This organization subscription has expired. Contact an organization finance manager to renew it.');
    }

    private function organizationForRoute(Request $request): ?Organization
    {
        $route = $request->route();
        if (! $route) {
            return null;
        }

        if ($route->named('organizations.subscription.*')) {
            return null;
        }

        foreach ([
            'organization' => fn (int|string $id) => Organization::find($id),
            'project' => fn (int|string $id) => Project::with('organization')->find($id)?->organization,
            'session' => fn (int|string $id) => TestSession::with('project.organization')->find($id)?->project?->organization,
            'submission' => fn (int|string $id) => TestSubmission::with('project.organization')->find($id)?->project?->organization,
            'issue' => fn (int|string $id) => Issue::with('project.organization')->find($id)?->project?->organization,
            'attachment' => $route->named('issues.attachments.show')
                ? fn (int|string $id) => IssueAttachment::with('issue.project.organization')->find($id)?->issue?->project?->organization
                : fn (int|string $id) => TestSubmissionAttachment::with('submission.project.organization')->find($id)?->submission?->project?->organization,
            'page' => fn (int|string $id) => Page::with('project.organization')->find($id)?->project?->organization,
            'section' => fn (int|string $id) => Section::with('page.project.organization')->find($id)?->page?->project?->organization,
            'profile' => fn (int|string $id) => TestProfile::with('project.organization')->find($id)?->project?->organization,
        ] as $parameter => $resolveOrganization) {
            $value = $route->parameter($parameter);
            if ($value === null) {
                continue;
            }

            if ($value instanceof Model) {
                $value = $value->getKey();
            }

            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                return $resolveOrganization($value);
            }
        }

        if ($route->named('issues.store')) {
            $projectId = $request->input('project_id');
            if (is_int($projectId) || (is_string($projectId) && ctype_digit($projectId))) {
                return Project::with('organization')->find($projectId)?->organization;
            }
        }

        return null;
    }
}
