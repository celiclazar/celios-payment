<?php

namespace Modules\Payment\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\SerializesModels;
use Modules\Payment\DTO\WebhookResult;

class PaymentWebhookReceived
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /** @var array<string, mixed> */
    public readonly array $headers;

    public readonly ?string $ip;

    public function __construct(
        public readonly string $gateway,
        public readonly ?Request $request,
        public readonly WebhookResult $result,
        ?array $headers = null,
        ?string $ip = null,
    ) {
        $this->headers = $headers ?? ($request ? $request->headers->all() : []);
        $this->ip = $ip ?? $request?->ip();
    }

    /**
     * Exclude the non-serializable HTTP Request instance when dispatching to queued listeners.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'gateway' => $this->gateway,
            'result' => $this->result,
            'headers' => $this->headers,
            'ip' => $this->ip,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        $this->gateway = (string) ($data['gateway'] ?? '');
        $this->request = null;
        $this->result = $data['result'];
        $this->headers = is_array($data['headers'] ?? null) ? $data['headers'] : [];
        $this->ip = isset($data['ip']) ? (string) $data['ip'] : null;
    }
}
