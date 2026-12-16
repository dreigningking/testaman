<?php

namespace App\Console\Commands;

use App\Services\SubscriptionRenewalService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:initiate-automatic-subscription-renewals')]
#[Description('Initiate recurring charges for eligible organization subscriptions')]
class InitiateAutomaticSubscriptionRenewals extends Command
{
    public function handle(SubscriptionRenewalService $renewalService): int
    {
        $initiated = $renewalService->initiateDueRenewals();
        $this->info("Initiated {$initiated} automatic subscription renewal(s).");

        return self::SUCCESS;
    }
}
