<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Verschlüsselung der VdS-2465-Telegramme.
 * Alter Stand (S2): AES-128-CBC, IV aus Nullen, der Klartext ist bereits auf ganze Blöcke aufgefüllt.
 */
class VdsCipher
{
    public const BlockSize = 16;
    public const LegacyKeyLength = 16;

    private const LegacyCipher = 'aes-128-cbc';

    /**
     * Prüft, ob die Bytes als Schlüssel für den alten Stand taugen (16 Bytes).
     */
    public static function isValidLegacyKey(string $Key): bool
    {
        return strlen($Key) === self::LegacyKeyLength;
    }

    /**
     * Verschlüsselt einen Block des alten Stands.
     *
     * @throws ProtocolException bei ungültigem Schlüssel oder falscher Länge
     */
    public static function encryptLegacy(string $Plain, string $Key): string
    {
        if (!self::isValidLegacyKey($Key)) {
            throw new ProtocolException('Key must have 16 bytes');
        }
        if (($Plain === '') || (strlen($Plain) % self::BlockSize !== 0)) {
            throw new ProtocolException('Plain text length is not a multiple of the block size');
        }
        $Result = openssl_encrypt($Plain, self::LegacyCipher, $Key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", self::BlockSize));
        if ($Result === false) {
            throw new ProtocolException('Encryption failed');
        }
        return $Result;
    }

    /**
     * Entschlüsselt einen Block des alten Stands. Ob der Schlüssel passt, zeigt erst die Prüfsumme des Telegramms.
     *
     * @throws DecryptException bei ungültigem Schlüssel oder falscher Länge
     */
    public static function decryptLegacy(string $Cipher, string $Key): string
    {
        if (!self::isValidLegacyKey($Key)) {
            throw new DecryptException('No valid key for encrypted content');
        }
        if (($Cipher === '') || (strlen($Cipher) % self::BlockSize !== 0)) {
            throw new DecryptException('Encrypted content does not consist of whole blocks');
        }
        $Result = openssl_decrypt($Cipher, self::LegacyCipher, $Key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", self::BlockSize));
        if ($Result === false) {
            throw new DecryptException('Decryption failed');
        }
        return $Result;
    }
}
