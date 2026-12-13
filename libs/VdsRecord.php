<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Inhalt eines Meldungssatzes (Typ 02H, 03H, 04H, 20H) nach VdS 2465 Teil 1.
 */
class VdsMessage
{
    /** Bit 7 der Meldungsart: zurückgesetzt, aus bzw. unscharf. */
    public const RestoreFlag = 0x80;

    /** Gerätenummer, 0 = Übertragungsgerät, ab 1 die angeschlossenen Zentralen. */
    public int $Device = 0;
    public int $Area = 0;
    /** Adresse, z. B. Meldergruppe; 0 = die ganze Zentrale. */
    public int $Address = 0;
    /** Adresszusatz, z. B. einzelner Melder; 0 = die ganze Adresse. */
    public int $AddressSuffix = 0;
    public int $AddressExtension = VdsAddressExtension::Input;
    /** Meldungsart samt Bit 7. */
    public int $MessageType = 0;

    public function __construct(int $MessageType = 0, int $Address = 0, int $Area = 0, int $Device = 0, int $AddressSuffix = 0, int $AddressExtension = VdsAddressExtension::Input)
    {
        $this->MessageType = $MessageType & 0xFF;
        $this->Address = $Address & 0xFF;
        $this->Area = $Area & 0x0F;
        $this->Device = $Device & 0x0F;
        $this->AddressSuffix = $AddressSuffix & 0xFF;
        $this->AddressExtension = $AddressExtension & 0xFF;
    }

    /**
     * Meldungsart ohne Bit 7.
     */
    public function kind(): int
    {
        return $this->MessageType & ~self::RestoreFlag & 0xFF;
    }

    /**
     * Wahr, wenn die Meldung einen Zustand zurücksetzt (Bit 7 der Meldungsart).
     */
    public function isRestore(): bool
    {
        return ($this->MessageType & self::RestoreFlag) !== 0;
    }
}

/**
 * Ein Satz der Nutzdaten: Länge der Daten (1), Typ (1), Daten.
 */
class VdsRecord
{
    public const MaxDataLength = 255;
    public const MaxIdentDigits = 12;

    private const UnusedDigit = 0x0F;

    public int $Type;
    public string $Data;

    public function __construct(int $Type, string $Data = '')
    {
        if (strlen($Data) > self::MaxDataLength) {
            throw new ProtocolException('Record data is longer than 255 bytes');
        }
        $this->Type = $Type & 0xFF;
        $this->Data = $Data;
    }

    /**
     * Meldungssatz; mit `$Type` auch Quittung (03H), Meldung ohne Quittung (04H) oder Status (20H).
     */
    public static function message(VdsMessage $Message, int $Type = VdsRecordType::Message): self
    {
        return new self($Type, pack('C5', ($Message->Device << 4) | $Message->Area, $Message->Address, $Message->AddressSuffix, $Message->AddressExtension, $Message->MessageType));
    }

    /**
     * Quittung auf einen Meldungssatz: gleicher Inhalt, Typ 03H.
     */
    public static function acknowledge(self $Message): self
    {
        return new self(VdsRecordType::Acknowledge, $Message->Data);
    }

    public static function testMessage(): self
    {
        return new self(VdsRecordType::TestMessage);
    }

    public static function testAcknowledge(): self
    {
        return new self(VdsRecordType::TestAcknowledge);
    }

    /**
     * Datum und Uhrzeit mit Sekunden: Jahr (zwei Stellen), Jahrhundert, Monat, Tag, Stunde, Minute, Sekunde.
     *
     * @param \DateTimeZone|null $Zone Zeitzone der Angabe, ohne Angabe die Zeitzone von PHP
     */
    public static function dateTime(int $Timestamp, ?\DateTimeZone $Zone = null): self
    {
        $Date = (new \DateTimeImmutable('@' . $Timestamp))->setTimezone($Zone ?? new \DateTimeZone(date_default_timezone_get()));
        $Year = (int) $Date->format('Y');
        return new self(VdsRecordType::DateTime, pack('C7', $Year % 100, intdiv($Year, 100), (int) $Date->format('n'), (int) $Date->format('j'), (int) $Date->format('G'), (int) $Date->format('i'), (int) $Date->format('s')));
    }

    /**
     * Zeichenfolge; auf der Leitung ISO-8859-1.
     *
     * @param string $Text Text in UTF-8
     */
    public static function text(string $Text): self
    {
        return new self(VdsRecordType::Text, mb_convert_encoding($Text, 'ISO-8859-1', 'UTF-8'));
    }

    /**
     * Identnummer: bis zu 12 Ziffern, je Byte zwei Ziffern, die erste im unteren Halbbyte, unbenutzte Stelle FH.
     *
     * @throws ProtocolException wenn die Identnummer keine Ziffernfolge mit 1 bis 12 Stellen ist
     */
    public static function identNumber(string $IdentNumber): self
    {
        if (($IdentNumber === '') || (strlen($IdentNumber) > self::MaxIdentDigits) || !ctype_digit($IdentNumber)) {
            throw new ProtocolException('Ident number must have 1 to 12 digits');
        }
        $Data = '';
        foreach (str_split($IdentNumber, 2) as $Pair) {
            $High = isset($Pair[1]) ? (int) $Pair[1] : self::UnusedDigit;
            $Data .= chr(($High << 4) | (int) $Pair[0]);
        }
        return new self(VdsRecordType::IdentNumber, $Data);
    }

    public static function transportService(int $Service): self
    {
        return new self(VdsRecordType::TransportService, chr($Service & 0xFF));
    }

    /**
     * Satz „Verbindung wird nicht mehr benötigt“.
     */
    public static function disconnect(): self
    {
        return new self(VdsRecordType::Disconnect);
    }

    /**
     * Wahr bei den Satztypen mit dem Aufbau eines Meldungssatzes.
     */
    public function isMessageLayout(): bool
    {
        return in_array($this->Type, [VdsRecordType::Message, VdsRecordType::Acknowledge, VdsRecordType::MessageNoAck, VdsRecordType::Status], true);
    }

    /**
     * Liest den Inhalt eines Meldungssatzes. Sätze mit 4 Datenbytes (ohne Adresserweiterung) gelten als Eingang.
     *
     * @throws FrameFormatException wenn der Satz kein Meldungssatz ist oder die Länge nicht passt
     */
    public function toMessage(): VdsMessage
    {
        $Length = strlen($this->Data);
        if (!$this->isMessageLayout() || (($Length !== 4) && ($Length !== 5))) {
            throw new FrameFormatException('Record is not a valid message record');
        }
        $Bytes = array_values(unpack('C*', $this->Data));
        if ($Length === 4) {
            return new VdsMessage($Bytes[3], $Bytes[1], $Bytes[0] & 0x0F, $Bytes[0] >> 4, $Bytes[2]);
        }
        return new VdsMessage($Bytes[4], $Bytes[1], $Bytes[0] & 0x0F, $Bytes[0] >> 4, $Bytes[2], $Bytes[3]);
    }

    /**
     * Liest die Identnummer als Ziffernfolge; unbenutzte Stellen entfallen.
     */
    public function toIdentNumber(): string
    {
        $IdentNumber = '';
        foreach (unpack('C*', $this->Data) as $Byte) {
            foreach ([$Byte & 0x0F, $Byte >> 4] as $Digit) {
                if ($Digit <= 9) {
                    $IdentNumber .= $Digit;
                }
            }
        }
        return $IdentNumber;
    }

    /**
     * Liest Datum und Uhrzeit (6 Bytes ohne, 7 Bytes mit Sekunden) als Unix-Zeitstempel.
     *
     * @param \DateTimeZone|null $Zone Zeitzone der Angabe, ohne Angabe die Zeitzone von PHP
     *
     * @return int|null null, wenn die Angabe kein gültiges Datum ist
     */
    public function toTimestamp(?\DateTimeZone $Zone = null): ?int
    {
        $Length = strlen($this->Data);
        if (($Length !== 6) && ($Length !== 7)) {
            return null;
        }
        $Bytes = array_values(unpack('C*', $this->Data));
        $Year = $Bytes[1] * 100 + $Bytes[0];
        $Second = $Bytes[6] ?? 0;
        if (!checkdate($Bytes[2], $Bytes[3], $Year) || ($Bytes[4] > 23) || ($Bytes[5] > 59) || ($Second > 59)) {
            return null;
        }
        $Date = (new \DateTimeImmutable('now', $Zone ?? new \DateTimeZone(date_default_timezone_get())))
            ->setDate($Year, $Bytes[2], $Bytes[3])
            ->setTime($Bytes[4], $Bytes[5], $Second);
        return $Date->getTimestamp();
    }

    /**
     * Liest die Gerätemerkmale (Satz 59H): nach der Gerätenummer je Merkmal Länge (1), Art (1), Index (1) und Text.
     * Arten: 0 MAC-Adresse, 1 IMEI, 2 Nummer der SIM-Karte, 3 Rufnummer, FFH herstellerspezifisch; der Index nennt den Übertragungsweg.
     * Der Aufbau ist aus einer offenen Implementierung und einem Mitschnitt nachvollzogen.
     *
     * @return array<int, array{Type: int, Index: int, Text: string}> leer, wenn der Aufbau nicht passt
     */
    public function toFeatures(): array
    {
        $Features = [];
        $Offset = 1;
        $End = strlen($this->Data);
        while ($Offset < $End) {
            $Length = ord($this->Data[$Offset]);
            if (($Length < 2) || ($Offset + 1 + $Length > $End)) {
                return [];
            }
            $Features[] = [
                'Type'  => ord($this->Data[$Offset + 1]),
                'Index' => ord($this->Data[$Offset + 2]),
                'Text'  => trim(mb_convert_encoding(substr($this->Data, $Offset + 3, $Length - 2), 'UTF-8', 'ISO-8859-1'), " \0")
            ];
            $Offset += 1 + $Length;
        }
        return $Features;
    }

    /**
     * Liest die Daten als Text (ISO-8859-1) und liefert UTF-8.
     */
    public function toText(): string
    {
        return trim(mb_convert_encoding($this->Data, 'UTF-8', 'ISO-8859-1'), " \0");
    }
}
