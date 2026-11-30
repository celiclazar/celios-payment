<?php

namespace Modules\Payment\Gateways\BankTransfer;

use Illuminate\Support\Str;
use Modules\Payment\Contracts\PaymentGatewayInterface;
use Modules\Payment\DTO\PaymentChargeRequest;
use Modules\Payment\DTO\PaymentResponse;
use Modules\Payment\Gateways\AbstractGateway;

class BankTransferGateway extends AbstractGateway implements PaymentGatewayInterface
{
    public const PLACEHOLDER_ACCOUNT = '160-0000000000000-00';

    public const PLACEHOLDER_IBAN = 'RS35160000000000000000';

    public function getId(): string
    {
        return 'bank_transfer';
    }

    public function getName(): string
    {
        return 'Direct Bank Wire Transfer';
    }

    public function isAvailable(): bool
    {
        if (! parent::isAvailable()) {
            return false;
        }

        if (app()->isProduction()) {
            $iban = trim((string) $this->config('iban', ''));
            $account = trim((string) $this->config('account_number', ''));

            $hasRealIban = $iban !== '' && $iban !== self::PLACEHOLDER_IBAN;
            $hasRealAccount = $account !== '' && $account !== self::PLACEHOLDER_ACCOUNT;

            return $hasRealIban || $hasRealAccount;
        }

        return true;
    }

    public function charge(PaymentChargeRequest $request): PaymentResponse
    {
        $reference = $request->reference ?? 'BT-'.strtoupper(Str::random(10));

        $instructions = [
            'recipient_name' => $this->config('recipient_name', config('app.name', 'Celios CMS')),
            'account_number' => $this->config('account_number', self::PLACEHOLDER_ACCOUNT),
            'iban' => $this->config('iban', self::PLACEHOLDER_IBAN),
            'swift_bic' => $this->config('swift_bic', 'DBDBRSBG'),
            'payment_reference' => $reference,
            'amount' => $request->amount,
            'currency' => $request->currency,
            'note' => $this->config('note', 'Please use the payment reference as reference in your bank payment.'),
        ];

        return PaymentResponse::pending(
            transactionId: 'bt_'.Str::random(16),
            reference: $reference,
            amount: $request->amount,
            currency: $request->currency,
            message: 'Awaiting manual bank transfer confirmation',
            actionData: $instructions,
            raw: $instructions
        );
    }
}
