<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\TesterProfile;
use App\Models\TestProfile;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TestProfileController extends Controller
{
    public function projectIndex(Request $request, Project $project): Response
    {
        $userRole = $project->effectiveRoleFor($request->user());
        if ($userRole === null) {
            abort(404);
        }

        $canViewCredentials = in_array($userRole, ['ADMIN', 'DEVELOPER'], true);

        return Inertia::render('TestProfiles/Index', [
            'project' => $project,
            'userRole' => $userRole,
            'profiles' => TestProfile::with(['sessions' => function ($query) use ($request): void {
                $query->where('user_id', $request->user()->id)
                    ->with(['project', 'currentPage']);
            }])
                ->where('project_id', $project->id)
                ->latest()
                ->get()
                ->map(function (TestProfile $profile) use ($canViewCredentials): TestProfile {
                    if ($canViewCredentials) {
                        $profile->makeVisible('test_credentials');
                    }

                    return $this->withLastSession($profile);
                }),
        ]);
    }

    public function index(Request $request): Response
    {
        $profiles = TesterProfile::with(['sessions' => function ($query) use ($request): void {
            $query->where('user_id', $request->user()->id)
                ->with([
                    'project.organization' => fn ($orgQuery) => $orgQuery
                        ->withCount(['projects', 'members'])
                        ->with('currentSubscription.plan'),
                    'currentPage',
                ]);
        }])
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get()
            ->map(function (TesterProfile $profile): TesterProfile {
                $profile->setRelation(
                    'sessions',
                    $profile->sessions->filter(
                        fn ($session): bool => $session->project?->organization?->hasActiveSubscription() ?? true
                    )->values(),
                );

                return $this->withLastSession($profile);
            });

        return Inertia::render('TestProfiles/Index', [
            'profiles' => $profiles,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatePersonalProfile($request);

        TesterProfile::create([
            ...$validated,
            'user_id' => $request->user()->id,
        ]);

        return redirect()->back()->with('success', 'Test profile created.');
    }

    public function storeForProject(Request $request, Project $project): RedirectResponse
    {
        $this->projectEditor($request, $project);

        $validated = $this->validateProjectProfile($request);

        $project->testProfiles()->create([
            ...$validated,
            'user_id' => $request->user()->id,
        ]);

        return redirect()->back()->with('success', 'Project test profile created.');
    }

    public function update(Request $request, TesterProfile $profile): RedirectResponse
    {
        if ($profile->user_id !== $request->user()->id) {
            abort(403);
        }

        if ($profile->sessions()->where('status', 'IN_PROGRESS')->exists()) {
            return redirect()->back()->withErrors([
                'device_type' => 'Finish or discard your active test session using this device profile before editing it.',
            ]);
        }

        $validated = $this->validatePersonalProfile($request);
        $profile->update($validated);

        return redirect()->back()->with('success', 'Test profile updated.');
    }

    public function updateForProject(Request $request, Project $project, TestProfile $profile): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensureProfileBelongsToProject($profile, $project);

        $validated = $this->validateProjectProfile($request);
        $profile->update($validated);

        return redirect()->back()->with('success', 'Project test profile updated.');
    }

    public function destroy(Request $request, TesterProfile $profile): RedirectResponse
    {
        if ($profile->user_id !== $request->user()->id) {
            abort(403);
        }

        if ($profile->sessions()->where('status', 'IN_PROGRESS')->exists()) {
            return redirect()->back()->withErrors([
                'profile' => 'Finish or discard your active test session using this device profile before deleting it.',
            ]);
        }

        $profile->delete();

        return redirect()->back()->with('success', 'Test profile deleted.');
    }

    public function destroyForProject(Request $request, Project $project, TestProfile $profile): RedirectResponse
    {
        $this->projectEditor($request, $project);
        $this->ensureProfileBelongsToProject($profile, $project);

        if ($profile->submissions()->exists() || $profile->issues()->exists() || $profile->sessions()->exists()) {
            return redirect()->back()->withErrors([
                'profile' => 'This test profile cannot be deleted because it has recorded sessions, submissions, or issues.',
            ]);
        }

        $profile->delete();

        return redirect()->back()->with('success', 'Project test profile deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePersonalProfile(Request $request): array
    {
        $rejectAny = function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && mb_strtolower(trim($value)) === 'any') {
                $fail('Personal device profiles must specify an exact value rather than "Any".');
            }
        };

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'device_type' => ['required', 'string', 'max:100', $rejectAny],
            'operating_system' => ['required', 'string', 'max:100', $rejectAny],
            'browser' => ['nullable', 'string', 'max:100', $rejectAny],
            'screen_width' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'screen_height' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'language' => ['required', 'string', 'max:50', $rejectAny],
            'currency' => ['required', 'string', 'max:50'],
            'custom_parameters' => ['nullable', 'array', 'max:20'],
            'custom_parameters.*.key' => ['required', 'string', 'max:80'],
            'custom_parameters.*.value' => ['required', 'string', 'max:255'],
            'additional_information' => ['nullable', 'string', 'max:2000'],
        ]);

        return [
            'name' => $validated['name'] ?? null,
            'device_type' => $validated['device_type'],
            'operating_system' => $validated['operating_system'],
            'browser' => $validated['browser'] ?: null,
            'screen_width' => $validated['screen_width'] ?? null,
            'screen_height' => $validated['screen_height'] ?? null,
            'language' => $validated['language'],
            'currency' => $validated['currency'],
            'custom_parameters' => $this->normalizeCustomParameters($validated['custom_parameters'] ?? null),
            'additional_information' => $validated['additional_information'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateProjectProfile(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'device_type' => ['required', 'string', 'max:100'],
            'operating_system' => ['required', 'string', 'max:100'],
            'browser' => ['nullable', 'string', 'max:100'],
            'min_screen_width' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'max_screen_width' => [
                'nullable',
                'integer',
                'min:100',
                'max:10000',
                Rule::when($request->filled('min_screen_width'), ['gte:min_screen_width']),
            ],
            'min_screen_height' => ['nullable', 'integer', 'min:100', 'max:10000'],
            'max_screen_height' => [
                'nullable',
                'integer',
                'min:100',
                'max:10000',
                Rule::when($request->filled('min_screen_height'), ['gte:min_screen_height']),
            ],
            'language' => ['required', 'string', 'max:50'],
            'currency' => ['required', 'string', 'max:50'],
            'custom_parameters' => ['nullable', 'array', 'max:20'],
            'custom_parameters.*.key' => ['required', 'string', 'max:80'],
            'custom_parameters.*.value' => ['required', 'string', 'max:255'],
            'test_credentials' => ['nullable', 'array'],
            'test_credentials.email' => ['nullable', 'string', 'max:255'],
            'test_credentials.password' => ['nullable', 'string', 'max:255'],
            'test_credentials.notes' => ['nullable', 'string', 'max:1000'],
            'additional_information' => ['nullable', 'string', 'max:2000'],
        ]);

        $credentials = $validated['test_credentials'] ?? null;
        if (is_array($credentials)) {
            $credentials = array_filter([
                'email' => trim((string) ($credentials['email'] ?? '')),
                'password' => trim((string) ($credentials['password'] ?? '')),
                'notes' => trim((string) ($credentials['notes'] ?? '')),
            ], fn (string $value): bool => $value !== '');
            $credentials = $credentials === [] ? null : $credentials;
        }

        return [
            'name' => $validated['name'] ?? null,
            'device_type' => $validated['device_type'],
            'operating_system' => $validated['operating_system'],
            'browser' => $validated['browser'] ?: null,
            'min_screen_width' => $validated['min_screen_width'] ?? null,
            'max_screen_width' => $validated['max_screen_width'] ?? null,
            'min_screen_height' => $validated['min_screen_height'] ?? null,
            'max_screen_height' => $validated['max_screen_height'] ?? null,
            'language' => $validated['language'],
            'currency' => $validated['currency'],
            'custom_parameters' => $this->normalizeCustomParameters($validated['custom_parameters'] ?? null),
            'test_credentials' => $credentials,
            'additional_information' => $validated['additional_information'] ?? null,
        ];
    }

    /**
     * @param  array<int, array{key: string, value: string}>|null  $parameters
     * @return list<array{key: string, value: string}>|null
     */
    private function normalizeCustomParameters(?array $parameters): ?array
    {
        if (! is_array($parameters) || $parameters === []) {
            return null;
        }

        $normalized = [];
        foreach ($parameters as $param) {
            $key = trim((string) ($param['key'] ?? ''));
            $value = trim((string) ($param['value'] ?? ''));
            if ($key !== '' && $value !== '') {
                $normalized[] = ['key' => $key, 'value' => $value];
            }
        }

        return $normalized === [] ? null : $normalized;
    }

    private function projectEditor(Request $request, Project $project): string
    {
        $role = $project->effectiveRoleFor($request->user());
        if ($role === null) {
            abort(404);
        }

        if (! in_array($role, ['ADMIN', 'DEVELOPER'], true)) {
            abort(403, 'Only project admins and developers can manage test profiles.');
        }

        return $role;
    }

    private function ensureProfileBelongsToProject(TestProfile $profile, Project $project): void
    {
        if ($profile->project_id !== $project->id) {
            abort(404);
        }
    }

    private function withLastSession(TestProfile|TesterProfile $profile): TestProfile|TesterProfile
    {
        $lastSession = $profile->sessions->sortByDesc('updated_at')->first();
        $profile->last_session = $lastSession ? [
            'id' => $lastSession->id,
            'project_name' => $lastSession->project->name ?? 'Unknown Project',
            'current_page_title' => $lastSession->currentPage->title ?? 'First Page',
            'status' => $lastSession->status,
            'updated_at' => $lastSession->updated_at->diffForHumans(),
        ] : null;

        return $profile;
    }
}
