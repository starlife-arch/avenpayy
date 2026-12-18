<?php
declare(strict_types=1);

if (!class_exists('SecureVault', false)) {
    class SecureVault {
        private static function vaultKey(): string {
            $key = trim((string) av_env('VAULT_KEY'));
            if (!preg_match('/^[a-fA-F0-9]{64}$/', $key)) {
                throw new RuntimeException('A valid AvenPay VAULT_KEY is not configured.');
            }
            return hex2bin($key);
        }

        private const METHOD = 'aes-256-cbc';

        public static function decrypt($data) {
            if (empty($data)) return null;

            $decoded = base64_decode($data, true);
            if ($decoded === false) return trim($data);

            $ivLength = openssl_cipher_iv_length(self::METHOD);
            if ($ivLength === false || strlen($decoded) <= $ivLength) {
                return trim($data);
            }

            $iv = substr($decoded, 0, $ivLength);
            $ciphertext = substr($decoded, $ivLength);
            $decrypted = openssl_decrypt(
                $ciphertext,
                self::METHOD,
                self::vaultKey(),
                0,
                $iv
            );

            return $decrypted !== false ? trim($decrypted) : trim($data);
        }
    }
}
