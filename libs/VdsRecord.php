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
    /** Wahr bei Meldungen nach VdS 2465-3 (VdS-SecurIP): 15 Datenbytes, Adresse mit 2 Bytes, ohne Adresszusatz. */
    public bool $Extended = false;
    /** Nur VdS-SecurIP: fortlaufender Ereigniszähler des Geräts */
    public int $EventCounter = 0;
    /** Nur VdS-SecurIP: Meldepunktnummer als 10 Hex-Zeichen (erstes Byte = GMA-Nummer der Quelle), ohne Angabe Nullen */
    public string $PointNumber = '0000000000';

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
     * Meldung nach VdS 2465-3 (VdS-SecurIP). `$Device` ist hier die GMA-Nummer (0 = das Übertragungsgerät selbst).
     */
    public static function extended(int $MessageType, int $Address = 0, int $Area = 0, int $Device = 0, int $AddressExtension = VdsAddressExtension::Input, int $EventCounter = 0, string $PointNumber = '0000000000'): self
    {
        $Message = new self($MessageType, 0, 0, 0, 0, $AddressExtension);
        $Message->Extended = true;
        $Message->Address = $Address & 0xFFFF;
        $Message->Area = $Area & 0xFF;
        $Message->Device = $Device & 0xFF;
        $Message->EventCounter = $EventCounter & 0xFFFFFFFF;
        $Message->PointNumber = strtoupper(str_pad(substr($PointNumber, 0, 10), 10, '0', STR_PAD_LEFT));
        return $Message;
    }

    /**
     * Schaltbefehl bzw. Zustand eines Schaltausgangs: Adresse = Nummer des Ausgangs, Adresserweiterung 02H,
     * Meldungsart 00H für Ein und 80H für Aus.
     *
     * @param bool $Extended Aufbau nach VdS 2465-3 (VdS-SecurIP)
     */
    public static function output(int $Number, bool $On, bool $Extended = false): self
    {
        $Type = $On ? 0 : self::RestoreFlag;
        return $Extended ? self::extended($Type, $Number, 0, 0, VdsAddressExtension::Output) : new self($Type, $Number, 0, 0, 0, VdsAddressExtension::Output);
    }

    /**
     * Wahr, wenn der Satz einen Schaltausgang betrifft (unteres Halbbyte der Adresserweiterung, das obere ist ein Adress-Offset).
     */
    public function isOutput(): bool
    {
        return ($this->AddressExtension & 0x0F) === VdsAddressExtension::Output;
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
        if ($Message->Extended && ($Type === VdsRecordType::Status)) {
            // VdS 2465-3, Status: wie die Meldung, aber ohne Ereigniszähler
            return new self($Type, pack('CCnCC', $Message->Device, $Message->Area, $Message->Address, $Message->AddressExtension, $Message->MessageType) . (string) hex2bin($Message->PointNumber));
        }
        if ($Message->Extended) {
            // VdS 2465-3: GMA-Nummer, Bereich, Adresse (2), Adresserweiterung, Meldungsart, Ereigniszähler (4), Meldepunktnummer (5)
            return new self($Type, pack('CCnCCN', $Message->Device, $Message->Area, $Message->Address, $Message->AddressExtension, $Message->MessageType, $Message->EventCounter) . (string) hex2bin($Message->PointNumber));
        }
        return new self($Type, pack('C5', ($Message->Device << 4) | $Message->Area, $Message->Address, $Message->AddressSuffix, $Message->AddressExtension, $Message->MessageType));
    }

    /**
     * Quittung auf einen Meldungssatz: gleicher Inhalt, Typ 03H.
     * Bei VdS-SecurIP steht vor dem gespiegelten Inhalt ein Rückmeldecode (`$Code`, siehe VdsAckCode).
     */
    public static function acknowledge(self $Message, ?int $Code = null): self
    {
        return new self(VdsRecordType::Acknowledge, (($Code !== null) ? chr($Code & 0xFF) : '') . $Message->Data);
    }

    /**
     * Abfrage (Satz 10H) des Zustands einer Adresse: Die Gegenstelle antwortet mit dem Satz 20H.
     * Alter Stand: Gerät/Bereich, Adresse, Adresszusatz, Adresserweiterung, Abfragetyp.
     * VdS 2465-3: GMA-Nummer, Bereich, Adresse (2), Adresserweiterung, Meldepunktnummer (5), Abfragetyp.
     */
    public static function statusQuery(VdsMessage $Target, int $QueryType = VdsRecordType::Status): self
    {
        if ($Target->Extended) {
            return new self(VdsRecordType::Query, pack('CCnC', $Target->Device, $Target->Area, $Target->Address, $Target->AddressExtension) . (string) hex2bin($Target->PointNumber) . chr($QueryType & 0xFF));
        }
        return new self(VdsRecordType::Query, pack('C5', ($Target->Device << 4) | $Target->Area, $Target->Address, $Target->AddressSuffix, $Target->AddressExtension, $QueryType & 0xFF));
    }

    /**
     * Liest das Ziel einer Zustandsabfrage (Satz 10H mit Abfragetyp 20H); null bei anderen Abfragen.
     */
    public function toStatusQuery(): ?VdsMessage
    {
        $Length = strlen($this->Data);
        if (($this->Type !== VdsRecordType::Query) || ($Length < 5) || (ord($this->Data[$Length - 1]) !== VdsRecordType::Status)) {
            return null;
        }
        if ($Length === 11) {
            $Fields = unpack('CDevice/CArea/nAddress/CExtension', $this->Data);
            return VdsMessage::extended(0, $Fields['Address'], $Fields['Area'], $Fields['Device'], $Fields['Extension'], 0, bin2hex(substr($this->Data, 5, 5)));
        }
        if ($Length !== 5) {
            return null;
        }
        $Bytes = array_values(unpack('C*', $this->Data));
        return new VdsMessage(0, $Bytes[1], $Bytes[0] & 0x0F, $Bytes[0] >> 4, $Bytes[2], $Bytes[3]);
    }

    /**
     * Fehlersatz (11H): Gerät bzw. GMA-Nummer und Fehlercode.
     */
    public static function error(int $Code, int $Device = 0): self
    {
        return new self(VdsRecordType::Error, chr($Device & 0xFF) . chr($Code & 0xFF));
    }

    /**
     * Fehlercode eines Fehlersatzes (11H) oder null.
     */
    public function errorCode(): ?int
    {
        return (($this->Type === VdsRecordType::Error) && (strlen($this->Data) >= 2)) ? ord($this->Data[1]) : null;
    }

    /**
     * Blockstatus (26H, oder 24H nur mit Meldelinien) in der kompakten Form, wie ihn ein Gerät an seine Meldungen anhängt (aus einem Mitschnitt, nicht aus der Richtlinie):
     * drei Bytes Kopf, danach je Gruppe Adresserweiterung, Anzahl Bytes und ein Bitfeld. Bit 0 des ersten Bytes ist die Adresse 1,
     * ein gelöschtes Bit bedeutet ausgelöst bzw. eingeschaltet.
     *
     * @return array<int, array<int, bool>>|null Adresserweiterung => [Adresse => aktiv] oder null, wenn der Satz diesen Aufbau nicht hat
     */
    public function toBlockStatus(): ?array
    {
        $Length = strlen($this->Data);
        if ($Length < 5) {
            return null;
        }
        $Groups = [];
        if ($this->Type === VdsRecordType::BlockStatusLegacy) {
            // Satz 24H: nur die Meldelinien, nach vier Bytes Kopf folgt direkt das Bitfeld (aus einem Mitschnitt).
            for ($Index = 0; $Index < ($Length - 4) * 8; $Index++) {
                $Groups[VdsAddressExtension::Input][$Index + 1] = (ord($this->Data[4 + intdiv($Index, 8)]) & (1 << ($Index % 8))) === 0;
            }
            return $Groups;
        }
        if ($this->Type !== VdsRecordType::BlockStatus) {
            return null;
        }
        $Offset = 3;
        while ($Offset < $Length) {
            if ($Offset + 2 > $Length) {
                return null;
            }
            $Extension = ord($this->Data[$Offset]);
            $Count = ord($this->Data[$Offset + 1]);
            $Offset += 2;
            if (($Count === 0) || ($Offset + $Count > $Length)) {
                return null;
            }
            for ($Index = 0; $Index < $Count * 8; $Index++) {
                $Groups[$Extension][$Index + 1] = (ord($this->Data[$Offset + intdiv($Index, 8)]) & (1 << ($Index % 8))) === 0;
            }
            $Offset += $Count;
        }
        return $Groups;
    }

    /**
     * Rückmeldecode einer Quittung (03H): bei VdS 2465-3 das erste Byte, im alten Stand immer 0 (es gibt nur die positive Quittung).
     */
    public function acknowledgeCode(): int
    {
        return (($this->Type === VdsRecordType::Acknowledge) && (strlen($this->Data) === 16)) ? ord($this->Data[0]) : VdsAckCode::Positive;
    }

    /**
     * Datum und Uhrzeit nach VdS 2465-3: wie dateTime, aber immer UTC und danach der Zeitversatz der Ortszeit in Minuten (2 Bytes, Zweierkomplement).
     */
    public static function dateTimeUtc(int $Timestamp, int $OffsetMinutes = 0): self
    {
        return new self(VdsRecordType::DateTime, self::dateTime($Timestamp, new \DateTimeZone('UTC'))->Data . pack('n', $OffsetMinutes & 0xFFFF));
    }

    /**
     * Geräteidentifikation nach VdS 2465-3: GMA-Nummer, danach Seriennummer, Hersteller, Gerätetyp und Firmware je mit Längenbyte (höchstens 32 Zeichen).
     */
    public static function deviceId(int $Device, string $Serial, string $Manufacturer, string $Model, string $Firmware): self
    {
        $Data = chr($Device & 0xFF);
        foreach ([$Serial, $Manufacturer, $Model, $Firmware] as $Text) {
            $Bytes = substr(mb_convert_encoding($Text, 'ISO-8859-1', 'UTF-8'), 0, 32);
            $Data .= chr(strlen($Bytes)) . $Bytes;
        }
        return new self(VdsRecordType::DeviceId, $Data);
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

    /**
     * Transportdienstkennung. VdS-SecurIP nennt zusätzlich den Verbindungsweg (1 Erstweg, 2 Zweitweg) und die Verbindungsart (0 bedarfsgesteuert, 1 stehend).
     */
    public static function transportService(int $Service, ?int $Path = null, int $Kind = 1): self
    {
        return new self(VdsRecordType::TransportService, chr($Service & 0xFF) . (($Path !== null) ? chr($Path & 0xFF) . chr($Kind & 0xFF) : ''));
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
     * Sätze mit 15 Datenbytes (Quittung: 16, mit Rückmeldecode vorn) sind Meldungen nach VdS 2465-3.
     *
     * @throws FrameFormatException wenn der Satz kein Meldungssatz ist oder die Länge nicht passt
     */
    public function toMessage(): VdsMessage
    {
        $Length = strlen($this->Data);
        $Extended = ($this->Type === VdsRecordType::Acknowledge) ? 16 : 15;
        if ($this->isMessageLayout() && ($Length === $Extended)) {
            $Fields = unpack('CDevice/CArea/nAddress/CExtension/CType/NCounter', substr($this->Data, $Length - 15));
            return VdsMessage::extended($Fields['Type'], $Fields['Address'], $Fields['Area'], $Fields['Device'], $Fields['Extension'], $Fields['Counter'], bin2hex(substr($this->Data, -5)));
        }
        if (($this->Type === VdsRecordType::Status) && ($Length === 11)) {
            // VdS 2465-3, Status: ohne Ereigniszähler
            $Fields = unpack('CDevice/CArea/nAddress/CExtension/CType', $this->Data);
            return VdsMessage::extended($Fields['Type'], $Fields['Address'], $Fields['Area'], $Fields['Device'], $Fields['Extension'], 0, bin2hex(substr($this->Data, -5)));
        }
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
     * Liest die Geräteidentifikation (Satz 57H) nach VdS 2465-3.
     *
     * @return array{Device: int, Serial: string, Manufacturer: string, Model: string, Firmware: string}|null null, wenn der Aufbau nicht passt
     */
    public function toDeviceId(): ?array
    {
        if ($this->Data === '') {
            return null;
        }
        $Result = ['Device' => ord($this->Data[0])];
        $Offset = 1;
        foreach (['Serial', 'Manufacturer', 'Model', 'Firmware'] as $Name) {
            if ($Offset >= strlen($this->Data)) {
                return null;
            }
            $Length = ord($this->Data[$Offset]);
            if ($Offset + 1 + $Length > strlen($this->Data)) {
                return null;
            }
            $Result[$Name] = trim(mb_convert_encoding(substr($this->Data, $Offset + 1, $Length), 'UTF-8', 'ISO-8859-1'), " \0");
            $Offset += 1 + $Length;
        }
        return $Result;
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
     * Angaben mit 9 Bytes (VdS 2465-3, mit Zeitversatz) sind immer UTC.
     *
     * @param \DateTimeZone|null $Zone Zeitzone der Angabe, ohne Angabe die Zeitzone von PHP
     *
     * @return int|null null, wenn die Angabe kein gültiges Datum ist
     */
    public function toTimestamp(?\DateTimeZone $Zone = null): ?int
    {
        $Length = strlen($this->Data);
        if ($Length === 9) {
            $Zone = new \DateTimeZone('UTC');
        } elseif (($Length !== 6) && ($Length !== 7)) {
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
