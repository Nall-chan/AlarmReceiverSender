<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Formate, in denen ein AES-Schlüssel eingegeben werden kann.
 */
class KeyFormat
{
    /** Jedes Zeichen ist ein Byte des Schlüssels (16, 24 oder 32 Zeichen). So rechnen pysiaalarm und Home Assistant. */
    public const Ascii = 'ascii';
    /** Je zwei Hex-Zeichen sind ein Byte des Schlüssels (32, 48 oder 64 Zeichen). So beschreibt es die Norm. */
    public const Hex = 'hex';
}

/**
 * AES-CBC nach ANSI/SIA DC-09: 128, 192 oder 256 Bit, IV aus Nullen, Auffüllen mit Füllzeichen vor den Daten.
 */
class Crypto
{
    public const BlockSize = 16;

    /** Zeichen für das Auffüllen. `|`, `[` und `]` sind laut Norm nicht erlaubt. */
    private const PadCharacters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    private const KeyLengths = [16, 24, 32];

    /**
     * Wandelt einen eingegebenen Schlüssel in die Bytes des Schlüssels um.
     *
     * @throws AccountException bei ungültigen Zeichen oder falscher Länge
     */
    public static function keyFromString(string $Key, string $Format): string
    {
        switch ($Format) {
            case KeyFormat::Ascii:
                $Bytes = $Key;
                break;
            case KeyFormat::Hex:
                if (($Key === '') || (strlen($Key) % 2 !== 0) || !ctype_xdigit($Key)) {
                    throw new AccountException('Key is not a valid hexadecimal string');
                }
                $Bytes = hex2bin($Key);
                break;
            default:
                throw new AccountException('Unknown key format');
        }
        if (!self::isValidKey($Bytes)) {
            throw new AccountException('Key must have 16, 24 or 32 bytes');
        }
        return $Bytes;
    }

    /**
     * Prüft, ob die Bytes als AES-Schlüssel taugen (16, 24 oder 32 Bytes).
     */
    public static function isValidKey(string $KeyBytes): bool
    {
        return in_array(strlen($KeyBytes), self::KeyLengths, true);
    }

    /**
     * Verschlüsselt den Klartext und liefert Hex-Zeichen in Großbuchstaben.
     * Der Klartext muss bereits ein Vielfaches von 16 Bytes lang sein (siehe pad()).
     *
     * @throws ProtocolException bei ungültigem Schlüssel oder falscher Länge
     */
    public static function encrypt(string $Plain, string $KeyBytes): string
    {
        if (($Plain === '') || (strlen($Plain) % self::BlockSize !== 0)) {
            throw new ProtocolException('Plain text length is not a multiple of the block size');
        }
        $Result = openssl_encrypt($Plain, self::cipher($KeyBytes), $KeyBytes, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, self::iv());
        if ($Result === false) {
            throw new ProtocolException('Encryption failed');
        }
        return strtoupper(bin2hex($Result));
    }

    /**
     * Entschlüsselt Hex-Zeichen und liefert den Klartext samt Füllzeichen.
     *
     * @throws DecryptException bei ungültigem Schlüssel oder defekten Daten
     */
    public static function decrypt(string $Hex, string $KeyBytes): string
    {
        if (!self::isValidKey($KeyBytes)) {
            throw new DecryptException('No valid key for encrypted content');
        }
        if (($Hex === '') || (strlen($Hex) % (self::BlockSize * 2) !== 0) || !ctype_xdigit($Hex)) {
            throw new DecryptException('Encrypted content is not a hexadecimal string of whole blocks');
        }
        $Result = openssl_decrypt(hex2bin($Hex), self::cipher($KeyBytes), $KeyBytes, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, self::iv());
        if ($Result === false) {
            throw new DecryptException('Decryption failed');
        }
        return $Result;
    }

    /**
     * Stellt dem Inhalt zufällige Füllzeichen und das Trennzeichen `|` voran, sodass die Länge ein Vielfaches von 16 ist.
     * Es werden immer 1 bis 16 Füllzeichen eingefügt.
     */
    public static function pad(string $Content): string
    {
        $Content = '|' . $Content;
        $Count = self::BlockSize - (strlen($Content) % self::BlockSize);
        $Pad = '';
        $Max = strlen(self::PadCharacters) - 1;
        for ($i = 0; $i < $Count; $i++) {
            $Pad .= self::PadCharacters[random_int(0, $Max)];
        }
        return $Pad . $Content;
    }

    private static function cipher(string $KeyBytes): string
    {
        if (!self::isValidKey($KeyBytes)) {
            throw new ProtocolException('Key must have 16, 24 or 32 bytes');
        }
        return 'aes-' . (strlen($KeyBytes) * 8) . '-cbc';
    }

    private static function iv(): string
    {
        return str_repeat("\0", self::BlockSize);
    }
}
