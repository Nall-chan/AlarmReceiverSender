<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Prüfsumme der VdS-2465-Telegramme: Einerkomplement der 16-Bit-Einerkomplement-Summe (wie RFC 1071).
 */
class VdsChecksum
{
    /**
     * Berechnet die Prüfsumme über die Daten. Die Daten werden als 16-Bit-Worte (höherwertiges Byte zuerst)
     * summiert, bei ungerader Länge zählt ein Nullbyte am Ende mit.
     */
    public static function calculate(string $Data): int
    {
        if (strlen($Data) % 2 !== 0) {
            $Data .= "\0";
        }
        $Sum = 0;
        foreach (unpack('n*', $Data) as $Word) {
            $Sum += $Word;
            if ($Sum > 0xFFFF) {
                // Übertrag wieder unten addieren
                $Sum = ($Sum & 0xFFFF) + 1;
            }
        }
        return ~$Sum & 0xFFFF;
    }
}
