<?php

namespace App\Filament\App\Resources\FiscalYears\RelationManagers;

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\AccountingPeriod;
use App\Domain\Accounting\Services\PeriodService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;

class PeriodsRelationManager extends RelationManager
{
    protected static string $relationship = 'periods';

    protected static ?string $title = 'Periods';

    public function isReadOnly(): bool
    {
        return false;
    }

    private function run(callable $fn, string $ok): void
    {
        try {
            $fn();
            Notification::make()->success()->title($ok)->send();
        } catch (PostingRejected|AuthorizationException $e) {
            Notification::make()->danger()->title(__('Not changed'))->body(__($e->getMessage()))->send();
        }
    }

    public function table(Table $table): Table
    {
        $can = fn () => auth()->user()->can('accounting.periods');

        return $table
            ->defaultSort('start_date')
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->weight('bold'),
                TextColumn::make('start_date')->date(),
                TextColumn::make('end_date')->date(),
                TextColumn::make('status')->badge()
                    ->color(fn (string $state) => match ($state) { 'open' => 'success', 'locked' => 'warning', default => 'gray' }),
                TextColumn::make('locked_at')->dateTime()->placeholder('-'),
            ])
            ->recordActions([
                Action::make('lock')->icon('heroicon-o-lock-closed')->color('warning')
                    ->visible(fn (AccountingPeriod $record) => $can() && $record->status === 'open')
                    ->requiresConfirmation()->modalDescription(__('No entries can be posted to this period while it is locked.'))
                    ->action(fn (AccountingPeriod $record) => $this->run(fn () => app(PeriodService::class)->lock($record), 'Period locked')),
                Action::make('unlock')->label('Reopen')->icon('heroicon-o-lock-open')
                    ->visible(fn (AccountingPeriod $record) => $can() && $record->status === 'locked')
                    ->schema([Textarea::make('reason')->required()->maxLength(255)])
                    ->action(fn (AccountingPeriod $record, array $data) => $this->run(fn () => app(PeriodService::class)->unlock($record, $data['reason']), 'Period reopened')),
            ]);
    }
}
