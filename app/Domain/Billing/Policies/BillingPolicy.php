<?php

namespace App\Domain\Billing\Policies;

use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\SalesDocument;
use App\Models\User;

/** Quotations, invoices, credit notes and debit notes (invoices.* permissions). */
class BillingPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('invoices.view');
    }

    public function view(User $user, SalesDocument $doc): bool
    {
        return $user->can('invoices.view');
    }

    public function create(User $user): bool
    {
        return $user->can('invoices.create') || $user->can('invoices.credit_notes');
    }

    public function update(User $user, SalesDocument $doc): bool
    {
        return $doc->isDraft() && $user->can($doc->type === DocumentType::CreditNote ? 'invoices.credit_notes' : 'invoices.update');
    }

    public function delete(User $user, SalesDocument $doc): bool
    {
        return $doc->isDraft() && $user->can('invoices.delete');
    }

    public function forceDelete(User $user, SalesDocument $doc): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
