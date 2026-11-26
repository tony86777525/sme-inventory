<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\ManageUsers;
use App\Models\Role;
use App\Models\User;
use App\Rules\AccountPassword;
use App\Services\ManageUserAccount;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $modelLabel = '使用者帳號';

    protected static ?string $pluralModelLabel = '使用者帳號';

    protected static string|UnitEnum|null $navigationGroup = '設定';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-circle';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('姓名')->required()->maxLength(255),
            TextInput::make('email')->label('電子郵件')->email()->required()->maxLength(255)->unique(ignoreRecord: true),
            TextInput::make('password')->label('密碼')->password()->autocomplete('new-password')
                ->required(fn (string $operation): bool => $operation === 'create')
                ->minLength(AccountPassword::MIN_LENGTH)->maxLength(72)
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->helperText(fn (string $operation): ?string => $operation === 'edit' ? '留空可保留現有密碼。' : null),
            Select::make('role_ids')->label('角色')->multiple()
                ->options(fn (): array => Role::query()->orderBy('id')->pluck('name', 'id')->all())
                ->required(),
            Toggle::make('is_active')->label('啟用')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('姓名')->searchable()->sortable(),
                TextColumn::make('email')->label('電子郵件')->searchable()->wrap(),
                TextColumn::make('roles.name')->label('角色')->badge(),
                TextColumn::make('is_active')->label('狀態')->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? '啟用' : '停用')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('狀態')->trueLabel('啟用')->falseLabel('停用'),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(function (array $data, User $record): array {
                        $data['role_ids'] = $record->roles()->allRelatedIds()->all();

                        return $data;
                    })
                    ->using(fn (ManageUsers $livewire, User $record, array $data): User => static::saveAccount($livewire, $data, $record)),
            ])
            ->defaultSort('name');
    }

    public static function getPages(): array
    {
        return ['index' => ManageUsers::route('/')];
    }

    public static function saveAccount(ManageUsers $page, array $data, ?User $record = null): User
    {
        try {
            return app(ManageUserAccount::class)->save(Filament::auth()->user(), $data, $record);
        } catch (ValidationException $exception) {
            $schema = $page->getSchema($page->getMountedActionSchemaName());

            throw ValidationException::withMessages(Arr::prependKeysWith($exception->errors(), $schema->getStatePath().'.'));
        }
    }
}
