<?php

namespace App\Filament\Resources;

use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

abstract class TradingPartnerResource extends Resource
{
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('名稱')->required()->maxLength(255),
            Toggle::make('is_active')->label('啟用')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('名稱')->searchable()->sortable()->wrap(),
                TextColumn::make('is_active')->label('狀態')->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? '啟用' : '停用')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('狀態')->trueLabel('啟用')->falseLabel('停用'),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()])
            ->defaultSort('name');
    }
}
