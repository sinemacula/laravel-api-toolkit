<?php

declare(strict_types = 1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;

/**
 * Gives the application's encrypter a key, and rotates it, as an application
 * deploying a new key does.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 */
trait UsesEncryptionKeys
{
    /**
     * Encrypt with the key made of the given character, and decrypt with it or
     * the previous keys made of the others.
     *
     * @param  string  $key
     * @param  string  ...$previous
     * @return void
     */
    protected function useEncryptionKey(string $key, string ...$previous): void
    {
        Config::set('app.key', self::encryptionKey($key));
        Config::set('app.previous_keys', array_map(self::encryptionKey(...), $previous));

        $this->forgetEncrypter();
    }

    /**
     * Forget the resolved encrypter, so the next use reads the configured keys.
     *
     * @return void
     */
    protected function forgetEncrypter(): void
    {
        $this->app?->forgetInstance('encrypter');

        Crypt::clearResolvedInstance('encrypter');
    }

    /**
     * Build a valid key of the given character.
     *
     * @param  string  $character
     * @return string
     */
    private static function encryptionKey(string $character): string
    {
        return 'base64:' . base64_encode(str_repeat($character, 32));
    }
}
