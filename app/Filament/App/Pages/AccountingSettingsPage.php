<?php

namespace App\Filament\App\Pages;

use App\Domain\Accounting\Services\AccountingSettings;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;
use UnitEnum;

/** Accountant verification and credit ageing thresholds. */
class AccountingSettingsPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.billing-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Accounting settings';

    protected static ?string $title = 'Accounting settings';

    protected static ?string $slug = 'settings/accounting';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('settings.manage') && app(ModuleAccess::class)->enabled(Module::Accounting);
    }

    public function mount(): void
    {
        $s = app(AccountingSettings::class)->all();
        [$a, $b, $c] = array_pad($s['ageing_buckets'], 3, null);
        $this->form->fill(['require_verification' => $s['require_verification'], 'b1' => $a, 'b2' => $b, 'b3' => $c]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Accountant verification')->schema([
                Toggle::make('require_verification')->label('Financial entries need a second person\'s approval before posting')
                    ->helperText(__('Invoices, receipts, supplier bills and payments, ticket charges, journal and cash/bank vouchers wait in Accounting → Verification. Nobody can approve their own entry. Recommended: on.')),
            ]),
            Section::make('Credit ageing')->description(__('Days overdue at which each ageing column ends. Default 7 / 15 / 30 gives: Not due · 1–7 · 8–15 · 16–30 · Above 30.'))
                ->columns(3)->schema([
                    TextInput::make('b1')->label('First column ends at')->integer()->minValue(1)->required()->suffix('days'),
                    TextInput::make('b2')->label('Second column ends at')->integer()->minValue(2)->required()->suffix('days'),
                    TextInput::make('b3')->label('Third column ends at')->integer()->minValue(3)->required()->suffix('days'),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $s = $this->form->getState();
        try {
            app(AccountingSettings::class)->update([
                'require_verification' => (bool) $s['require_verification'],
                'ageing_buckets' => [$s['b1'], $s['b2'], $s['b3']],
            ]);
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title(__('Not saved'))->body(__($e->getMessage()))->send();

            return;
        }
        Notification::make()->success()->title(__('Settings saved'))->send();
    }
}
