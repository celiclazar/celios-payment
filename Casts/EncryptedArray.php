<?php

namespace Modules\Payment\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Transparently encrypts gateway settings arrays at rest while remaining
 * backward-compatible with legacy plaintext JSON rows.
 */
class EncryptedArray implements CastsAttributes
{
    public const PREFIX = 'enc:v1:';

    public function get(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_array($value)) {
            return $value;
        }

        $raw = (string) $value;

        if (str_starts_with($raw, self::PREFIX)) {
            try {
                $decrypted = Crypt::decryptString(substr($raw, strlen(self::PREFIX)));
                $decoded = json_decode($decrypted, true);

                return is_array($decoded) ? $decoded : [];
            } catch (DecryptException $e) {
                Log::error('[Payment] Failed to decrypt encrypted gateway settings column', [
                    'model' => $model::class,
                    'id' => $model->getKey(),
                    'attribute' => $key,
                    'error' => $e->getMessage(),
                ]);

                return [];
            }
        }

        // Legacy plaintext JSON row fallback
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value) && str_starts_with($value, self::PREFIX)) {
            // Preserve valid already-encrypted payloads instead of wiping them via failed json_decode
            try {
                $decrypted = Crypt::decryptString(substr($value, strlen(self::PREFIX)));
                $decoded = json_decode($decrypted, true);
                if (is_array($decoded)) {
                    return $value;
                }
            } catch (DecryptException) {
                // Fall through and treat as empty array
            }

            return self::PREFIX.Crypt::encryptString('[]');
        }

        $array = is_array($value) ? $value : (json_decode((string) $value, true) ?: []);
        $json = json_encode($array, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return self::PREFIX.Crypt::encryptString($json);
    }
}
