<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\Section;
use App\Models\TestPath;
use App\Models\User;
use App\Services\SitePageDiscoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class SitePageDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_testers_are_forbidden_from_viewing_or_importing_project_pages(): void
    {
        [$admin, $tester, $project] = $this->createProjectWithMembers();

        $this->actingAs($admin)
            ->get(route('projects.pages.index', $project))
            ->assertOk();

        $this->actingAs($tester)
            ->get(route('projects.pages.index', $project))
            ->assertForbidden();

        $this->actingAs($tester)
            ->postJson(route('projects.pages.discover', $project), [
                'url' => 'https://example.com',
            ])
            ->assertForbidden();

        $this->actingAs($tester)
            ->post(route('projects.pages.bulk-import', $project), [
                'capture_preference' => 'video',
                'pages' => [['title' => 'Unauthorized', 'url' => 'https://example.com']],
            ])
            ->assertForbidden();
    }

    public function test_ssrf_guard_blocks_private_loopback_and_metadata_ips_outside_local_env(): void
    {
        $service = app(SitePageDiscoveryService::class);

        foreach ([
            'http://127.0.0.1/admin',
            'http://169.254.169.254/latest/meta-data',
            'http://10.0.0.5/internal',
            'http://localhost:8000',
            'https://user:pass@example.com',
        ] as $unsafeUrl) {
            try {
                $service->assertSafeUrl($unsafeUrl, allowLocal: false);
                $this->fail("Expected SSRF guard to reject {$unsafeUrl}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Local dev allowlist allows localhost when allowLocal is true
        $service->assertSafeUrl('http://localhost:8000/app', allowLocal: true);
        $this->addToAssertionCount(1);
    }

    public function test_multi_pool_domain_scan_ignores_previous_results_and_extracts_metadata_and_suggested_sections(): void
    {
        Http::preventStrayRequests();

        $sitemapXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
  <url><loc>https://acme.example/about</loc></url>
  <url><loc>https://acme.example/pricing</loc></url>
  <url><loc>https://acme.example/docs</loc></url>
  <url><loc>https://acme.example/contact</loc></url>
  <url><loc>https://acme.example/blog</loc></url>
  <url><loc>https://acme.example/careers</loc></url>
</urlset>
XML;

        $homeHtml = <<<'HTML'
<!doctype html>
<html>
<head>
  <title>Acme Storefront</title>
  <meta name="description" content="Modern cloud testing platform for QA teams." />
  <meta property="og:image" content="https://acme.example/og-home.png" />
</head>
<body>
  <nav><a href="/about">About</a><a href="/pricing">Pricing</a></nav>
  <main>
    <h1>Welcome to Acme</h1>
    <h2>Hero Banner</h2>
    <p>Quickly onboard your entire QA team with guided testing paths.</p>
    <h2>Customer Testimonials</h2>
    <p>Trusted by leading engineering organizations worldwide.</p>
    <form><input type="search" name="q" /></form>
  </main>
</body>
</html>
HTML;

        Http::fake([
            'https://acme.example/robots.txt' => Http::response("User-agent: *\nSitemap: https://acme.example/sitemap.xml\n", 200),
            'https://acme.example/sitemap.xml' => Http::response($sitemapXml, 200, ['Content-Type' => 'application/xml']),
            'https://acme.example/' => Http::response($homeHtml, 200, ['Content-Type' => 'text/html']),
            'https://acme.example/about' => Http::response('<html><head><title>About Acme</title></head><body><main><h2>Our Story</h2></main></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://acme.example/pricing' => Http::response('<html><head><title>Pricing</title></head><body><main><h2>Starter Plan</h2><h2>Enterprise</h2></main></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://acme.example/docs' => Http::response('<html><head><title>Docs</title></head><body><main><h2>Quick Start</h2></main></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://acme.example/contact' => Http::response('<html><head><title>Contact</title></head><body><main><h2>Support Form</h2></main></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://acme.example/blog' => Http::response('<html><head><title>Blog</title></head><body><main><h2>Latest Posts</h2></main></body></html>', 200, ['Content-Type' => 'text/html']),
            'https://acme.example/careers' => Http::response('<html><head><title>Careers</title></head><body><main><h2>Open Roles</h2></main></body></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        [$admin, , $project] = $this->createProjectWithMembers();
        Page::create([
            'project_id' => $project->id,
            'title' => 'Existing Pricing',
            'url' => 'https://acme.example/pricing',
        ]);

        // Pool 1: request batch of 5 pages out of 7 total URLs
        $pool1 = $this->actingAs($admin)->postJson(route('projects.pages.discover', $project), [
            'mode' => 'crawl',
            'url' => 'https://acme.example',
            'batch_size' => 5,
            'max_pages' => 100,
        ]);

        $pool1->assertOk();
        $crawlId = $pool1->json('crawl_id');
        $pool1Pages = $pool1->json('pages');
        $this->assertNotEmpty($crawlId);
        $this->assertCount(5, $pool1Pages);
        $this->assertTrue($pool1->json('has_more'));
        $this->assertSame(2, $pool1->json('remaining_queued'));

        // Verify metadata & suggested sections on Homepage
        $home = collect($pool1Pages)->firstWhere('url', 'https://acme.example/');
        $this->assertNotNull($home);
        $this->assertSame('Acme Storefront', $home['title']);
        $this->assertSame('Modern cloud testing platform for QA teams.', $home['description']);
        $this->assertSame('https://acme.example/og-home.png', $home['image']);
        $this->assertCount(2, $home['suggested_sections']);
        $this->assertSame('Hero Banner', $home['suggested_sections'][0]['title']);

        // Verify already_imported flag on /pricing
        $pricing = collect($pool1Pages)->firstWhere('url', 'https://acme.example/pricing');
        $this->assertNotNull($pricing);
        $this->assertTrue($pricing['already_imported']);

        // Pool 2: continue scan -> ignores pool 1 results and pulls the remaining 2 pages only
        $pool2 = $this->actingAs($admin)->postJson(route('projects.pages.discover', $project), [
            'mode' => 'crawl',
            'crawl_id' => $crawlId,
            'batch_size' => 5,
        ]);

        $pool2->assertOk();
        $pool2Pages = $pool2->json('pages');
        $this->assertCount(2, $pool2Pages);
        $this->assertFalse($pool2->json('has_more'));
        $this->assertSame(7, $pool2->json('total_scanned'));

        $pool1Urls = array_column($pool1Pages, 'url');
        $pool2Urls = array_column($pool2Pages, 'url');
        $this->assertSame([], array_values(array_intersect($pool1Urls, $pool2Urls)));
    }

    public function test_bulk_import_saves_suggested_sections_lazily_and_bulk_sections_and_multi_path_attach_work(): void
    {
        [$admin, , $project] = $this->createProjectWithMembers();

        $this->actingAs($admin)->post(route('projects.pages.bulk-import', $project), [
            'capture_preference' => 'video',
            'pages' => [
                [
                    'title' => 'Landing Page',
                    'url' => 'https://acme.example/',
                    'description' => 'Main landing page',
                    'suggested_sections' => [
                        ['title' => 'Hero Banner', 'description' => 'Top CTA'],
                        ['title' => 'FAQ Accordion', 'description' => 'Common questions'],
                    ],
                ],
                [
                    'title' => 'Dashboard',
                    'url' => 'https://acme.example/dashboard',
                    'suggested_sections' => [],
                ],
            ],
        ])->assertRedirect();

        $landing = Page::where('project_id', $project->id)->where('title', 'Landing Page')->firstOrFail();
        $dashboard = Page::where('project_id', $project->id)->where('title', 'Dashboard')->firstOrFail();

        // Sections are NOT auto-created initially — stored only in suggested_sections
        $this->assertDatabaseCount('sections', 0);
        $this->assertCount(2, $landing->suggested_sections);

        // PM chooses suggested sections later via bulk store
        $this->actingAs($admin)->post(route('sections.bulk-store', $landing->id), [
            'sections' => [
                ['title' => 'Hero Banner', 'description' => 'Top CTA'],
                ['title' => 'FAQ Accordion', 'description' => 'Common questions'],
            ],
        ])->assertRedirect();

        $this->assertSame(2, Section::where('page_id', $landing->id)->count());

        // Attach multiple pages at once to Path 1, and reuse Landing Page in Path 2
        $path1 = TestPath::create(['project_id' => $project->id, 'name' => 'Onboarding']);
        $path2 = TestPath::create(['project_id' => $project->id, 'name' => 'Marketing Audit']);

        $this->actingAs($admin)->post(route('projects.paths.pages.attach', [$project, $path1]), [
            'page_ids' => [$landing->id, $dashboard->id],
        ])->assertRedirect();

        $this->actingAs($admin)->post(route('projects.paths.pages.attach', [$project, $path2]), [
            'page_ids' => [$landing->id],
        ])->assertRedirect();

        $this->assertSame([$landing->id, $dashboard->id], $path1->pages()->pluck('pages.id')->all());
        $this->assertSame([$landing->id], $path2->pages()->pluck('pages.id')->all());
    }

    /**
     * @return array{0: User, 1: User, 2: Project}
     */
    private function createProjectWithMembers(): array
    {
        $admin = User::factory()->create();
        $tester = User::factory()->create();

        $project = Project::create([
            'project_code' => 'PRJ-'.strtoupper(str()->random(8)),
            'name' => 'Discovery Test Project',
            'url' => 'https://acme.example',
            'created_by_id' => $admin->id,
        ]);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $admin->id, 'role' => 'ADMIN']);
        ProjectMember::create(['project_id' => $project->id, 'user_id' => $tester->id, 'role' => 'TESTER']);

        return [$admin, $tester, $project];
    }
}
