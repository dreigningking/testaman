<p>Hello,</p>

<p>
    The {{ $subscription->plan->name }} subscription for {{ $organization->name }}
    is scheduled to end on {{ $subscription->current_period_end->toFormattedDateString() }}.
</p>

<p>
    To keep access to the organization’s projects and team, an organization admin or finance manager can renew the subscription.
</p>

<p>
    <a href="{{ route('organizations.subscription.show', $organization->id) }}">Manage the organization subscription</a>
</p>
