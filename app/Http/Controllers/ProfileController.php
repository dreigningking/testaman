<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectMember;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => session('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        $blocked = DB::transaction(function () use ($user): bool {
            $ownsOrganizations = Organization::query()
                ->where('created_by_id', $user->id)
                ->exists();

            $ownsSharedProjects = Project::query()
                ->where('created_by_id', $user->id)
                ->whereHas('members', fn ($query) => $query->where('user_id', '!=', $user->id))
                ->exists();

            $adminProjectIds = ProjectMember::query()
                ->where('user_id', $user->id)
                ->where('role', 'ADMIN')
                ->pluck('project_id');

            $isSoleProjectAdmin = false;
            if ($adminProjectIds->isNotEmpty()) {
                $projectsWithOtherAdmins = ProjectMember::query()
                    ->whereIn('project_id', $adminProjectIds)
                    ->where('role', 'ADMIN')
                    ->where('user_id', '!=', $user->id)
                    ->distinct()
                    ->pluck('project_id');

                $soleIds = $adminProjectIds->diff($projectsWithOtherAdmins);
                if ($soleIds->isNotEmpty()) {
                    $isSoleProjectAdmin = ProjectMember::query()
                        ->whereIn('project_id', $soleIds)
                        ->where('user_id', '!=', $user->id)
                        ->exists();
                }
            }

            if ($ownsOrganizations || $ownsSharedProjects || $isSoleProjectAdmin) {
                return true;
            }

            Auth::logout();
            $user->delete();

            return false;
        });

        if ($blocked) {
            return Redirect::back()->withErrors([
                'password' => 'Delete your owned organizations and transfer or remove shared projects before deleting your account.',
            ]);
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }
}
