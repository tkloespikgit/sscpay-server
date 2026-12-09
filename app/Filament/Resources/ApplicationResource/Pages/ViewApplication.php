<?php

namespace App\Filament\Resources\ApplicationResource\Pages;

use App\Filament\Resources\ApplicationResource;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * 应用详情通过 Application 的 encrypted cast 读取并展示当前签名密钥。
 */
class ViewApplication extends ViewRecord
{
    protected static string $resource = ApplicationResource::class;

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.application.sections.api_credentials'))
                ->description(__('admin.application.help.api_key'))
                ->schema([
                    TextEntry::make('app_id')
                        ->label(__('admin.application.fields.app_id'))
                        ->copyable(),
                    TextEntry::make('api_key')
                        ->label(__('admin.application.fields.api_key'))
                        ->copyable()
                        ->formatStateUsing(fn (string $state) => $state),
                ])
                ->columns(2),

            Section::make(__('admin.merchant.sections.basic_info'))->schema([
                TextEntry::make('name')->label(__('admin.application.fields.name')),
                TextEntry::make('website')->label(__('admin.application.fields.website'))->placeholder('—'),
                TextEntry::make('sender_email')->label(__('admin.mail_credentials.fields.sender_email'))->placeholder('—'),
                TextEntry::make('sender_name')->label(__('admin.mail_credentials.fields.sender_name'))->placeholder('—'),
                TextEntry::make('mail_driver')->label(__('admin.mail_credentials.fields.mail_driver'))->placeholder('—'),
                TextEntry::make('created_at')->label(__('admin.application.fields.created_at'))->dateTime(),
                IconEntry::make('is_auto_discount_enabled')
                    ->label(__('admin.application.fields.is_auto_discount_enabled'))
                    ->boolean(),
                IconEntry::make('is_logistics_tracking_enabled')
                    ->label(__('admin.application.fields.is_logistics_tracking_enabled'))
                    ->boolean(),
                IconEntry::make('status')
                    ->color(fn (int $state): string => match ($state) {
                        1 => 'success',
                        0 => 'danger',
                    }),
            ])->columns(2),
        ]);
    }
}
