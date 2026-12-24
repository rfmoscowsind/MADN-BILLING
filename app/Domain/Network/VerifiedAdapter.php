<?php

namespace App\Domain\Network;

use RuntimeException;

/** Private operator evidence; discovery cannot grant these execution capabilities. */
final class VerifiedAdapter
{
    public static function evidence(array $evidence): void
    {
        foreach (['independent_chr_approved', 'trusted_ingress_verified', 'source_validation_verified', 'restricted_policy_verified'] as $flag) {
            if (($evidence[$flag] ?? false) !== true) {
                throw new RuntimeException('adapter_evidence_not_verified');
            }
        }
        if (($evidence['contract_version'] ?? null) !== 1
            || ! is_string($evidence['reference'] ?? null) || ! preg_match('/^[A-Za-z0-9][A-Za-z0-9:._\/-]{7,199}$/D', $evidence['reference'])
            || ! is_string($evidence['routeros_version'] ?? null) || ! preg_match('/^7\.[0-9][A-Za-z0-9.() _-]{0,79}$/D', $evidence['routeros_version'])) {
            throw new RuntimeException('adapter_evidence_incomplete');
        }
    }

    public static function available(array $evidence): bool
    {
        try {
            self::evidence($evidence);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public static function fingerprint(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^[0-9a-f]{64}$/D', $value)) {
            throw new RuntimeException('adapter_snapshot_not_reviewed');
        }

        return $value;
    }

    /** Object keys are unordered; policy rule order is significant. */
    public static function digest(array $value): string
    {
        return ManagedNetworkProfiles::digest($value);
    }

    public static function staticRows(array $rows): array
    {
        foreach ($rows as &$row) {
            if (in_array($row['dynamic'] ?? 'false', ['true', 'yes'], true)) {
                throw new RuntimeException('dynamic_policy_contract_unsupported');
            }
            unset($row['.id'], $row['bytes'], $row['packets']);
        }
        unset($row);

        return $rows;
    }
}
