<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\Issue;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Section;
use App\Models\TestProfile;
use App\Models\TestSession;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Create Demo Users
        $admin = User::firstOrCreate([
            'email' => 'admin@example.com',
        ], [
            'name' => 'Mike (Admin)',
            'password' => Hash::make('password'),
        ]);

        $tester = User::firstOrCreate([
            'email' => 'tester@example.com',
        ], [
            'name' => 'Sarah (Tester)',
            'password' => Hash::make('password'),
        ]);

        $developer = User::firstOrCreate([
            'email' => 'dev@example.com',
        ], [
            'name' => 'David (Developer)',
            'password' => Hash::make('password'),
        ]);

        // 2. Create Demo Project
        $project = Project::firstOrCreate([
            'project_code' => 'PRJ-00001',
        ], [
            'name' => 'Hayim E-Commerce Platform',
            'description' => 'Comprehensive user testing and issue tracking for the Hayim web and mobile store.',
            'url' => 'https://example.com',
            'created_by_id' => $admin->id,
        ]);

        // 3. Assign Project Memberships
        ProjectMember::firstOrCreate([
            'project_id' => $project->id,
            'user_id' => $admin->id,
        ], ['role' => 'ADMIN', 'status' => 'ACTIVE']);

        ProjectMember::firstOrCreate([
            'project_id' => $project->id,
            'user_id' => $tester->id,
        ], ['role' => 'TESTER', 'status' => 'ACTIVE']);

        ProjectMember::firstOrCreate([
            'project_id' => $project->id,
            'user_id' => $developer->id,
        ], ['role' => 'DEVELOPER', 'status' => 'ACTIVE']);

        // 4. Create Testing Pages & Sections
        $page1 = Page::firstOrCreate([
            'project_id' => $project->id,
            'title' => 'Homepage & Navigation',
        ], [
            'description' => 'Verify hero banner, category navigation links, and search bar responsiveness.',
            'url' => 'https://example.com/',
            'instructions' => 'Click all main category links, test search query input, and check layout on mobile breakpoint.',
            'display_order' => 1,
        ]);

        Section::firstOrCreate(['page_id' => $page1->id, 'title' => 'Top Navigation Header'], ['display_order' => 1]);
        Section::firstOrCreate(['page_id' => $page1->id, 'title' => 'Hero Banner Slider'], ['display_order' => 2]);

        $page2 = Page::firstOrCreate([
            'project_id' => $project->id,
            'title' => 'Registration & Login',
        ], [
            'description' => 'Test user authentication forms, password strength validation, and social login buttons.',
            'url' => 'https://example.com/register',
            'instructions' => 'Attempt registration with invalid email formats and verify clear validation error messages.',
            'display_order' => 2,
        ]);

        Section::firstOrCreate(['page_id' => $page2->id, 'title' => 'Registration Form Fields'], ['display_order' => 1]);
        Section::firstOrCreate(['page_id' => $page2->id, 'title' => 'OAuth Social Auth Buttons'], ['display_order' => 2]);

        $page3 = Page::firstOrCreate([
            'project_id' => $project->id,
            'title' => 'Product Catalog & Filters',
        ], [
            'description' => 'Verify price filter sliders, category checkboxes, and sorting dropdowns.',
            'url' => 'https://example.com/products',
            'instructions' => 'Apply multiple filters simultaneously and verify correct result counts.',
            'display_order' => 3,
        ]);

        $page4 = Page::firstOrCreate([
            'project_id' => $project->id,
            'title' => 'Shopping Cart & Checkout',
        ], [
            'description' => 'Test cart item count updates, coupon code input, payment gateway selection, and checkout form.',
            'url' => 'https://example.com/checkout',
            'instructions' => 'Add product to cart, apply sample coupon code, and proceed to payment selection.',
            'display_order' => 4,
        ]);

        // 5. Create Test Profile for Tester
        $profile = TestProfile::firstOrCreate([
            'user_id' => $tester->id,
            'device_type' => 'Mobile Phone',
            'operating_system' => 'Android',
        ], [
            'browser' => 'Chrome',
            'language' => 'English',
            'currency' => 'NGN',
            'additional_information' => 'Testing on Google Pixel 7 (Android 14, 1080p display)',
        ]);

        // 6. Create Test Session
        $session = TestSession::firstOrCreate([
            'session_code' => 'SES-00045',
        ], [
            'project_id' => $project->id,
            'user_id' => $tester->id,
            'test_profile_id' => $profile->id,
            'current_page_id' => $page2->id,
            'status' => 'IN_PROGRESS',
        ]);

        // 7. Seed Sample Issues
        Issue::firstOrCreate([
            'issue_code' => 'ISS-00101',
        ], [
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'reported_by_id' => $tester->id,
            'page_id' => $page1->id,
            'test_profile_id' => $profile->id,
            'title' => 'Hero banner logo overlaps search input on mobile screen width',
            'description' => 'When viewing on 375px mobile breakpoint, the site logo collides with the search input bar.',
            'status' => 'PENDING',
        ]);

        Issue::firstOrCreate([
            'issue_code' => 'ISS-00102',
        ], [
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'reported_by_id' => $tester->id,
            'assigned_to_id' => $developer->id,
            'page_id' => $page2->id,
            'test_profile_id' => $profile->id,
            'title' => 'Login submit button unresponsive on double tap',
            'description' => 'Quickly tapping the login button twice causes form freeze without sending HTTP request.',
            'status' => 'IN_PROGRESS',
        ]);

        Issue::firstOrCreate([
            'issue_code' => 'ISS-00103',
        ], [
            'project_id' => $project->id,
            'test_session_id' => $session->id,
            'reported_by_id' => $tester->id,
            'assigned_to_id' => $developer->id,
            'page_id' => $page4->id,
            'test_profile_id' => $profile->id,
            'title' => 'Coupon code discount not deducting total price properly',
            'description' => 'Applying 10% coupon code shows success toast but grand total remains unchanged.',
            'status' => 'RESOLVED',
            'resolved_at' => now()->subHours(2),
        ]);

        ActivityLog::create([
            'project_id' => $project->id,
            'user_id' => $admin->id,
            'message' => 'Demo testing environment initialized with sample pages and issues.',
        ]);
    }
}
