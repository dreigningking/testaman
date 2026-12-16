<?php

namespace App\Http\Middleware;

use App\Models\ProjectMember;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProjectRoleMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        $user = $request->user();
        if (! $user) {
            return redirect()->route('login');
        }

        $projectParam = $request->route('project');
        $projectId = null;

        if ($projectParam) {
            $projectId = is_object($projectParam) ? $projectParam->id : $projectParam;
        } else {
            $projectId = $request->input('project_id');
        }

        if (! $projectId) {
            return $next($request);
        }

        $member = ProjectMember::where('project_id', $projectId)
            ->where('user_id', $user->id)
            ->first();

        if (! $member) {
            abort(403, 'You are not a member of this project.');
        }

        if (! empty($roles) && ! in_array($member->role, $roles, true)) {
            abort(403, 'Unauthorized access for your role in this project.');
        }

        $request->attributes->set('active_project_member', $member);

        return $next($request);
    }
}
