<?php

namespace Database\Seeders;

use App\Models\Page;
use App\Models\Project;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoTestSessionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $tester = User::query()->where('email', 'tester@example.com')->firstOrFail();
        $project = Project::query()->where('project_code', 'PRJ-00001')->firstOrFail();
        $page = Page::query()
            ->where('project_id', $project->id)
            ->where('title', 'Registration & Login')
            ->firstOrFail();

        $profile = TestProfile::query()->firstOrCreate(
            [
                'user_id' => $tester->id,
                'device_type' => 'Mobile Phone',
                'operating_system' => 'Android',
            ],
            [
                'browser' => 'Chrome',
                'language' => 'English',
                'currency' => 'NGN',
                'additional_information' => 'Testing on Google Pixel 7 (Android 14, 1080p display)',
            ],
        );

        TestSession::query()->firstOrCreate(
            ['session_code' => 'SES-00045'],
            [
                'project_id' => $project->id,
                'user_id' => $tester->id,
                'test_profile_id' => $profile->id,
                'current_page_id' => $page->id,
                'status' => 'IN_PROGRESS',
            ],
        );
    }
}
