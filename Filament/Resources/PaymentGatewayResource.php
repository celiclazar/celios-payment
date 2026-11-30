<?php

namespace Modules\Payment\Filament\Resources;

use BackedEnum;
use Celios\Core\Filament\Traits\HasModuleToggle;
use Filament\Actions\EditAction;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Payment\Filament\Resources\PaymentGatewayResource\Pages\CreatePaymentGateway;
use Modules\Payment\Filament\Resources\PaymentGatewayResource\Pages\EditPaymentGateway;
use Modules\Payment\Filament\Resources\PaymentGatewayResource\Pages\ListPaymentGateways;
use Modules\Payment\Models\PaymentGatewayConfig;

class PaymentGatewayResource extends Resource
{
    use HasModuleToggle;

    public const MODULE_KEY = 'payment';

    protected static ?string $model = PaymentGatewayConfig::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return __('sidebar.group_payments');
    }

    public static function getModelLabel(): string
    {
        return 'Payment Gateway';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Payment Gateways';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Gateway Details')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('name')
                                    ->required()
                                    ->label('Gateway Name'),

                                TextInput::make('code')
                                    ->required()
                                    ->disabled(fn (string $operation) => $operation === 'edit')
                                    ->unique(ignoreRecord: true)
                                    ->label('Identifier Code'),
                            ]),

                        Textarea::make('description')
                            ->rows(2)
                            ->label('Description'),

                        Grid::make(3)
                            ->schema([
                                Toggle::make('is_active')
                                    ->label('Active / Enabled')
                                    ->default(true),

                                Toggle::make('is_test_mode')
                                    ->label('Test / Sandbox Mode')
                                    ->default(true),

                                TextInput::make('sort_order')
                                    ->label('Display Order')
                                    ->numeric()
                                    ->default(0),
                            ]),

                        TagsInput::make('supported_currencies')
                            ->label('Supported Currencies (ISO codes, e.g. EUR, USD, RSD)')
                            ->placeholder('Add currency code and press Enter'),

                        KeyValue::make('settings')
                            ->label('Public & Non-Sensitive Settings')
                            ->keyLabel('Setting Key (e.g. key, recipient_name, account_number, iban)')
                            ->valueLabel('Value')
                            ->helperText('Non-sensitive configuration only. Secret keys are managed separately below and never displayed in plaintext.'),
                    ]),

                Section::make('Encrypted Secret Credentials (Write-Only)')
                    ->description('Secret values are encrypted at rest and never sent back to the browser. Leave fields blank to preserve existing credentials.')
                    ->schema([
                        Placeholder::make('configured_secret_keys')
                            ->label('Currently Configured Secret Keys')
                            ->visible(fn (?PaymentGatewayConfig $record) => $record !== null)
                            ->content(function (?PaymentGatewayConfig $record): string {
                                if (! $record || ! is_array($record->settings)) {
                                    return 'None configured';
                                }

                                $secretKeys = array_keys(self::extractSecretSettings($record->settings));

                                return empty($secretKeys)
                                    ? 'None configured'
                                    : implode(', ', $secretKeys);
                            }),

                        Grid::make(2)
                            ->schema([
                                TextInput::make('secret_credentials.secret_key')
                                    ->label('Secret Key (secret_key)')
                                    ->password()
                                    ->revealable()
                                    ->autocomplete('new-password')
                                    ->placeholder(fn (?PaymentGatewayConfig $record): string => self::hasSecretKey($record, 'secret_key')
                                        ? '•••••••• (configured — leave blank to keep)'
                                        : 'Enter secret key'),

                                TextInput::make('secret_credentials.webhook_secret')
                                    ->label('Webhook Secret (webhook_secret)')
                                    ->password()
                                    ->revealable()
                                    ->autocomplete('new-password')
                                    ->placeholder(fn (?PaymentGatewayConfig $record): string => self::hasSecretKey($record, 'webhook_secret')
                                        ? '•••••••• (configured — leave blank to keep)'
                                        : 'Enter webhook signing secret'),
                            ]),

                        KeyValue::make('extra_secret_credentials')
                            ->label('Additional Secret Credentials (Write-Only)')
                            ->keyLabel('Secret Key Name (e.g. api_secret, private_key)')
                            ->valueLabel('New Secret Value')
                            ->helperText('Optional extra secrets for custom drivers. Always loads empty; non-empty entries are encrypted and merged on save.'),
                    ]),
            ]);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function extractPublicSettings(array $settings): array
    {
        return array_filter(
            $settings,
            static fn (mixed $value, int|string $key): bool => is_string($key) && ! PaymentGatewayConfig::isSensitiveSettingKey($key),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    public static function extractSecretSettings(array $settings): array
    {
        return array_filter(
            $settings,
            static fn (mixed $value, int|string $key): bool => is_string($key)
                && PaymentGatewayConfig::isSensitiveSettingKey($key)
                && $value !== null
                && $value !== '',
            ARRAY_FILTER_USE_BOTH
        );
    }

    public static function hasSecretKey(?PaymentGatewayConfig $record, string $key): bool
    {
        if (! $record || ! is_array($record->settings)) {
            return false;
        }

        $value = $record->settings[$key] ?? null;

        return is_string($value) && $value !== '';
    }

    /**
     * Merge submitted non-sensitive settings with existing encrypted secrets and any newly entered write-only secrets.
     *
     * @param  array<string, mixed>  $existingSettings
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function mergeSubmittedSettings(array $existingSettings, array $data): array
    {
        $merged = self::extractSecretSettings($existingSettings);

        $submittedSettings = is_array($data['settings'] ?? null) ? $data['settings'] : [];
        foreach ($submittedSettings as $key => $value) {
            if (! is_string($key) || trim($key) === '') {
                continue;
            }

            // Never allow blank submissions in the KeyValue table to wipe an existing secret
            if (PaymentGatewayConfig::isSensitiveSettingKey($key) && ($value === null || $value === '')) {
                continue;
            }

            $merged[$key] = $value;
        }

        $secretCredentials = is_array($data['secret_credentials'] ?? null) ? $data['secret_credentials'] : [];
        foreach ($secretCredentials as $key => $value) {
            if (is_string($key) && is_string($value) && trim($value) !== '') {
                $merged[$key] = trim($value);
            }
        }

        $extraSecrets = is_array($data['extra_secret_credentials'] ?? null) ? $data['extra_secret_credentials'] : [];
        foreach ($extraSecrets as $key => $value) {
            if (is_string($key) && trim($key) !== '' && is_string($value) && trim($value) !== '') {
                $merged[trim($key)] = trim($value);
            }
        }

        return $merged;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Gateway')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('code')
                    ->label('Code')
                    ->badge()
                    ->color('info'),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),

                IconColumn::make('is_test_mode')
                    ->label('Test Mode')
                    ->boolean(),

                TextColumn::make('sort_order')
                    ->label('Sort')
                    ->sortable(),

                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->defaultSort('sort_order', 'asc');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPaymentGateways::route('/'),
            'create' => CreatePaymentGateway::route('/create'),
            'edit' => EditPaymentGateway::route('/{record}/edit'),
        ];
    }
}
