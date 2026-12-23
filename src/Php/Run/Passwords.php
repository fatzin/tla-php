<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * What password_hash() gives in a scenario. It looks like the real one, so that its length, its algorithm and its cost can be asked, but its
 * salt is always the same and it is made at once: states that differ only in a salt would never end, and the real one is slow on purpose.
 */
final class Passwords
{
    private const string SALT = 'TLAPHPTLAPHPTLAPHPTLA.';

    /** @param array<string, mixed> $options */
    public static function hash(string $password, int|string|null $algorithm, array $options): string
    {
        // Whatever the real function refuses is refused with its words, and at the lowest cost.
        $isArgon = is_string($algorithm) && str_starts_with($algorithm, 'argon2');
        if (!$isArgon || !in_array($algorithm, password_algos(), true)) {
            $cost = $options['cost'] ?? (PHP_VERSION_ID < 80400 ? 10 : 12);
            password_hash($password, $algorithm, ['cost' => is_int($cost) && $cost >= 4 && $cost <= 31 ? 4 : $cost] + $options);
            return sprintf('$2y$%02d$%s%s', $cost, self::SALT, substr(md5(substr($password, 0, 72)), 0, 31));
        }
        $start = sprintf('$%s$v=19$m=%d,t=%d,p=%d$', $algorithm, $options['memory_cost'] ?? 65536, $options['time_cost'] ?? 4, $options['threads'] ?? 1);
        return $start . rtrim(base64_encode(substr(self::SALT, 0, 16)), '=') . '$' . rtrim(base64_encode(hash('sha256', $password, true)), '=');
    }

    public static function verify(string $password, string $hash): bool
    {
        if (preg_match('~^\$(2y|argon2id?)\$~', $hash, $match) !== 1 || !str_contains($hash, $match[1] === '2y' ? self::SALT : rtrim(base64_encode(substr(self::SALT, 0, 16)), '='))) {
            return password_verify($password, $hash);
        }
        $info = password_get_info($hash);
        return hash_equals($hash, self::hash($password, $info['algo'], $info['options']));
    }
}
