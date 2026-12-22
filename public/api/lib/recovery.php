<?php
declare(strict_types=1);

// A release may contain a time-limited verifier for one high-entropy recovery code.
// Password changes invalidate all codes issued up to that time, including on redeploy.
function recovery_available(array $credentials): bool
{
    $issued = (int) cfg('recovery_issued', 0);
    $now = time();
    return $issued > ($credentials['changedAt'] ?? 0)
        && $issued <= $now && $now < $issued + 3600
        && preg_match('/^[a-f0-9]{64}$/D', (string) cfg('recovery_digest', '')) === 1;
}

function recovery_valid(array $credentials, string $code): bool
{
    return recovery_available($credentials) && hash_equals(cfg('recovery_digest'), hash('sha256', trim($code)));
}
