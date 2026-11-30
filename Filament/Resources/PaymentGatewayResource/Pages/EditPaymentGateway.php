<?php

namespace Modules\Payment\Filament\Resources\PaymentGatewayResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Payment\Filament\Resources\PaymentGatewayResource;
use Modules\Payment\Models\PaymentGatewayConfig;

class EditPaymentGateway extends EditRecord
{
    protected static string $resource = PaymentGatewayResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var PaymentGatewayConfig $record */
        $record = $this->getRecord();
        $settings = is_array($record->settings) ? $record->settings : [];

        $data['settings'] = PaymentGatewayResource::extractPublicSettings($settings);
        $data['secret_credentials'] = [];
        $data['extra_secret_credentials'] = [];

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var PaymentGatewayConfig $record */
        $record = $this->getRecord();
        $existingSettings = is_array($record->settings) ? $record->settings : [];

        $data['settings'] = PaymentGatewayResource::mergeSubmittedSettings($existingSettings, $data);
        unset($data['secret_credentials'], $data['extra_secret_credentials']);

        return $data;
    }
}
