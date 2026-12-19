<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Section;
use App\Models\TestPath;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoProjectSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
        $tester = User::query()->where('email', 'tester@example.com')->firstOrFail();
        $developer = User::query()->where('email', 'dev@example.com')->firstOrFail();
        $organization = Organization::query()
            ->where('name', 'Hayim Research Team')
            ->where('created_by_id', $admin->id)
            ->firstOrFail();

        $project = Project::query()->firstOrCreate(
            ['project_code' => 'PRJ-00001'],
            [
                'organization_id' => $organization->id,
                'name' => 'Hayim E-Commerce Platform',
                'description' => 'Comprehensive user testing and issue tracking for the Hayim web and mobile store.',
                'url' => 'https://example.com',
                'created_by_id' => $admin->id,
            ],
        );

        foreach ([
            [$admin, 'ADMIN'],
            [$tester, 'TESTER'],
            [$developer, 'DEVELOPER'],
        ] as [$user, $role]) {
            ProjectMember::query()->firstOrCreate(
                ['project_id' => $project->id, 'user_id' => $user->id],
                ['role' => $role, 'status' => 'ACTIVE'],
            );
        }

        $pages = [
            [
                'title' => 'Homepage & Navigation',
                'description' => 'Verify hero banner, category navigation links, and search bar responsiveness.',
                'url' => 'https://example.com/',
                'instructions' => 'Click all main category links, test search query input, and check layout on mobile breakpoint.',
                'display_order' => 1,
                'sections' => ['Top Navigation Header', 'Hero Banner Slider'],
            ],
            [
                'title' => 'Registration & Login',
                'description' => 'Test user authentication forms, password strength validation, and social login buttons.',
                'url' => 'https://example.com/register',
                'instructions' => 'Attempt registration with invalid email formats and verify clear validation error messages.',
                'display_order' => 2,
                'sections' => ['Registration Form Fields', 'OAuth Social Auth Buttons'],
            ],
            [
                'title' => 'Product Catalog & Filters',
                'description' => 'Verify price filter sliders, category checkboxes, and sorting dropdowns.',
                'url' => 'https://example.com/products',
                'instructions' => 'Apply multiple filters simultaneously and verify correct result counts.',
                'display_order' => 3,
                'sections' => [],
            ],
            [
                'title' => 'Shopping Cart & Checkout',
                'description' => 'Test cart item count updates, coupon code input, and checkout form.',
                'url' => 'https://example.com/checkout',
                'instructions' => 'Add product to cart, apply sample coupon code, and proceed to payment selection.',
                'display_order' => 4,
                'sections' => [],
            ],
        ];

        $seededPages = [];
        foreach ($pages as $pageData) {
            $sectionTitles = $pageData['sections'];
            unset($pageData['sections']);
            $page = Page::query()->firstOrCreate(
                ['project_id' => $project->id, 'title' => $pageData['title']],
                $pageData,
            );
            $seededPages[] = $page;

            foreach ($sectionTitles as $index => $sectionTitle) {
                Section::query()->firstOrCreate(
                    ['page_id' => $page->id, 'title' => $sectionTitle],
                    ['display_order' => $index + 1],
                );
            }
        }

        $path = TestPath::query()->firstOrCreate(
            ['project_id' => $project->id, 'name' => 'Full Storefront Walkthrough'],
        );
        $syncPayload = [];
        foreach ($seededPages as $order => $seededPage) {
            $syncPayload[$seededPage->id] = ['display_order' => $order + 1];
        }
        $path->pages()->syncWithoutDetaching($syncPayload);

        ActivityLog::query()->firstOrCreate(
            [
                'project_id' => $project->id,
                'user_id' => $admin->id,
                'message' => 'Demo testing environment initialized with sample pages and issues.',
            ],
        );
    }
}
