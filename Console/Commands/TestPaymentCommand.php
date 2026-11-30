<?php

namespace Modules\Payment\Console\Commands;

use Illuminate\Console\Command;
use Modules\Payment\DTO\CustomerData;
use Modules\Payment\DTO\PaymentChargeRequest;
use Modules\Payment\Facades\Payment;

class TestPaymentCommand extends Command
{
    protected $signature = 'payment:test 
                            {gateway=mock : Gateway driver (mock, bank_transfer, stripe)} 
                            {amount=50.00 : Amount to charge} 
                            {currency=EUR : Currency code} 
                            {--fail : Simulate gateway decline} 
                            {--3ds : Simulate 3D-Secure redirect}
                            {--force : Allow executing a test charge in production environment}';

    protected $description = 'Test the payment module by processing a test charge';

    public function handle(): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('Refusing to run payment:test in production without --force.');

            return Command::FAILURE;
        }

        $gateway = (string) $this->argument('gateway');
        $rawAmount = $this->argument('amount');
        $currency = strtoupper(trim((string) $this->argument('currency')));

        if (! is_numeric($rawAmount) || (float) $rawAmount <= 0 || ! is_finite((float) $rawAmount)) {
            $this->error('Amount must be a positive number greater than zero.');

            return Command::FAILURE;
        }

        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            $this->error('Currency must be a valid 3-letter ISO 4217 code (e.g. EUR, USD, RSD).');

            return Command::FAILURE;
        }

        $amount = round((float) $rawAmount, 2);

        $this->info("💳 Initiating test payment of {$amount} {$currency} via [{$gateway}]...");

        $options = [];
        if ($this->option('fail')) {
            $options['simulate'] = 'failure';
        } elseif ($this->option('3ds')) {
            $options['simulate'] = '3ds';
        }

        $customer = CustomerData::fromArray([
            'name' => 'Demo Customer',
            'email' => 'customer@example.com',
            'phone' => '+38160123456',
        ]);

        $request = PaymentChargeRequest::make($amount, $currency)
            ->withDescription('CLI Test Payment')
            ->withCustomer($customer)
            ->withOptions($options);

        try {
            $response = Payment::charge($request, $gateway);

            $this->newLine();
            $this->components->info('Payment Charge Executed');

            $this->table(
                ['Field', 'Value'],
                [
                    ['Reference', $response->reference],
                    ['Gateway', strtoupper($gateway)],
                    ['Status', $response->status->label()],
                    ['Transaction ID', $response->transactionId ?: '—'],
                    ['Redirect URL', $response->redirectUrl ?: '—'],
                    ['Message', $response->message ?: '—'],
                    ['Error', $response->errorMessage ?: '—'],
                ]
            );

            if (! empty($response->actionData)) {
                $this->newLine();
                $this->line('<fg=yellow;options=bold>Next Step / Action Instructions:</>');
                foreach ($response->actionData as $key => $value) {
                    $valStr = is_array($value) ? json_encode($value) : $value;
                    $this->line("  <fg=gray>•</> <fg=cyan>{$key}:</> {$valStr}");
                }
            }

            $this->newLine();
            $this->line('Check this record in the admin panel at: <fg=green>/admin/payments</>');

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->error("Payment execution failed: {$e->getMessage()}");

            return Command::FAILURE;
        }
    }
}
