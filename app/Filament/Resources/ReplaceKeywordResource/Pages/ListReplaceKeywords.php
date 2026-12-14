<?php

namespace App\Filament\Resources\ReplaceKeywordResource\Pages;

use App\Filament\Imports\ReplaceKeywordImporter;
use App\Filament\Resources\ReplaceKeywordResource;
use Filament\Actions\CreateAction;
use Filament\Actions\ImportAction;
use Filament\Resources\Pages\ListRecords;

class ListReplaceKeywords extends ListRecords
{
    protected static string $resource = ReplaceKeywordResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ImportAction::make()->importer(ReplaceKeywordImporter::class)
                ->authorize(fn (): bool => ReplaceKeywordResource::canCreate()),
            CreateAction::make()->authorize(fn (): bool => ReplaceKeywordResource::canCreate()),
        ];
    }
}
