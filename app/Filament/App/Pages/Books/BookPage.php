<?php

namespace App\Filament\App\Pages\Books;

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use UnitEnum;

/** Shared behaviour for the accounting books: module + permission check, date range filter. */
abstract class BookPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    public ?array $data = [];

    public ?array $report = null;

    public static function canAccess(): bool
    {
        return app(ModuleAccess::class)->enabled(Module::Accounting) && (bool) auth()->user()?->can('accounting.view');
    }

    /** Extra filter fields placed before the date range. */
    protected function filterFields(): array
    {
        return [];
    }

    protected function defaults(): array
    {
        return [];
    }

    abstract protected function build(array $filters): array;

    /** Run on load (false when a required filter, e.g. a customer, must be chosen first). */
    protected function runOnMount(): bool
    {
        return true;
    }

    public function mount(): void
    {
        $this->form->fill(array_merge([
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->toDateString(),
        ], $this->defaults()));

        if ($this->runOnMount()) {
            $this->run();
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Grid::make(5)->schema([
                ...$this->filterFields(),
                DatePicker::make('from')->required(),
                DatePicker::make('to')->required()->afterOrEqual('from'),
            ]),
        ]);
    }

    public function run(): void
    {
        $this->report = $this->build($this->form->getState());
    }
}
