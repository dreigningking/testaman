<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\IssueController;
use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrganizationMemberController;
use App\Http\Controllers\OrganizationSubscriptionController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectMemberController;
use App\Http\Controllers\SectionController;
use App\Http\Controllers\TestPathController;
use App\Http\Controllers\TestProfileController;
use App\Http\Controllers\TestSessionController;
use App\Http\Controllers\TestSubmissionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('dashboard');
    }

    return redirect()->route('login');
});

Route::get('/organization-invitations/{token}', [OrganizationMemberController::class, 'showInvitation'])
    ->name('organization-invitations.show');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/organization-invitations/{token}/accept', [OrganizationMemberController::class, 'acceptInvitation'])
        ->name('organization-invitations.accept');
    Route::post('/organization-invitations/{token}/decline', [OrganizationMemberController::class, 'declineInvitation'])
        ->name('organization-invitations.decline');
});

Route::get('/project-invitations/{token}', [InvitationController::class, 'show'])
    ->name('project-invitations.show');

Route::post('/paystack/webhook', PaymentWebhookController::class)
    ->defaults('provider', 'paystack')
    ->name('paystack.webhook');
Route::post('/flutterwave/webhook', PaymentWebhookController::class)
    ->defaults('provider', 'flutterwave')
    ->name('flutterwave.webhook');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/project-invitations/{token}/accept', [InvitationController::class, 'accept'])
        ->name('project-invitations.accept');
    Route::post('/project-invitations/{token}/decline', [InvitationController::class, 'decline'])
        ->name('project-invitations.decline');
});

Route::middleware(['auth', 'verified', 'organization.subscription.active'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Organizations
    Route::get('/organizations', [OrganizationController::class, 'index'])->name('organizations.index');
    Route::post('/organizations', [OrganizationController::class, 'store'])->name('organizations.store');
    Route::put('/organizations/{organization}', [OrganizationController::class, 'update'])->name('organizations.update');
    Route::delete('/organizations/{organization}', [OrganizationController::class, 'destroy'])->name('organizations.destroy');
    Route::get('/organizations/{organization}/subscription', [OrganizationSubscriptionController::class, 'show'])
        ->name('organizations.subscription.show');
    Route::patch('/organizations/{organization}/billing-country', [OrganizationSubscriptionController::class, 'updateBillingCountry'])
        ->name('organizations.subscription.country');
    Route::post('/organizations/{organization}/subscription/checkout/{plan}', [OrganizationSubscriptionController::class, 'checkout'])
        ->name('organizations.subscription.checkout');
    Route::post('/organizations/{organization}/subscription/cancel-auto-renewal', [OrganizationSubscriptionController::class, 'cancelAutoRenewal'])
        ->name('organizations.subscription.cancel');
    Route::post('/organizations/{organization}/subscription/resume-auto-renewal', [OrganizationSubscriptionController::class, 'resumeAutoRenewal'])
        ->name('organizations.subscription.resume');
    Route::get('/organizations/{organization}/members', [OrganizationMemberController::class, 'index'])
        ->name('organizations.members.index');
    Route::post('/organizations/{organization}/members/invite', [OrganizationMemberController::class, 'invite'])
        ->name('organizations.members.invite');
    Route::patch('/organizations/{organization}/members/{member}/role', [OrganizationMemberController::class, 'updateRole'])
        ->name('organizations.members.role');
    Route::delete('/organizations/{organization}/members/{member}', [OrganizationMemberController::class, 'destroy'])
        ->name('organizations.members.destroy');
    Route::delete('/organizations/{organization}/invitations/{invitation}', [OrganizationMemberController::class, 'destroyInvitation'])
        ->name('organizations.invitations.destroy');
    // Profile Routes
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Marketplace (Crowdsourcing)
    Route::get('/marketplace', [MarketplaceController::class, 'index'])->name('marketplace.index');
    Route::post('/marketplace/projects/{project}/apply', [MarketplaceController::class, 'apply'])->name('marketplace.apply');
    Route::post('/marketplace/applications/{application}/withdraw', [MarketplaceController::class, 'withdraw'])->name('marketplace.withdraw');

    // Projects
    Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
    Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::put('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
    Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');

    // Members & Invitations
    Route::get('/projects/{project}/members', [ProjectMemberController::class, 'index'])->name('projects.members.index');
    Route::post('/projects/{project}/members/invite', [ProjectMemberController::class, 'invite'])->name('projects.members.invite');
    Route::patch('/projects/{project}/members/{member}/role', [ProjectMemberController::class, 'updateRole'])->name('projects.members.role');
    Route::delete('/projects/{project}/members/{member}', [ProjectMemberController::class, 'destroy'])->name('projects.members.destroy');
    Route::delete('/projects/{project}/invitations/{invitation}', [ProjectMemberController::class, 'destroyInvitation'])->name('projects.invitations.destroy');
    Route::post('/projects/{project}/applications/{application}/approve', [ProjectMemberController::class, 'approveApplication'])->name('projects.applications.approve');
    Route::post('/projects/{project}/applications/{application}/reject', [ProjectMemberController::class, 'rejectApplication'])->name('projects.applications.reject');

    // Pages & Sections
    Route::get('/projects/{project}/paths', [TestPathController::class, 'index'])->name('projects.paths.index');
    Route::post('/projects/{project}/paths', [TestPathController::class, 'store'])->name('projects.paths.store');
    Route::scopeBindings()->group(function () {
        Route::get('/projects/{project}/paths/{path}', [TestPathController::class, 'show'])->name('projects.paths.show');
        Route::put('/projects/{project}/paths/{path}', [TestPathController::class, 'update'])->name('projects.paths.update');
        Route::delete('/projects/{project}/paths/{path}', [TestPathController::class, 'destroy'])->name('projects.paths.destroy');
        Route::post('/projects/{project}/paths/{path}/pages', [TestPathController::class, 'attachPage'])->name('projects.paths.pages.attach');
        Route::put('/projects/{project}/paths/{path}/pages/reorder', [TestPathController::class, 'reorderPages'])->name('projects.paths.pages.reorder');
        Route::delete('/projects/{project}/paths/{path}/pages/{page}', [TestPathController::class, 'detachPage'])->name('projects.paths.pages.detach');
        Route::get('/projects/{project}/paths/{path}/workspace', [TestPathController::class, 'workspace'])->name('projects.paths.workspace');
        Route::post('/projects/{project}/paths/{path}/submissions', [TestSubmissionController::class, 'storeFromPath'])->name('projects.paths.submissions.store');
    });

    Route::get('/projects/{project}/pages', [PageController::class, 'index'])->name('projects.pages.index');
    Route::post('/projects/{project}/pages', [PageController::class, 'store'])->name('projects.pages.store');
    Route::put('/projects/{project}/pages/{page}', [PageController::class, 'update'])->name('projects.pages.update');
    Route::post('/projects/{project}/pages/{page}/duplicate', [PageController::class, 'duplicate'])->name('projects.pages.duplicate');
    Route::post('/projects/{project}/pages/discover', [PageController::class, 'discover'])
        ->middleware('throttle:30,1')
        ->name('projects.pages.discover');
    Route::post('/projects/{project}/pages/bulk-import', [PageController::class, 'bulkImport'])->name('projects.pages.bulk-import');
    Route::post('/projects/{project}/pages/reorder', [PageController::class, 'reorder'])->name('projects.pages.reorder');
    Route::delete('/projects/{project}/pages/{page}', [PageController::class, 'destroy'])->name('projects.pages.destroy');

    Route::post('/pages/{page}/sections', [SectionController::class, 'store'])->name('sections.store');
    Route::post('/pages/{page}/sections/bulk', [SectionController::class, 'bulkStore'])->name('sections.bulk-store');
    Route::put('/sections/{section}', [SectionController::class, 'update'])->name('sections.update');
    Route::post('/sections/{section}/duplicate', [SectionController::class, 'duplicate'])->name('sections.duplicate');
    Route::delete('/sections/{section}', [SectionController::class, 'destroy'])->name('sections.destroy');

    // Test Profiles
    Route::get('/projects/{project}/test-profiles', [TestProfileController::class, 'projectIndex'])->name('projects.test-profiles.index');
    Route::post('/projects/{project}/test-profiles', [TestProfileController::class, 'storeForProject'])->name('projects.test-profiles.store');
    Route::put('/projects/{project}/test-profiles/{profile}', [TestProfileController::class, 'updateForProject'])->name('projects.test-profiles.update');
    Route::delete('/projects/{project}/test-profiles/{profile}', [TestProfileController::class, 'destroyForProject'])->name('projects.test-profiles.destroy');
    Route::get('/test-profiles', [TestProfileController::class, 'index'])->name('test-profiles.index');
    Route::post('/test-profiles', [TestProfileController::class, 'store'])->name('test-profiles.store');
    Route::put('/test-profiles/{profile}', [TestProfileController::class, 'update'])->name('test-profiles.update');
    Route::delete('/test-profiles/{profile}', [TestProfileController::class, 'destroy'])->name('test-profiles.destroy');

    // Test Sessions & Submissions
    Route::post('/projects/{project}/submissions/upload-chunk', [TestSubmissionController::class, 'uploadChunk'])->name('projects.submissions.upload-chunk');
    Route::post('/projects/{project}/test-sessions/start', [TestSessionController::class, 'start'])->name('test-sessions.start');
    Route::get('/test-sessions/{session}/runner', [TestSessionController::class, 'runner'])->name('test-sessions.runner');
    Route::post('/test-sessions/{session}/navigate', [TestSessionController::class, 'navigate'])->name('test-sessions.navigate');
    Route::post('/test-sessions/{session}/complete', [TestSessionController::class, 'complete'])->name('test-sessions.complete');
    Route::post('/test-sessions/{session}/abandon', [TestSessionController::class, 'abandon'])->name('test-sessions.abandon');
    Route::post('/test-sessions/{session}/submissions', [TestSubmissionController::class, 'store'])->name('test-submissions.store');
    Route::get('/projects/{project}/submissions', [TestSubmissionController::class, 'index'])->name('projects.submissions.index');
    Route::post('/submissions/{submission}/review', [TestSubmissionController::class, 'markReviewed'])->name('test-submissions.review');
    Route::post('/submissions/{submission}/comments', [TestSubmissionController::class, 'storeComment'])->name('test-submissions.comments.store');
    Route::delete('/submissions/{submission}', [TestSubmissionController::class, 'destroy'])->name('test-submissions.destroy');
    Route::get('/submission-attachments/{attachment}', [TestSubmissionController::class, 'showAttachment'])->name('test-submissions.attachments.show');

    // Issues Management
    Route::get('/projects/{project}/issues', [IssueController::class, 'index'])->name('projects.issues.index');
    Route::post('/issues', [IssueController::class, 'store'])->name('issues.store');
    Route::get('/issues/{issue}', [IssueController::class, 'show'])->name('issues.show');
    Route::post('/issues/{issue}/assign', [IssueController::class, 'assign'])->name('issues.assign');
    Route::post('/issues/{issue}/status', [IssueController::class, 'updateStatus'])->name('issues.status');
    Route::post('/issues/{issue}/reopen', [IssueController::class, 'reopen'])->name('issues.reopen');
    Route::get('/issue-attachments/{attachment}', [IssueController::class, 'showAttachment'])->name('issues.attachments.show');

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
});

require __DIR__.'/auth.php';
