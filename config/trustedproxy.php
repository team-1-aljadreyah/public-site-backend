<?php

declare(strict_types=1);

/*
| Reverse proxies whose X-Forwarded-For is believed (Laravel's TrustProxies reads this file).
| Empty by default: the client is REMOTE_ADDR. Loopback is NOT trusted by default, because on shared
| hosting any local process can reach 127.0.0.1 and send its own X-Forwarded-For (and so choose its
| rate-limit key). Set TRUSTED_PROXIES only to the exact proxy addresses in front of this app, as a
| comma-separated list of IPs or CIDR ranges. "*" (trust everyone) and anything that isn't an IP or a
| range is ignored.
*/

$valid = static function (string $entry): bool {
    [$ip, $bits] = array_pad(explode('/', $entry, 2), 2, null);
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    $max = str_contains($ip, ':') ? 128 : 32;

    return $bits === null || (ctype_digit($bits) && (int) $bits <= $max);
};

return [
    'proxies' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))),
        $valid,
    )),
];
