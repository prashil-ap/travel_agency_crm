<?php

namespace App\Filament\App\Pages;

use App\Domain\Audit\AuditLogger;
use App\Domain\Billing\Services\BillingSettings;
use App\Domain\Shared\Numbering\DocumentNumberer;
use App\Domain\Tenancy\TenantContext;
use BackedEnum;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;
use UnitEnum;

/** Organisation billing details (printed on documents) and document numbering. */
class BillingSettingsPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.billing-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Billing & numbering';

    protected static ?string $title = 'Billing & numbering';

    protected static ?string $slug = 'settings/billing';

    /** Sequences shown on the page: key => label. */
    public const SEQUENCES = [
        'invoice' => 'Invoices', 'quotation' => 'Quotations', 'credit_note' => 'Credit notes', 'debit_note' => 'Debit notes',
        'receipt' => 'Receipts', 'booking' => 'Flight bookings', 'customer' => 'Customers', 'supplier' => 'Suppliers',
    ];

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('settings.manage');
    }

    public function mount(): void
    {
        $numbering = [];
        foreach (array_keys(self::SEQUENCES) as $key) {
            $numbering[$key] = app(DocumentNumberer::class)->current($key);
        }
        $this->form->fill(['billing' => app(BillingSettings::class)->all(), 'numbering' => $numbering]);
    }

    public function form(Schema $schema): Schema
    {
        $sequences = [];
        foreach (self::SEQUENCES as $key => $label) {
            $sequences[] = Section::make($label)->compact()->columns(3)->schema([
                TextInput::make("numbering.{$key}.prefix")->label('Prefix')->maxLength(15)->regex('/^[A-Za-z0-9\-\/_]*$/'),
                TextInput::make("numbering.{$key}.padding")->label('Digits')->integer()->minValue(1)->maxValue(10)->required(),
                TextInput::make("numbering.{$key}.next_number")->label('Next number')->integer()->minValue(1)->required()
                    ->helperText(__('Can only be increased.')),
            ]);
        }

        return $schema->statePath('data')->components([
            Section::make('Organisation details on documents')->columns(2)->schema([
                TextInput::make('billing.vat_number')->label('VAT registration no.')->maxLength(30),
                TextInput::make('billing.cr_number')->label('Commercial registration (CR) no.')->maxLength(30),
                Textarea::make('billing.address')->rows(2)->columnSpanFull(),
                TextInput::make('billing.phone')->tel()->maxLength(40),
                TextInput::make('billing.email')->email()->maxLength(255),
            ]),
            Section::make('Defaults')->columns(2)->schema([
                TextInput::make('billing.default_due_days')->label('Invoice due in (days) for cash customers')->integer()->minValue(0)->maxValue(365),
                TextInput::make('billing.quotation_valid_days')->label('Quotations valid for (days)')->integer()->minValue(1)->maxValue(365),
                Textarea::make('billing.invoice_terms')->label('Default terms')->rows(3),
                Textarea::make('billing.invoice_footer')->label('Document footer')->rows(3),
            ]),
            Section::make('Document numbering')->description(__('Example with prefix INV- and 5 digits: INV-00001.'))->schema($sequences),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $state = $this->form->getState();

        app(BillingSettings::class)->update($state['billing'] ?? []);

        try {
            foreach (array_keys(self::SEQUENCES) as $key) {
                $n = $state['numbering'][$key];
                $before = app(DocumentNumberer::class)->current($key);
                $after = app(DocumentNumberer::class)->configure($key, (string) ($n['prefix'] ?? ''), (int) $n['padding'], (int) $n['next_number']);
                if ($before != $after) {
                    app(AuditLogger::class)->log('settings.numbering_changed', app(TenantContext::class)->getOrFail(), $before + ['key' => $key], $after + ['key' => $key]);
                }
            }
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title(__('Numbering not saved'))->body(__($e->getMessage()))->send();

            return;
        }

        Notification::make()->success()->title(__('Settings saved'))->send();
    }
}
