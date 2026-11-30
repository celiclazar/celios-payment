<?php

namespace Modules\Payment\Filament\Resources\PaymentResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Payment\Enums\TransactionType;
use Modules\Payment\Models\PaymentTransaction;

class TransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'transactions';

    protected static ?string $title = 'Transaction Ledger';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (mixed $state): string => $state instanceof TransactionType ? $state->label() : ucfirst((string) $state))
                    ->color(fn (mixed $state): string => match ($state instanceof TransactionType ? $state : TransactionType::tryFrom((string) $state)) {
                        TransactionType::CHARGE, TransactionType::CAPTURE => 'success',
                        TransactionType::REFUND => 'warning',
                        TransactionType::VOID => 'danger',
                        TransactionType::AUTHORIZE => 'info',
                        default => 'gray',
                    }),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match (strtolower($state)) {
                        'paid', 'success', 'succeeded' => 'success',
                        'failed', 'cancelled' => 'danger',
                        'pending', 'processing', 'action_required' => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('amount')
                    ->label('Amount')
                    ->formatStateUsing(fn (PaymentTransaction $record): string => number_format((float) $record->amount, 2).' '.$record->currency),

                TextColumn::make('gateway_reference')
                    ->label('Gateway Reference')
                    ->placeholder('—')
                    ->copyable()
                    ->searchable(),

                TextColumn::make('error_message')
                    ->label('Error')
                    ->placeholder('—')
                    ->wrap(),

                TextColumn::make('created_at')
                    ->label('Recorded At')
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc');
    }
}
