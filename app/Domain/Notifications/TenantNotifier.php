<?php

namespace App\Domain\Notifications;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\DatabaseNotification;
use Filament\Notifications\Notification;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * In-app notifications for an organisation's staff (shown in the panel's bell).
 *
 * Recipients are chosen by permission inside the current tenant. Each notification carries a
 * dedupe key: the same key is delivered to a user at most once per tenant (unique index), so
 * scheduled checks can run repeatedly without spamming. No email / WhatsApp in this scope.
 */
class TenantNotifier
{
    public function __construct(private TenantContext $context) {}

    /**
     * @param  list<string>  $permissions  any of these qualifies a recipient
     * @return int notifications created (duplicates skipped)
     */
    public function toPermission(array $permissions, string $dedupeKey, string $title, string $body, ?string $url = null,
        string $tone = 'info', ?int $exceptUserId = null): int
    {
        $tenant = $this->context->getOrFail();
        $sent = 0;
        foreach ($this->recipients($tenant, $permissions) as $user) {
            if ($user->id === $exceptUserId) {
                continue;
            }
            $sent += $this->toUser($user, $dedupeKey, $title, $body, $url, $tone) ? 1 : 0;
        }

        return $sent;
    }

    public function toUser(User $user, string $dedupeKey, string $title, string $body, ?string $url = null, string $tone = 'info'): bool
    {
        $tenant = $this->context->getOrFail();
        $n = Notification::make()->title($title)->body($body)->status($tone);
        if ($url) {
            $n->actions([Action::make('view')->label('Open')->url($url)->markAsRead()]);
        }

        try {
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(),
                'type' => DatabaseNotification::class,
                'notifiable_type' => $user->getMorphClass(),
                'notifiable_id' => $user->getKey(),
                'tenant_id' => $tenant->id,
                'dedupe_key' => mb_substr($dedupeKey, 0, 150),
                'data' => json_encode($n->getDatabaseMessage()),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return true;
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'notifications_dedupe') || (int) ($e->errorInfo[1] ?? 0) === 1062) {
                return false; // already notified
            }
            throw $e;
        }
    }

    /** Active staff of the tenant holding any of the permissions. @return iterable<User> */
    private function recipients(Tenant $tenant, array $permissions): iterable
    {
        foreach ($tenant->users()->wherePivot('is_active', true)->where('users.is_active', true)->get() as $user) {
            foreach ($permissions as $p) {
                if (Gate::forUser($user)->allows($p)) {
                    yield $user;
                    break;
                }
            }
        }
    }
}
