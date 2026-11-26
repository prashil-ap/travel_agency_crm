<?php

namespace App\Filament\App\Pages;

use App\Domain\Accounting\AccountKeys;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountMapping;
use App\Domain\Audit\AuditLogger;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/** Which account each kind of automatic posting uses. */
class AccountMappingsPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.billing-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 31;

    protected static ?string $navigationLabel = 'Account mappings';

    protected static ?string $title = 'Account mappings';

    protected static ?string $slug = 'accounting/mappings';

    public ?array $data = [];

    public static function canAccess(): bool
    {
        return app(ModuleAccess::class)->enabled(Module::Accounting) && (bool) auth()->user()?->can('accounting.chart');
    }

    public function mount(): void
    {
        $current = AccountMapping::pluck('account_id', 'key')->all();
        $this->form->fill(['map' => collect(array_keys(AccountKeys::DEFAULTS))->mapWithKeys(fn ($k) => [str_replace('.', '__', $k) => $current[$k] ?? null])->all()]);
    }

    public function form(Schema $schema): Schema
    {
        $options = Account::where('is_group', false)->where('is_active', true)->orderBy('code')->get()->mapWithKeys(fn ($a) => [$a->id => $a->label()])->all();
        $groups = [];
        foreach (array_keys(AccountKeys::DEFAULTS) as $key) {
            $group = str_contains($key, '.') ? ucfirst(strtok($key, '.')) : 'Balance sheet';
            $groups[$group][] = Select::make('map.'.str_replace('.', '__', $key))->label(AccountKeys::label($key))->options($options)->searchable()->required();
        }

        return $schema->statePath('data')->components(
            collect($groups)->map(fn ($fields, $title) => Section::make($title)->columns(3)->schema($fields))->values()->all(),
        );
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $state = $this->form->getState()['map'] ?? [];
        $changed = [];

        DB::transaction(function () use ($state, &$changed) {
            foreach ($state as $field => $accountId) {
                $key = str_replace('__', '.', $field);
                if (! array_key_exists($key, AccountKeys::DEFAULTS) || ! Account::where('is_group', false)->whereKey($accountId)->exists()) {
                    continue;
                }
                $mapping = AccountMapping::firstOrNew(['key' => $key]);
                if ((int) $mapping->account_id !== (int) $accountId) {
                    $changed[$key] = [$mapping->account_id, (int) $accountId];
                    $mapping->account_id = $accountId;
                    $mapping->save();
                }
            }
        });

        if ($changed) {
            app(AuditLogger::class)->log('accounting.mappings_changed', null, array_map(fn ($c) => $c[0], $changed), array_map(fn ($c) => $c[1], $changed));
        }
        Notification::make()->success()->title(__('Mappings saved'))->body(__('New postings use these accounts; existing entries are unchanged.'))->send();
    }
}
