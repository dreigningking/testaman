<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\Issue;
use App\Models\IssueHistory;
use App\Models\Page;
use App\Models\Project;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\TestSubmission;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoIssueSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
        $developer = User::query()->where('email', 'dev@example.com')->firstOrFail();
        $project = Project::query()->where('project_code', 'PRJ-00001')->firstOrFail();
        $session = TestSession::query()->where('session_code', 'SES-00045')->firstOrFail();
        $profile = TestProfile::query()->whereKey($session->test_profile_id)->firstOrFail();
        $pages = Page::query()->where('project_id', $project->id)->get()->keyBy('title');
        $submissionsByPageId = TestSubmission::query()
            ->where('test_session_id', $session->id)
            ->get()
            ->keyBy('page_id');

        $issues = [
            [
                'issue_code' => 'ISS-00101',
                'page_title' => 'Homepage & Navigation',
                'title' => 'Hero banner logo overlaps search input on mobile screen width',
                'description' => 'When viewing at a 375px mobile breakpoint, the site logo collides with the search input bar.',
                'status' => 'PENDING',
                'assigned_to_id' => null,
            ],
            [
                'issue_code' => 'ISS-00102',
                'page_title' => 'Registration & Login',
                'title' => 'Login submit button unresponsive on double tap',
                'description' => 'Quickly tapping the login button twice causes form freeze without sending an HTTP request.',
                'status' => 'IN_PROGRESS',
                'assigned_to_id' => $developer->id,
            ],
            [
                'issue_code' => 'ISS-00103',
                'page_title' => 'Shopping Cart & Checkout',
                'title' => 'Coupon code discount not deducting total price properly',
                'description' => 'Applying a 10% coupon code shows a success message but the grand total remains unchanged.',
                'status' => 'RESOLVED',
                'assigned_to_id' => $developer->id,
                'resolved_at' => now()->subHours(2),
            ],
        ];

        foreach ($issues as $issueData) {
            $pageTitle = $issueData['page_title'];
            unset($issueData['page_title']);
            $pageId = $pages->get($pageTitle)?->id;
            $submissionId = $pageId ? $submissionsByPageId->get($pageId)?->id : null;

            $issue = Issue::query()->firstOrCreate(
                ['issue_code' => $issueData['issue_code']],
                [
                    ...$issueData,
                    'project_id' => $project->id,
                    'test_session_id' => $session->id,
                    'test_submission_id' => $submissionId,
                    'reported_by_id' => $admin->id,
                    'page_id' => $pageId,
                    'test_profile_id' => $profile->id,
                ],
            );

            IssueHistory::query()->firstOrCreate(
                [
                    'issue_id' => $issue->id,
                    'action' => 'CREATED',
                ],
                [
                    'user_id' => $admin->id,
                    'old_value' => null,
                    'new_value' => $issue->status,
                ],
            );
        }

        ActivityLog::query()->firstOrCreate([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'message' => 'Demo testing environment initialized with sample pages and issues.',
        ]);
    }
}
