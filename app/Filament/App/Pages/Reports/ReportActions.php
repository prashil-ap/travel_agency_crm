<?php

namespace App\Filament\App\Pages\Reports;

use App\Domain\Reports\ReportExporter;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;

/** Print + Export (CSV / XLSX / PDF) header actions for any page that can build a report table. */
final class ReportActions
{
    /** @param Closure(): array $table */
    public static function make(Closure $table, string $permission = 'accounting.export'): array
    {
        return [
            Action::make('print')->label('Print')->icon('heroicon-o-printer')->color('gray')->alpineClickHandler('window.print()'),
            ActionGroup::make(collect(ReportExporter::FORMATS)->map(fn ($label, $format) => Action::make("export_{$format}")->label($label)
                ->action(function () use ($table, $format, $permission) {
                    try {
                        return app(ReportExporter::class)->download($table(), $format, $permission);
                    } catch (AuthorizationException $e) {
                        Notification::make()->danger()->title(__('Export not allowed'))->body(__($e->getMessage()))->send();
                    }
                }))->values()->all())
                ->label('Export')->icon('heroicon-o-arrow-down-tray')->button()->color('gray')
                ->visible(fn () => (bool) auth()->user()?->can($permission)),
        ];
    }
}
