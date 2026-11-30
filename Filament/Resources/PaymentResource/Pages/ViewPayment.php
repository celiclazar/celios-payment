<?php

namespace Modules\Payment\Filament\Resources\PaymentResource\Pages;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Facades\Payment as PaymentFacade;
use Modules\Payment\Filament\Resources\PaymentResource;
use Modules\Payment\Models\Payment;

class ViewPayment extends ViewRecord
{
    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('mark_as_paid')
                ->label('Mark Paid')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->authorize('update')
                ->visible(fn (Payment $record) => $record->status === PaymentStatus::PENDING && Gate::allows('update', $record))
                ->requiresConfirmation()
                ->action(function (Payment $record) {
                    abort_unless(Gate::allows('update', $record), 403);

                    try {
                        PaymentFacade::markAsPaidManually($record, null, [
                            'marked_by_user_id' => auth()->id(),
                        ]);

                        Notification::make()
                            ->title('Payment marked as paid successfully')
                            ->success()
                            ->send();
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Unable to mark payment as paid')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('refund')
                ->label('Refund')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('danger')
                ->authorize('update')
                ->visible(fn (Payment $record) => $record->canBeRefunded() && $record->supportsGatewayRefund() && Gate::allows('update', $record))
                ->schema([
                    TextInput::make('amount')
                        ->label('Refund Amount')
                        ->numeric()
                        ->required()
                        ->minValue(0.01)
                        ->default(fn (Payment $record) => $record->getRemainingRefundableAmount())
                        ->maxValue(fn (Payment $record) => $record->getRemainingRefundableAmount()),
                    TextInput::make('reason')
                        ->label('Refund Reason')
                        ->placeholder('e.g. Customer return'),
                ])
                ->action(function (Payment $record, array $data) {
                    abort_unless(Gate::allows('update', $record), 403);

                    try {
                        $response = PaymentFacade::refund($record, (float) $data['amount'], $data['reason'] ?? null);
                        if ($response->isSuccessful) {
                            Notification::make()
                                ->title('Refund processed successfully')
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title('Refund failed')
                                ->body($response->errorMessage)
                                ->danger()
                                ->send();
                        }
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Refund error')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }
}
