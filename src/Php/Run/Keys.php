<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/** The keys of OpenSSL. An object holds the text of one, and the host signs and checks with it. */
final class Keys
{
    public const array FUNCTIONS = [
        'openssl_pkey_get_private', 'openssl_get_privatekey', 'openssl_pkey_get_public', 'openssl_get_publickey', 'openssl_pkey_get_details', 'openssl_pkey_export', 'openssl_pkey_free', 'openssl_free_key',
        'openssl_sign', 'openssl_verify', 'openssl_public_encrypt', 'openssl_private_decrypt', 'openssl_private_encrypt', 'openssl_public_decrypt',
    ];

    /**
     * @param array<int, mixed> $args
     * @param \Closure(string): (string|false) $read the bytes of a file of the program
     */
    public static function call(Interpreter $interpreter, string $name, array $args, \Closure $read): mixed
    {
        foreach ($args as $key => $arg) {
            [$text, $phrase] = is_array($arg) && array_is_list($arg) && count($arg) === 2 ? $arg : [$arg, null];
            if ($text instanceof Obj && $text->class === 'OpenSSLAsymmetricKey') {
                $args[$key] = $text->props['isPrivate_'] ? openssl_pkey_get_private($text->props['text_'], $text->props['phrase_']) : openssl_pkey_get_public($text->props['text_']);
            } elseif (is_string($text) && str_starts_with($text, 'file://')) {
                $text = $read(substr($text, 7));
                $args[$key] = $phrase === null ? $text : [$text, $phrase];
            } elseif ($text instanceof Obj) {
                throw $interpreter->unsupported("{$name}() with an object of {$text->class} is not modelled");
            }
        }
        if ($name === 'openssl_sign' && ($key = openssl_pkey_get_private($args[2])) !== false && openssl_pkey_get_details($key)['type'] !== OPENSSL_KEYTYPE_RSA) {
            $interpreter->notes['openssl_sign() with a key that is not of RSA signs in another way each time'] = true;
        }
        $result = @$name(...$args);
        return $result instanceof \OpenSSLAsymmetricKey ? self::keep($result, $args) : $result;
    }

    /** @param array<int, mixed> $args */
    private static function keep(\OpenSSLAsymmetricKey $key, array $args): Obj
    {
        if (@openssl_pkey_export($key, $text)) {
            return new Obj('OpenSSLAsymmetricKey', ['text_' => $text, 'phrase_' => null, 'isPrivate_' => true]);
        }
        $details = openssl_pkey_get_details($key);
        return new Obj('OpenSSLAsymmetricKey', ['text_' => $details === false ? '' : $details['key'], 'phrase_' => null, 'isPrivate_' => false]);
    }
}
