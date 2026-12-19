<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\OrganizationInvitation;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $invitationToken = $request->string('invitation_token')->toString();
        $projectInvitationToken = $request->string('project_invitation_token')->toString();
        $organizationInvitation = null;
        $projectInvitation = null;

        if ($invitationToken !== '' && $projectInvitationToken !== '') {
            throw ValidationException::withMessages([
                'invitation_token' => 'Only one invitation can be used to register.',
            ]);
        }

        if ($invitationToken !== '') {
            $organizationInvitation = OrganizationInvitation::where('token', $invitationToken)
                ->where('status', 'PENDING')
                ->first();

            if (! $organizationInvitation) {
                throw ValidationException::withMessages([
                    'invitation_token' => 'This invitation is no longer available.',
                ]);
            }

            if ($organizationInvitation->expires_at->isPast()) {
                $organizationInvitation->update(['status' => 'EXPIRED']);

                throw ValidationException::withMessages([
                    'invitation_token' => 'This invitation has expired.',
                ]);
            }

            $request->merge([
                'email' => mb_strtolower(trim($request->string('email')->toString())),
            ]);
        }

        if ($projectInvitationToken !== '') {
            $projectInvitation = Invitation::where('token', $projectInvitationToken)
                ->where('status', 'PENDING')
                ->first();

            if (! $projectInvitation) {
                throw ValidationException::withMessages([
                    'project_invitation_token' => 'This invitation is no longer available.',
                ]);
            }

            if ($projectInvitation->expires_at?->isPast()) {
                $projectInvitation->update(['status' => 'EXPIRED']);

                throw ValidationException::withMessages([
                    'project_invitation_token' => 'This invitation has expired.',
                ]);
            }

            $request->merge([
                'email' => mb_strtolower(trim($request->string('email')->toString())),
            ]);
        }

        $invitationEmail = $organizationInvitation?->email ?? $projectInvitation?->email;

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => $invitationEmail
                ? [
                    'required',
                    'string',
                    'email',
                    'max:255',
                    Rule::in([mb_strtolower(trim($invitationEmail))]),
                    'unique:'.User::class,
                ]
                : ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
            'invitation_token' => ['nullable', 'string'],
            'project_invitation_token' => ['nullable', 'string'],
        ]);

        $isInvitedRegistration = $organizationInvitation !== null || $projectInvitation !== null;

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        if ($isInvitedRegistration) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        event(new Registered($user));

        Auth::login($user);

        if ($organizationInvitation) {
            return redirect()->route('organization-invitations.show', $organizationInvitation->token);
        }

        if ($projectInvitation) {
            return redirect()->route('project-invitations.show', $projectInvitation->token);
        }

        return redirect(route('dashboard', absolute: false));
    }
}
