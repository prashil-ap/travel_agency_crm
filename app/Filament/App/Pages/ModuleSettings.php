<?php

namespace App\Filament\App\Pages;

use App\Domain\Modules\Exceptions\ModuleChangeNotAllowed;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Tenancy\TenantContext;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Level 2: organisation admins switch entitled optional modules on/off. */
class ModuleSettings extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.module-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|UnitEnum|null $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Modules';

    protected static ?string $title = 'Modules';

    protected static ?string $slug = 'settings/modules';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('settings.modules');
    }

    /** @return list<array<string, mixed>> */
    public function getRows(): array
    {
        return app(ModuleAccess::class)->overview();
    }

    public function enableModule(string $key): void
    {
        $this->change($key, true);
    }

    public function disableModule(string $key): void
    {
        $this->change($key, false);
    }

    private function change(string $key, bool $on): void
    {
        abort_unless(static::canAccess(), 403); // re-check on every Livewire call

        $module = Module::tryFrom($key) ?? abort(404);
        $tenant = app(TenantContext::class)->getOrFail();

        try {
            $on ? app(ModuleAccess::class)->enable($tenant, $module) : app(ModuleAccess::class)->disable($tenant, $module);
            Notification::make()->success()
                ->title($module->label().($on ? ' enabled' : ' disabled'))
                ->body($on ? null : 'Existing records are kept and will be available again if you re-enable it.')
                ->send();
        } catch (ModuleChangeNotAllowed $e) {
            Notification::make()->danger()->title(__('Cannot change module'))->body(__($e->getMessage()))->send();
        }
    }
}
