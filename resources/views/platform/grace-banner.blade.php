<div role="alert" style="margin-bottom:1rem;padding:.75rem 1rem;border-radius:.5rem;background:#fef3c7;color:#92400e;border:1px solid #fcd34d;">
    Your subscription ended on {{ $subscription->ends_at?->toFormattedDateString() }}.
    Access continues until {{ $subscription->grace_ends_at?->toFormattedDateString() }}. Please renew to avoid interruption.
</div>
