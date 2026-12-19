<?php

namespace App\Services;

use App\Models\TesterProfile;
use App\Models\TestProfile;
use Illuminate\Support\Collection;

class TestProfileMatcher
{
    public function matches(
        TestProfile $required,
        TesterProfile $testerProfile,
        ?int $detectedScreenWidth = null,
        ?int $detectedScreenHeight = null,
        bool $requireLiveScreenCheck = false,
    ): bool {
        return $this->mismatchReasons(
            $required,
            $testerProfile,
            $detectedScreenWidth,
            $detectedScreenHeight,
            $requireLiveScreenCheck,
        ) === [];
    }

    /**
     * @return list<string>
     */
    public function mismatchReasons(
        TestProfile $required,
        TesterProfile $testerProfile,
        ?int $detectedScreenWidth = null,
        ?int $detectedScreenHeight = null,
        bool $requireLiveScreenCheck = false,
    ): array {
        $reasons = [];

        if (! $this->isAny($required->device_type)
            && ! $this->equals($required->device_type, $testerProfile->device_type)) {
            $reasons[] = "Requires device type: {$required->device_type}.";
        }

        if (! $this->isAny($required->operating_system)
            && ! $this->equals($required->operating_system, $testerProfile->operating_system)) {
            $reasons[] = "Requires operating system: {$required->operating_system}.";
        }

        if (! $this->isAny($required->browser)
            && ! $this->equals($required->browser, $testerProfile->browser)) {
            $reasons[] = "Requires browser: {$required->browser}.";
        }

        if (! $this->isAny($required->language)
            && ! $this->equals($required->language, $testerProfile->language)) {
            $reasons[] = "Requires language: {$required->language}.";
        }

        if ($this->hasScreenSizeRequirement($required)) {
            $reasons = [
                ...$reasons,
                ...$this->screenDimensionMismatchReasons(
                    $required,
                    $testerProfile->screen_width,
                    $testerProfile->screen_height,
                    'Saved profile screen size',
                ),
            ];

            if ($requireLiveScreenCheck || $detectedScreenWidth !== null || $detectedScreenHeight !== null) {
                $reasons = [
                    ...$reasons,
                    ...$this->screenDimensionMismatchReasons(
                        $required,
                        $detectedScreenWidth,
                        $detectedScreenHeight,
                        'Current device screen size',
                    ),
                ];
            }
        }

        return $reasons;
    }

    public function hasScreenSizeRequirement(TestProfile $profile): bool
    {
        return $profile->min_screen_width !== null
            || $profile->max_screen_width !== null
            || $profile->min_screen_height !== null
            || $profile->max_screen_height !== null;
    }

    /**
     * @param  Collection<int, TestProfile>  $requiredProfiles
     * @param  Collection<int, TesterProfile>  $testerProfiles
     * @return list<array{project_profile: TestProfile, matching_tester_profiles: list<TesterProfile>}>
     */
    public function matchProjectProfiles(Collection $requiredProfiles, Collection $testerProfiles): array
    {
        $matches = [];

        foreach ($requiredProfiles as $required) {
            $matchingPersonal = $testerProfiles
                ->filter(fn (TesterProfile $personal): bool => $this->matches($required, $personal))
                ->values()
                ->all();

            if ($matchingPersonal !== []) {
                $matches[] = [
                    'project_profile' => $required,
                    'matching_tester_profiles' => $matchingPersonal,
                ];
            }
        }

        return $matches;
    }

    /**
     * @return list<string>
     */
    private function screenDimensionMismatchReasons(
        TestProfile $required,
        ?int $width,
        ?int $height,
        string $subject,
    ): array {
        $reasons = [];

        if ($required->min_screen_width !== null && ($width === null || $width < $required->min_screen_width)) {
            $reasons[] = "{$subject} width must be at least {$required->min_screen_width}px.";
        }

        if ($required->max_screen_width !== null && ($width === null || $width > $required->max_screen_width)) {
            $reasons[] = "{$subject} width must be at most {$required->max_screen_width}px.";
        }

        if ($required->min_screen_height !== null && ($height === null || $height < $required->min_screen_height)) {
            $reasons[] = "{$subject} height must be at least {$required->min_screen_height}px.";
        }

        if ($required->max_screen_height !== null && ($height === null || $height > $required->max_screen_height)) {
            $reasons[] = "{$subject} height must be at most {$required->max_screen_height}px.";
        }

        return $reasons;
    }

    private function isAny(?string $value): bool
    {
        $normalized = mb_strtolower(trim((string) $value));

        return $normalized === '' || $normalized === 'any';
    }

    private function equals(?string $expected, ?string $actual): bool
    {
        return mb_strtolower(trim((string) $expected)) === mb_strtolower(trim((string) $actual));
    }
}
