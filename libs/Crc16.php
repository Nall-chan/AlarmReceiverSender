<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * CRC-16/ARC (Polynom 0xA001 reflektiert, Startwert 0), wie von ANSI/SIA DC-09 verwendet.
 */
class Crc16
{
    /**
     * Berechnet die Prüfsumme über die übergebenen Bytes.
     */
    public static function calculate(string $Data): int
    {
        $Crc = 0;
        $Length = strlen($Data);
        for ($i = 0; $i < $Length; $i++) {
            $Crc ^= ord($Data[$i]);
            for ($Bit = 0; $Bit < 8; $Bit++) {
                $Crc = ($Crc & 1) ? (($Crc >> 1) ^ 0xA001) : ($Crc >> 1);
            }
        }
        return $Crc;
    }

    /**
     * Liefert die Prüfsumme als vier Hex-Zeichen in Großbuchstaben.
     */
    public static function hex(string $Data): string
    {
        return sprintf('%04X', self::calculate($Data));
    }
}
