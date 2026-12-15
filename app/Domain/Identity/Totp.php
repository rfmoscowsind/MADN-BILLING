<?php

namespace App\Domain\Identity;

use App\Models\User;

final class Totp
{
    public static function secret(): string
    {
        return bin2hex(random_bytes(20));
    }

    public static function setupKey(string $hex): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $buffer = 0;
        $bits = 0;
        $key = '';
        foreach (unpack('C*', hex2bin($hex)) as $byte) {
            $buffer = ($buffer << 8) | $byte;
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $key .= $alphabet[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }
        if ($bits > 0) {
            $key .= $alphabet[($buffer << (5 - $bits)) & 31];
        }

        return $key;
    }

    public static function codeAt(string $hex, int $step): string
    {
        $counter = pack('N2', intdiv($step, 4294967296), $step % 4294967296);
        $mac = hash_hmac('sha1', $counter, hex2bin($hex), true);
        $offset = ord($mac[19]) & 15;
        $value = unpack('N', substr($mac, $offset, 4))[1] & 0x7FFFFFFF;

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function matchingStep(string $hex, string $code, ?int $lastStep = null): ?int
    {
        if (! preg_match('/^[0-9]{6}$/D', $code)) {
            return null;
        }

        $step = intdiv(now()->timestamp, 30);
        foreach ([$step, $step - 1, $step + 1] as $candidate) {
            if ($candidate >= 0 && ($lastStep === null || $candidate > $lastStep)
                && hash_equals(self::codeAt($hex, $candidate), $code)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function recoveryCodes(): array
    {
        return array_map(fn () => bin2hex(random_bytes(16)), range(1, 8));
    }

    public static function hashes(array $codes): array
    {
        return array_map(fn (string $code) => hash('sha256', $code), $codes);
    }

    // The caller must hold a transaction and lock the user row before consuming a factor.
    public static function consume(User $user, string $code): bool
    {
        if ($user->mfa_secret === null) {
            return false;
        }

        $step = self::matchingStep($user->mfa_secret, $code, $user->mfa_last_step);
        if ($step !== null) {
            $user->forceFill(['mfa_last_step' => $step])->save();

            return true;
        }

        if (! preg_match('/^[a-f0-9]{32}$/D', $code)) {
            return false;
        }
        $hashes = $user->mfa_recovery_hashes ?? [];
        $hash = hash('sha256', $code);
        foreach ($hashes as $index => $stored) {
            if (hash_equals($stored, $hash)) {
                unset($hashes[$index]);
                $user->forceFill(['mfa_recovery_hashes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }
}
