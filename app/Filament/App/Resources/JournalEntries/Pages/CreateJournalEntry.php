<?php

namespace App\Filament\App\Resources\JournalEntries\Pages;

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Services\JournalVoucherService;
use App\Filament\App\Resources\JournalEntries\JournalEntryResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;

class CreateJournalEntry extends CreateRecord
{
    protected static string $resource = JournalEntryResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $result = app(JournalVoucherService::class)->postManual($data['entry_date'], $data['narration'], array_values($data['lines'] ?? []));
            if ($result instanceof \App\Domain\Accounting\Models\PostingRequest) {
                Notification::make()->success()->title(__('Sent for verification'))
                    ->body(__('The voucher posts once another accountant approves it.'))->send();
                $this->redirect(\App\Filament\App\Resources\Verification\VerificationResource::getUrl());

                throw new Halt;
            }

            return $result;
        } catch (PostingRejected|AuthorizationException $e) {
            Notification::make()->danger()->title(__('Not posted'))->body(__($e->getMessage()))->send();

            throw new Halt;
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Journal voucher posted';
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->record]);
    }
}
