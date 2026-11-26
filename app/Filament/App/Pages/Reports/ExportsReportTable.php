<?php

namespace App\Filament\App\Pages\Reports;

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Reports\ReportExporter;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Shared behaviour for financial report pages: the page builds one table array (reportTable())
 * that is both rendered on screen and exported, so screen and files always agree.
 */
trait ExportsReportTable
{
    public ?array $data = [];

    /** @return array{title:string, subtitle:?string, columns:list<array>, rows:list<array>} */
    abstract public function reportTable(): array;

    public static function canAccess(): bool
    {
        return app(ModuleAccess::class)->enabled(Module::Accounting) && (bool) auth()->user()?->can('accounting.reports');
    }

    /** Re-render with the current filters (form submit). */
    public function run(): void
    {
        $this->form->validate();
    }

    protected function getHeaderActions(): array
    {
        return ReportActions::make(fn () => $this->reportTable());
    }

    /** Helper: a money cell (exact string) or blank for zero when $blankZero. */
    protected static function amount(?string $value, bool $blankZero = false): string
    {
        return $value === null || ($blankZero && (float) $value === 0.0) ? '' : $value;
    }
}
