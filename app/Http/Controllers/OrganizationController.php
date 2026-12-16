<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationController extends Controller
{
    public function index(Request $request): Response
    {
        $memberships = OrganizationMember::with(['organization' => fn ($query) => $query->withCount(['projects', 'members'])])
            ->where('user_id', $request->user()->id)
            ->latest('updated_at')
            ->get();

        return Inertia::render('Organizations/Index', [
            'organizations' => $memberships->map(fn (OrganizationMember $membership) => [
                'id' => $membership->organization->id,
                'name' => $membership->organization->name,
                'logo' => $membership->organization->logo,
                'role' => $membership->role,
                'projects_count' => $membership->organization->projects_count,
                'members_count' => $membership->organization->members_count,
            ]),
            'canCreateOrganization' => $memberships->count() < config('platform.free_plan.organizations_per_user'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'logo' => ['nullable', 'url', 'max:2048'],
        ]);

        $organization = DB::transaction(function () use ($request, $validated): ?Organization {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();

            if ($request->user()->organizationMemberships()->count() >= config('platform.free_plan.organizations_per_user')) {
                return null;
            }

            $organization = Organization::create([
                'name' => $validated['name'],
                'logo' => $validated['logo'] ?? null,
                'created_by_id' => $request->user()->id,
            ]);

            OrganizationMember::create([
                'organization_id' => $organization->id,
                'user_id' => $request->user()->id,
                'role' => 'ADMIN',
            ]);

            return $organization;
        });

        if (! $organization) {
            return redirect()->back()->withErrors([
                'organization' => 'You have reached the organization limit on your current plan. Upgrade to create another organization.',
            ]);
        }

        return redirect()->route('projects.index', ['organization_id' => $organization->id])
            ->with('success', 'Organization created successfully.');
    }
}
