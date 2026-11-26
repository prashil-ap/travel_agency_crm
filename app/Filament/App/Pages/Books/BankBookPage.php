<?php

namespace App\Filament\App\Pages\Books;

use Filament\Support\Icons\Heroicon;

/** Same as the Cash Book, for bank accounts (one book per bank account). */
class BankBookPage extends CashBookPage
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    protected static ?int $navigationSort = 12;

    protected static ?string $title = 'Bank Book';

    protected static ?string $slug = 'books/bank-book';

    protected static string $subtype = 'bank';
}
