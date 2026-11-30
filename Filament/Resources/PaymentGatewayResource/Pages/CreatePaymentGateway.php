<?php

namespace Modules\Payment\Filament\Resources\PaymentGatewayResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Payment\Filament\Resources\PaymentGatewayResource;

class CreatePaymentGateway extends CreateRecord
{
    protected static string $resource = PaymentGatewayResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['settings'] = PaymentGatewayResource::mergeSubmittedSettings([], $data);
        unset($data['secret_credentials'], $data['extra_secret_credentials']);

        return $data;
    }
}
