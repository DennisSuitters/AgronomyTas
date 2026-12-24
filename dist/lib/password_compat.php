<?php
declare(strict_types=1);

/*
 * Password hashing helpers.
 *
 * PHP 8 has password_hash(), password_verify() and password_needs_rehash().
 * The guarded fallbacks keep the same functions available on older PHP, like
 * the password_compat library. App code calls the farm_password_* helpers.
 */

if (!function_exists('password_hash')) {
    function password_hash(#[\SensitiveParameter] string $password, string|int|null $algo = PASSWORD_DEFAULT, array $options = []): string|false
    {
        if (!function_exists('crypt') || !defined('CRYPT_BLOWFISH') || !CRYPT_BLOWFISH) {
            return false;
        }
        $cost = isset($options['cost']) ? max(4, min(31, (int) $options['cost'])) : 10;
        $salt = '$2y$' . sprintf('%02d', $cost) . '$'
            . substr(strtr(base64_encode(random_bytes(16)), '+', '.'), 0, 22);
        return crypt($password, $salt);
    }
}

if (!function_exists('password_verify')) {
    function password_verify(#[\SensitiveParameter] string $password, string $hash): bool
    {
        if ($hash === '' || !function_exists('crypt')) {
            return false;
        }
        $computed = crypt($password, $hash);
        return is_string($computed) && hash_equals($hash, $computed);
    }
}

if (!function_exists('password_needs_rehash')) {
    function password_needs_rehash(string $hash, string|int|null $algo = PASSWORD_DEFAULT, array $options = []): bool
    {
        return false;
    }
}

if (!function_exists('farm_password_hash')) {
    function farm_password_hash(#[\SensitiveParameter] string $password): string
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($hash) || $hash === '') {
            throw new RuntimeException('The password could not be hashed.');
        }
        return $hash;
    }
}

if (!function_exists('farm_password_verify')) {
    function farm_password_verify(#[\SensitiveParameter] string $password, string $hash): bool
    {
        return $hash !== '' && password_verify($password, $hash);
    }
}

if (!function_exists('farm_password_needs_rehash')) {
    function farm_password_needs_rehash(string $hash): bool
    {
        return $hash !== '' && password_needs_rehash($hash, PASSWORD_DEFAULT);
    }
}
