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
    /** Länge von INIT_KEY und MASTER_KEY (VdS-SecurIP) */
    public const MasterKeyLength = 32;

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

    /**
     * Schlüssellänge in Bytes zur Verschlüsselungsart von VdS-SecurIP (0, wenn unbekannt).
     */
    public static function keyLength(int $Encryption): int
    {
        return match ($Encryption) {
            VdsEncryption::Aes128 => 16,
            VdsEncryption::Aes256 => 32,
            default               => 0
        };
    }

    /**
     * VdS-SecurIP: Erzeugt den Prä-IV (Datum und Uhrzeit in UTC, danach 9 zufällige Bytes).
     */
    public static function preIv(int $Timestamp): string
    {
        $Date = (new \DateTimeImmutable('@' . $Timestamp))->setTimezone(new \DateTimeZone('UTC'));
        $Year = (int) $Date->format('Y');
        return pack('C7', $Year % 100, intdiv($Year, 100), (int) $Date->format('n'), (int) $Date->format('j'), (int) $Date->format('G'), (int) $Date->format('i'), (int) $Date->format('s')) . random_bytes(9);
    }

    /**
     * VdS-SecurIP: Bildet aus dem Prä-IV den ersten IV (ein Block AES-256 mit MASTER_KEY bzw. INIT_KEY).
     *
     * @throws ProtocolException bei falscher Länge
     */
    public static function initialVector(string $PreIv, string $Key): string
    {
        if ((strlen($PreIv) !== self::BlockSize) || (strlen($Key) !== self::MasterKeyLength)) {
            throw new ProtocolException('Pre-IV needs 16 bytes and a key with 32 bytes');
        }
        $Result = openssl_encrypt($PreIv, 'aes-256-ecb', $Key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        if ($Result === false) {
            throw new ProtocolException('Encryption failed');
        }
        return $Result;
    }

    /**
     * VdS-SecurIP: Verschlüsselt ganze Blöcke im CBC-Modus mit dem angegebenen IV. Die Schlüssellänge wählt AES-128 oder AES-256.
     *
     * @throws ProtocolException bei ungültigem Schlüssel oder falscher Länge
     */
    public static function encryptCbc(string $Plain, string $Key, string $Iv): string
    {
        $Result = openssl_encrypt($Plain, self::cbcCipher($Plain, $Key, $Iv), $Key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $Iv);
        if ($Result === false) {
            throw new ProtocolException('Encryption failed');
        }
        return $Result;
    }

    /**
     * VdS-SecurIP: Entschlüsselt ganze Blöcke im CBC-Modus. Ob der Schlüssel passt, zeigt erst die Prüfsumme des Telegramms.
     *
     * @throws ProtocolException bei ungültigem Schlüssel oder falscher Länge
     */
    public static function decryptCbc(string $Cipher, string $Key, string $Iv): string
    {
        $Result = openssl_decrypt($Cipher, self::cbcCipher($Cipher, $Key, $Iv), $Key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $Iv);
        if ($Result === false) {
            throw new DecryptException('Decryption failed');
        }
        return $Result;
    }

    /**
     * VdS-SecurIP: Darstellung des INIT_KEY zum Eintippen am Gerät:
     * Schlüssel als Hex vom niederwertigsten zum höchstwertigen Byte, danach die Prüfsumme (RFC 1071) über diese Bytes.
     */
    public static function formatInitKey(string $Key): string
    {
        if (strlen($Key) !== self::MasterKeyLength) {
            throw new ProtocolException('Key must have 32 bytes');
        }
        $Shown = strrev($Key);
        return strtoupper(bin2hex($Shown) . sprintf('%04x', VdsChecksum::calculate($Shown)));
    }

    /**
     * VdS-SecurIP: Liest einen INIT_KEY in der Darstellung von formatInitKey.
     *
     * @throws ProtocolException bei falscher Länge, fremden Zeichen oder falscher Prüfsumme
     */
    public static function parseInitKey(string $Text): string
    {
        $Text = preg_replace('/[\s\-:]/', '', $Text);
        if (!preg_match('/^[0-9a-fA-F]{68}$/', (string) $Text)) {
            throw new ProtocolException('INIT_KEY needs 64 hexadecimal characters and 4 characters checksum');
        }
        $Shown = hex2bin(substr($Text, 0, 64));
        if (VdsChecksum::calculate($Shown) !== hexdec(substr($Text, 64))) {
            throw new ProtocolException('INIT_KEY checksum is wrong');
        }
        return strrev($Shown);
    }

    /**
     * @throws ProtocolException bei ungültigem Schlüssel, IV oder falscher Länge
     */
    private static function cbcCipher(string $Data, string $Key, string $Iv): string
    {
        if (($Data === '') || (strlen($Data) % self::BlockSize !== 0)) {
            throw new ProtocolException('Content does not consist of whole blocks');
        }
        if (strlen($Iv) !== self::BlockSize) {
            throw new ProtocolException('IV must have 16 bytes');
        }
        return match (strlen($Key)) {
            16      => 'aes-128-cbc',
            32      => 'aes-256-cbc',
            default => throw new ProtocolException('Key must have 16 or 32 bytes')
        };
    }
}
