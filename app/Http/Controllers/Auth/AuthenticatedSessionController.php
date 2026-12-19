<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\Invitation;
use App\Models\OrganizationInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(Request $request): Response
    {
        $invitation = OrganizationInvitation::where('token', $request->string('invitation_token')->toString())
            ->first();
        $projectInvitation = Invitation::where('token', $request->string('project_invitation_token')->toString())
            ->first();

        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'demoLoginEnabled' => app()->isLocal(),
            'invitationToken' => $invitation?->token,
            'invitationEmail' => $invitation?->email,
            'projectInvitationToken' => $projectInvitation?->token,
            'projectInvitationEmail' => $projectInvitation?->email,
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $invitation = OrganizationInvitation::where('token', $request->string('invitation_token')->toString())
            ->first();

        if ($invitation) {
            return redirect()->route('organization-invitations.show', $invitation->token);
        }

        $projectInvitation = Invitation::where('token', $request->string('project_invitation_token')->toString())
            ->first();

        if ($projectInvitation) {
            return redirect()->route('project-invitations.show', $projectInvitation->token);
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $invitation = OrganizationInvitation::where('token', $request->string('invitation_token')->toString())
            ->first();
        $projectInvitation = Invitation::where('token', $request->string('project_invitation_token')->toString())
            ->first();

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        if ($invitation) {
            return redirect()->route('organization-invitations.show', $invitation->token);
        }

        return $projectInvitation
            ? redirect()->route('project-invitations.show', $projectInvitation->token)
            : redirect('/');
    }
}
