<?php

declare(strict_types=1);

/*
 * Declarations for the mcrypt extension, removed from PHP in 7.2.
 *
 * PHPStan is told about this file with "scanFiles" in phpstan-disallowed.neon,
 * so it knows the symbols without analysing them. Without them a call to
 * mcrypt_encrypt() is reported only as an unknown function and the mcrypt_*()
 * ban never fires, which would make the ban silent as well as unprovable.
 *
 * This file is never autoloaded and never executed: it is not in any PSR-4 or
 * classmap path, and the extension does not exist in PHP 8.4.
 */

if (! function_exists('mcrypt_encrypt')) {
    /**
     * @return string|false
     */
    function mcrypt_encrypt(string $cipher, string $key, string $data, string $mode, ?string $iv = null)
    {
        return false;
    }

    /**
     * @return string|false
     */
    function mcrypt_decrypt(string $cipher, string $key, string $data, string $mode, ?string $iv = null)
    {
        return false;
    }

    /**
     * @return string|false
     */
    function mcrypt_create_iv(int $size, int $source = 0)
    {
        return false;
    }

    /**
     * @return int|false
     */
    function mcrypt_get_iv_size(string $cipher, string $mode)
    {
        return false;
    }

    /**
     * @return int|false
     */
    function mcrypt_get_block_size(string $cipher, string $mode)
    {
        return false;
    }

    /**
     * @return int|false
     */
    function mcrypt_get_key_size(string $cipher, string $mode)
    {
        return false;
    }

    /**
     * @return resource|false
     */
    function mcrypt_module_open(string $cipher, string $cipher_directory, string $mode, string $mode_directory)
    {
        return false;
    }

    /**
     * @param  resource  $td
     * @return int|false
     */
    function mcrypt_generic_init($td, string $key, string $iv)
    {
        return false;
    }

    /**
     * @param  resource  $td
     */
    function mcrypt_generic($td, string $data): string
    {
        return '';
    }

    /**
     * @param  resource  $td
     */
    function mdecrypt_generic($td, string $data): string
    {
        return '';
    }
}
