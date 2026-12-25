<?php

declare(strict_types=1);

namespace OmiSeoAiBridge\AiIntegration;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Client address used for unauthenticated limits and the audit trail.
 *
 * REMOTE_ADDR is authoritative. X-Forwarded-For is read only when REMOTE_ADDR is a proxy an administrator listed
 * as trusted, and then only the right-most address that is not itself a trusted proxy is used, so a client cannot
 * choose its own address by sending the header.
 */
final class Client_Ip
{
    public const OPTION_TRUSTED_PROXIES = 'omi_ai_trusted_proxies';

    public static function resolve(): string
    {
        $remote = self::valid((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $proxies = self::trusted_proxies();
        if ($remote === '' || $proxies === [] || ! self::matches($remote, $proxies)) {
            return $remote;
        }
        $chain = array_reverse(array_map('trim', explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))));
        foreach ($chain as $candidate) {
            $candidate = self::valid($candidate);
            if ($candidate === '') {
                return $remote;
            }
            if (! self::matches($candidate, $proxies)) {
                return $candidate;
            }
        }

        return $remote;
    }

    /**
     * @return list<string>
     */
    public static function trusted_proxies(): array
    {
        $configured = self::parse((string) get_option(self::OPTION_TRUSTED_PROXIES, ''));

        return self::parse(implode("\n", (array) apply_filters('omi_ai_trusted_proxies', $configured)));
    }

    /**
     * Keeps valid IPv4/IPv6 addresses and CIDR ranges; everything else is dropped.
     *
     * @return list<string>
     */
    public static function parse(string $raw): array
    {
        $entries = [];
        foreach (preg_split('/[\s,]+/', $raw) ?: [] as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            [$address, $bits] = array_pad(explode('/', $entry, 2), 2, null);
            $address = self::valid((string) $address);
            if ($address === '') {
                continue;
            }
            $max = str_contains($address, ':') ? 128 : 32;
            if ($bits !== null && (! ctype_digit($bits) || (int) $bits > $max)) {
                continue;
            }
            $entries[] = $bits === null ? $address : $address.'/'.(int) $bits;
        }

        return array_values(array_unique($entries));
    }

    /**
     * @param  list<string>  $ranges
     */
    public static function matches(string $ip, array $ranges): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        foreach ($ranges as $range) {
            [$address, $bits] = array_pad(explode('/', $range, 2), 2, null);
            $net = @inet_pton($address);
            if ($net === false || strlen($net) !== strlen($packed)) {
                continue;
            }
            $bits = $bits === null ? strlen($packed) * 8 : (int) $bits;
            $bytes = intdiv($bits, 8);
            $rest = $bits % 8;
            if (substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
                continue;
            }
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    private static function valid(string $ip): string
    {
        $ip = trim($ip);

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
    }
}
