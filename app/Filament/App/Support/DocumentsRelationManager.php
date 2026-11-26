<?php

namespace App\Filament\App\Support;

use App\Domain\Shared\Attachments\Attachment;
use App\Domain\Shared\Attachments\AttachmentService;
use App\Domain\Tenancy\Support\TenantStorage;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Reusable private-documents tab for any record with an attachments() morph relation.
 * Uploads land in the tenant's private folder; downloads use short-lived signed links that are
 * re-authorised by AttachmentDownloadController.
 */
class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'attachments';

    protected static ?string $title = 'Documents';

    public const CATEGORIES = [
        'passport' => 'Passport', 'visa' => 'Visa', 'id' => 'ID / residence card', 'ticket' => 'Ticket',
        'contract' => 'Contract', 'registration' => 'Company registration', 'receipt' => 'Receipt', 'other' => 'Other',
    ];

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('view', $ownerRecord);
    }

    protected function canCreate(): bool
    {
        return Gate::allows('update', $this->getOwnerRecord());
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('category')->options(self::CATEGORIES)->required(),
            FileUpload::make('file')->required()
                ->disk(config('filesystems.tenant_disk', 'local'))
                ->directory(fn () => app(TenantStorage::class)->path('uploads'))
                ->visibility('private')
                ->acceptedFileTypes(AttachmentService::ALLOWED_MIMES)
                ->maxSize(AttachmentService::MAX_KB)
                ->storeFileNamesIn('original_name'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('uploader'))
            ->columns([
                TextColumn::make('original_name')->label('File')->searchable(),
                TextColumn::make('category')->badge()->formatStateUsing(fn ($state) => self::CATEGORIES[$state] ?? $state),
                TextColumn::make('size')->formatStateUsing(fn ($state) => number_format($state / 1024, 0).' KB'),
                TextColumn::make('uploader.name')->label('Uploaded by')->placeholder('-'),
                TextColumn::make('created_at')->dateTime(),
            ])
            ->headerActions([
                Action::make('upload')->label('Upload document')->icon('heroicon-o-arrow-up-tray')
                    ->visible(fn () => $this->canCreate())
                    ->schema(fn (Schema $schema) => $this->form($schema))
                    ->action(function (array $data) {
                        abort_unless($this->canCreate(), 403);
                        try {
                            app(AttachmentService::class)->register($this->getOwnerRecord(), $data['file'], $data['original_name'] ?? basename($data['file']), $data['category']);
                            Notification::make()->success()->title(__('Document uploaded'))->send();
                        } catch (InvalidArgumentException $e) {
                            Notification::make()->danger()->title(__('Upload rejected'))->body(__($e->getMessage()))->send();
                        }
                    }),
            ])
            ->recordActions([
                Action::make('download')->icon('heroicon-o-arrow-down-tray')
                    ->url(fn (Attachment $record) => $record->downloadUrl(), shouldOpenInNewTab: true),
                Action::make('remove')->icon('heroicon-o-trash')->color('danger')
                    ->visible(fn (Attachment $record) => Gate::allows('delete', $record))
                    ->requiresConfirmation()
                    ->action(function (Attachment $record) {
                        abort_unless(Gate::allows('delete', $record), 403);
                        app(AttachmentService::class)->remove($record);
                    }),
            ]);
    }
}
