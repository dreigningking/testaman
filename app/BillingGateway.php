<?php

namespace App;

use App\Models\Organization;
use App\Models\OrganizationSubscription;

interface BillingGateway
{
    public function createCheckoutSession(
        Organization $organization,
        OrganizationSubscription $subscription,
        string $billingEmail,
    ): string;

    public function chargeRenewal(OrganizationSubscription $subscription): ?string;

    public function supportsAutomaticRenewalCurrency(string $currencyCode): bool;

    public function setAutoRenew(OrganizationSubscription $subscription, bool $autoRenew): void;

    /**
     * @return array<string, mixed>
     */
    public function verifyWebhook(string $payload, ?string $signatureHeader): array;

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>|null
     */
    public function normalizeWebhook(array $event): ?array;
}
