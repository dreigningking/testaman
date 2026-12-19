<?php

namespace Database\Seeders;

use App\Models\Page;
use App\Models\Project;
use App\Models\TesterProfile;
use App\Models\TestPath;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\TestSubmission;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoTestSessionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
        $tester = User::query()->where('email', 'tester@example.com')->firstOrFail();
        $project = Project::query()->where('project_code', 'PRJ-00001')->firstOrFail();
        $path = TestPath::query()->where('project_id', $project->id)->first();
        $page = Page::query()
            ->where('project_id', $project->id)
            ->where('title', 'Registration & Login')
            ->firstOrFail();

        $profile = TestProfile::query()->firstOrCreate(
            [
                'project_id' => $project->id,
                'device_type' => 'Mobile Phone',
                'operating_system' => 'Android',
            ],
            [
                'user_id' => $project->created_by_id,
                'name' => 'Android Mobile Chrome',
                'browser' => 'Chrome',
                'language' => 'English',
                'currency' => 'NGN',
                'additional_information' => 'Mobile Android checkout testing requirement',
            ],
        );

        $testerProfile = TesterProfile::query()->firstOrCreate(
            [
                'user_id' => $tester->id,
                'device_type' => 'Mobile Phone',
                'operating_system' => 'Android',
            ],
            [
                'name' => 'Google Pixel 7',
                'browser' => 'Chrome',
                'screen_width' => 412,
                'screen_height' => 915,
                'language' => 'English',
                'currency' => 'NGN',
                'additional_information' => 'Testing on Google Pixel 7 (Android 14, 1080p display)',
            ],
        );

        $session = TestSession::query()->firstOrCreate(
            ['session_code' => 'SES-00045'],
            [
                'project_id' => $project->id,
                'test_path_id' => $path?->id,
                'user_id' => $tester->id,
                'test_profile_id' => $profile->id,
                'tester_profile_id' => $testerProfile->id,
                'detected_screen_width' => 412,
                'detected_screen_height' => 915,
                'current_page_id' => $page->id,
                'status' => 'IN_PROGRESS',
                'started_at' => now()->subHours(3),
                'last_activity_at' => now()->subHour(),
            ],
        );

        $pages = Page::query()->where('project_id', $project->id)->get()->keyBy('title');

        foreach ([
            [
                'page_title' => 'Homepage & Navigation',
                'tag' => 'ISSUE',
                'review_status' => 'ISSUE_RAISED',
                'feedback' => 'On my Pixel 7 at 412px width, the top logo overlaps the search input bar.',
            ],
            [
                'page_title' => 'Registration & Login',
                'tag' => 'ISSUE',
                'review_status' => 'ISSUE_RAISED',
                'feedback' => 'Double-tapping the Login button freezes the form with no network request.',
            ],
            [
                'page_title' => 'Shopping Cart & Checkout',
                'tag' => 'ISSUE',
                'review_status' => 'ISSUE_RAISED',
                'feedback' => 'Applying a 10% coupon shows a success banner, but the grand total never decreases.',
            ],
        ] as $sub) {
            $targetPage = $pages->get($sub['page_title']);
            if (! $targetPage) {
                continue;
            }

            TestSubmission::query()->firstOrCreate(
                [
                    'project_id' => $project->id,
                    'test_session_id' => $session->id,
                    'page_id' => $targetPage->id,
                    'user_id' => $tester->id,
                ],
                [
                    'organization_id' => $project->organization_id,
                    'test_profile_id' => $profile->id,
                    'test_path_id' => $path?->id,
                    'tag' => $sub['tag'],
                    'review_status' => $sub['review_status'],
                    'reviewed_by_id' => $admin->id,
                    'reviewed_at' => now()->subHours(2),
                    'detected_screen_width' => 412,
                    'detected_screen_height' => 915,
                    'feedback' => $sub['feedback'],
                    'submitted_at' => now()->subHours(3),
                ],
            );
        }
    }
}
