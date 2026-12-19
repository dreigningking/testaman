<?php

namespace App\Http\Middleware;

use App\Models\Issue;
use App\Models\IssueAttachment;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Section;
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

        // Prevent cross-tenant existence / org-ID oracle: only redirect users who belong to this org or its projects.
        if (! $this->userBelongsToOrganization($request, $organization)) {
            return $next($request);
        }

        if ($organization->isInSubscriptionRecovery()
            && in_array($request->route()?->getName(), [
                'organizations.members.index',
                'organizations.members.destroy',
                'organizations.destroy',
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

        if ($route->named('organizations.subscription.*')
            || $route->named('marketplace.*')
            || $route->named('test-profiles.*')) {
            return null;
        }

        $projectParam = $route->parameter('project');
        if ($projectParam instanceof Project) {
            return $projectParam->loadMissing('organization')->organization;
        }
        if (is_string($projectParam) && $projectParam !== '') {
            return Project::with('organization')->where('slug', $projectParam)->first()?->organization;
        }

        foreach ([
            'organization' => fn (int|string $id) => Organization::find($id),
            'session' => fn (int|string $id) => TestSession::with('project.organization')->find($id)?->project?->organization,
            'submission' => fn (int|string $id) => TestSubmission::with('project.organization')->find($id)?->project?->organization,
            'issue' => fn (int|string $id) => Issue::with('project.organization')->find($id)?->project?->organization,
            'attachment' => $route->named('issues.attachments.show')
                ? fn (int|string $id) => IssueAttachment::with('issue.project.organization')->find($id)?->issue?->project?->organization
                : fn (int|string $id) => TestSubmissionAttachment::with('submission.project.organization')->find($id)?->submission?->project?->organization,
            'page' => fn (int|string $id) => Page::with('project.organization')->find($id)?->project?->organization,
            'section' => fn (int|string $id) => Section::with('page.project.organization')->find($id)?->page?->project?->organization,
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
            $submissionId = $request->input('test_submission_id');
            if (is_int($submissionId) || (is_string($submissionId) && ctype_digit($submissionId))) {
                return TestSubmission::with('project.organization')->find($submissionId)?->project?->organization;
            }

            $projectId = $request->input('project_id');
            if (is_int($projectId) || (is_string($projectId) && ctype_digit($projectId))) {
                return Project::with('organization')->find($projectId)?->organization;
            }
        }

        return null;
    }

    private function userBelongsToOrganization(Request $request, Organization $organization): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        if (OrganizationMember::where('organization_id', $organization->id)->where('user_id', $user->id)->exists()) {
            return true;
        }

        return ProjectMember::query()
            ->where('user_id', $user->id)
            ->whereHas('project', fn ($query) => $query->where('organization_id', $organization->id))
            ->exists();
    }
}
