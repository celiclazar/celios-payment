<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Payment\Casts\EncryptedArray;
use Modules\Payment\Services\PaymentManager;

class PaymentGatewayConfig extends Model
{
    protected $table = 'payment_gateways';

    protected $guarded = ['id'];

    /**
     * Never leak decrypted gateway credentials when serializing the model.
     *
     * @var list<string>
     */
    protected $hidden = ['settings'];

    protected $casts = [
        'is_active' => 'boolean',
        'is_test_mode' => 'boolean',
        'settings' => EncryptedArray::class,
        'supported_currencies' => 'array',
        'sort_order' => 'integer',
    ];

    /**
     * Determine whether a gateway settings key holds sensitive secret material.
     */
    public static function isSensitiveSettingKey(string $key): bool
    {
        $normalized = strtolower(trim($key));

        foreach (['secret', 'password', 'passphrase', 'private_key', 'token'] as $needle) {
            if (str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }

    protected static function booted(): void
    {
        $invalidate = static function (PaymentGatewayConfig $config): void {
            if (app()->bound(PaymentManager::class)) {
                app(PaymentManager::class)->forgetDriver($config->code);
            }
        };

        static::saved($invalidate);
        static::deleted($invalidate);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }
}
