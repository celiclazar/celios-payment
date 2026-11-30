<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Payment\Casts\EncryptedArray;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_gateways')) {
            return;
        }

        DB::table('payment_gateways')
            ->select(['id', 'settings'])
            ->orderBy('id')
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    $raw = $row->settings;

                    if (! is_string($raw) || $raw === '' || str_starts_with($raw, EncryptedArray::PREFIX)) {
                        continue;
                    }

                    $decoded = json_decode($raw, true);
                    if (! is_array($decoded)) {
                        continue;
                    }

                    $json = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $encrypted = EncryptedArray::PREFIX.Crypt::encryptString($json);

                    DB::table('payment_gateways')
                        ->where('id', $row->id)
                        ->update(['settings' => $encrypted]);
                }
            });
    }

    public function down(): void
    {
        // Intentionally irreversible to avoid re-exposing encrypted gateway credentials in plaintext.
    }
};
