<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Ein Konto (Alarmzentrale) mit Schlüssel und Zeitfenster.
 */
class Account
{
    private const IdPattern = '/^[0-9A-F]{3,16}$/';

    /** Kontonummer, 3 bis 16 Hex-Zeichen in Großbuchstaben. */
    public string $Id;

    /** Bytes des AES-Schlüssels, leer ohne Verschlüsselung. */
    public string $Key;

    /** Erlaubte Abweichung des Zeitstempels in die Vergangenheit in Sekunden. */
    public int $WindowPast;

    /** Erlaubte Abweichung des Zeitstempels in die Zukunft in Sekunden. */
    public int $WindowFuture;

    /**
     * @param string $Id        Kontonummer (3 bis 16 Hex-Zeichen)
     * @param string $Key       Schlüssel wie eingegeben (Standard: Hex-Zeichen), leer ohne Verschlüsselung
     * @param string $KeyFormat Format des Schlüssels, siehe KeyFormat
     *
     * @throws AccountException bei ungültiger Kontonummer oder ungültigem Schlüssel
     */
    public function __construct(string $Id, string $Key = '', string $KeyFormat = KeyFormat::Hex, int $WindowPast = Timestamp::DefaultWindowPast, int $WindowFuture = Timestamp::DefaultWindowFuture)
    {
        $this->Id = self::normalizeId($Id);
        $this->Key = ($Key === '') ? '' : Crypto::keyFromString($Key, $KeyFormat);
        $this->WindowPast = $WindowPast;
        $this->WindowFuture = $WindowFuture;
    }

    /**
     * Liefert die Kontonummer in Großbuchstaben.
     *
     * @throws AccountException wenn es keine 3 bis 16 Hex-Zeichen sind
     */
    public static function normalizeId(string $Id): string
    {
        $Id = strtoupper(trim($Id));
        if (!preg_match(self::IdPattern, $Id)) {
            throw new AccountException('Account must have 3 to 16 hexadecimal characters');
        }
        return $Id;
    }

    /**
     * Gibt an, ob für das Konto ein Schlüssel hinterlegt ist.
     */
    public function isEncrypted(): bool
    {
        return $this->Key !== '';
    }

    /**
     * Prüft den Zeitstempel einer Meldung gegen das Zeitfenster des Kontos.
     */
    public function isTimestampValid(int $Time, int $Now): bool
    {
        return Timestamp::inWindow($Time, $Now, $this->WindowPast, $this->WindowFuture);
    }
}
