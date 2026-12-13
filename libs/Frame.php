<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Typen eines DC-09-Rahmens.
 */
class MessageType
{
    public const SiaDcs = 'SIA-DCS';
    public const AdmCid = 'ADM-CID';
    /** Meldung nach VdS 2465 (kommt vom VdS 2465 Receiver, nicht in einem DC-09-Rahmen). */
    public const Vds = 'VDS';
    /** Lebenszeichen (Supervision), im Rahmen `NULL`. */
    public const Supervision = 'NULL';
    public const Ack = 'ACK';
    public const Nak = 'NAK';
    public const Duh = 'DUH';
    public const Rsp = 'RSP';

    /** Typen, die eine Zentrale sendet. */
    public const Events = [self::SiaDcs, self::AdmCid, self::Supervision];

    /** Typen, mit denen ein Empfänger antwortet. */
    public const Responses = [self::Ack, self::Nak, self::Duh, self::Rsp];
}

/**
 * Ein empfangener DC-09-Rahmen.
 *
 * Ablauf: `Frame::parse()` liest den Kopf (ohne Schlüssel), danach liefert `decode()` mit dem Schlüssel
 * des Kontos die Nutzlast, die Zusatzdaten und den Zeitstempel.
 */
class Frame
{
    private const HeaderPattern = '/^([0-9A-Fa-f]{4})([0-9A-Fa-f]{4})(("(\*?)(SIA-DCS|ADM-CID|NULL|ACK|NAK|DUH|RSP)")(\d{4})(?:R([0-9A-Fa-f]{1,6}))?L([0-9A-Fa-f]{1,6}?)(?:#([0-9A-Fa-f]{3,16})|A0)?\[(.*))$/s';
    private const ContentPattern = '/^([^\[\]]*)\]((?:\[[^\[\]]*\])*)(?:_([0-9:,\-]+))?$/';
    /** Entschlüsselter Inhalt nach den Füllzeichen: Nutzlast (mit oder ohne Konto), Zusatzdaten, Zeitstempel; Texte auch in ISO-8859-1 */
    private const PaddedContentPattern = '/^(?:#[0-9A-Fa-f]{3,16}\|[^\[\]\x00-\x1F]*|[^\[\]|\x00-\x1F]*)\](?:\[[^\[\]\x00-\x1F]*\])*(?:_[0-9:,\-]+)?$/';
    private const DataPattern = '/^(?:#([0-9A-Fa-f]{3,16}))?\|?(.*)$/s';

    /** Teil des Rahmens, über den Prüfsumme und Länge gebildet werden (ab dem ersten Anführungszeichen). */
    public string $Body = '';

    /** Empfangene Prüfsumme (vier Hex-Zeichen, Großbuchstaben). */
    public string $Crc = '';

    /** Empfangene Länge. */
    public int $Length = 0;

    /** Typ, siehe MessageType. */
    public string $Type = '';

    /** Der Inhalt ist verschlüsselt (`*` vor dem Typ). */
    public bool $Encrypted = false;

    /** Sequenznummer, vier Ziffern. */
    public string $Sequence = '';

    /** Nummer des Empfängers ohne `R`, leer wenn nicht enthalten. */
    public string $Receiver = '';

    /** Nummer der Linie (Account-Präfix) ohne `L`. */
    public string $Line = '';

    /** Kontonummer in Großbuchstaben. Steht sie nicht im Kopf, wird sie bei `decode()` aus der Nutzlast gelesen. */
    public string $Account = '';

    /** Inhalt hinter `[`, wie empfangen (bei Verschlüsselung Hex-Zeichen). */
    public string $Content = '';

    /** `decode()` wurde erfolgreich ausgeführt. */
    public bool $Decoded = false;

    /** @var string Entschlüsselter Inhalt mit Füllzeichen (nur bei verschlüsselten Rahmen, für die Diagnose) */
    public string $Plain = '';

    /** Nutzlast zwischen `[` und `]` ohne Kontonummer. */
    public string $Data = '';

    /** Zusatzdaten als Liste aus `['Id' => 'M', 'Value' => '0026B9E4268B']`. */
    public array $ExtendedData = [];

    /** Zeitstempel als Unix-Zeit, null wenn keiner enthalten oder ungültig. */
    public ?int $Timestamp = null;

    /**
     * Ereignisse der Nutzlast, leer bei Lebenszeichen und Antworten.
     *
     * @var Event[]
     */
    public array $Events = [];

    /**
     * Liest den Kopf eines Rahmens. LF, CR und Leerzeichen am Rand werden entfernt.
     *
     * @throws FrameFormatException wenn es kein DC-09-Rahmen ist
     */
    public static function parse(string $Line): self
    {
        $Line = trim($Line);
        if (!preg_match(self::HeaderPattern, $Line, $Parts)) {
            throw new FrameFormatException('Not a DC-09 frame');
        }
        $Frame = new self();
        $Frame->Crc = strtoupper($Parts[1]);
        $Frame->Length = (int) hexdec($Parts[2]);
        $Frame->Body = $Parts[3];
        $Frame->Encrypted = $Parts[5] === '*';
        $Frame->Type = $Parts[6];
        $Frame->Sequence = $Parts[7];
        $Frame->Receiver = strtoupper($Parts[8]);
        $Frame->Line = strtoupper($Parts[9]);
        $Frame->Account = strtoupper($Parts[10]);
        $Frame->Content = $Parts[11];
        return $Frame;
    }

    /**
     * Prüft die empfangene Prüfsumme.
     */
    public function isCrcValid(): bool
    {
        return $this->Crc === Crc16::hex($this->Body);
    }

    /**
     * Prüft die empfangene Länge.
     */
    public function isLengthValid(): bool
    {
        return $this->Length === strlen($this->Body);
    }

    /**
     * Gibt an, ob der Rahmen die Antwort eines Empfängers ist.
     */
    public function isResponse(): bool
    {
        return in_array($this->Type, MessageType::Responses, true);
    }

    /**
     * Entschlüsselt (falls nötig) und zerlegt den Inhalt.
     *
     * @param string $KeyBytes Bytes des AES-Schlüssels, leer bei unverschlüsselten Rahmen
     *
     * @throws DecryptException     wenn der Inhalt nicht entschlüsselt werden kann
     * @throws FrameFormatException wenn der Inhalt nicht dem erwarteten Aufbau entspricht
     */
    public function decode(string $KeyBytes = ''): void
    {
        $Content = $this->Content;
        if ($this->Encrypted) {
            $this->Plain = Crypto::decrypt($Content, $KeyBytes);
            $Content = $this->stripPad($this->Plain);
        }
        if (!preg_match(self::ContentPattern, $Content, $Parts)) {
            throw new FrameFormatException('Invalid frame content');
        }
        $Timestamp = (($Parts[3] ?? '') === '') ? null : Timestamp::parse($Parts[3]);
        if ($this->Encrypted && ($Timestamp === null)) {
            // Der Zeitstempel ist bei Verschlüsselung Pflicht. Fehlt er, passt der Schlüssel nicht.
            throw new DecryptException('Decrypted content has no valid timestamp');
        }
        preg_match(self::DataPattern, $Parts[1], $DataParts);
        $Account = strtoupper($DataParts[1]);
        $Data = $DataParts[2];

        $Events = [];
        switch ($this->Type) {
            case MessageType::SiaDcs:
                $Events = Event::parseSiaDcs($Data);
                break;
            case MessageType::AdmCid:
                $Events = [Event::parseAdmCid($Data)];
                break;
        }

        if ($this->Account === '') {
            $this->Account = $Account;
        }
        $this->Data = $Data;
        $this->Events = $Events;
        $this->Timestamp = $Timestamp;
        $this->ExtendedData = [];
        if ($Parts[2] !== '') {
            foreach (explode('][', substr($Parts[2], 1, -1)) as $Item) {
                if ($Item !== '') {
                    $this->ExtendedData[] = ['Id' => $Item[0], 'Value' => substr($Item, 1)];
                }
            }
        }
        $this->Decoded = true;
    }

    /**
     * Liefert den Wert der ersten Zusatzdaten mit diesem Kennbuchstaben oder null.
     */
    public function getExtendedData(string $Id): ?string
    {
        foreach ($this->ExtendedData as $Item) {
            if ($Item['Id'] === $Id) {
                return $Item['Value'];
            }
        }
        return null;
    }

    /**
     * Entfernt die Füllzeichen vor der Nutzlast eines entschlüsselten Inhalts.
     *
     * @throws DecryptException wenn der Klartext nicht plausibel ist (falscher Schlüssel)
     */
    private function stripPad(string $Plain): string
    {
        // Höchstens 16 Füllzeichen, dann das Trennzeichen. Die Füllzeichen sind beliebige Bytes (manche Geräte füllen binär)
        // und können selbst ein `|` enthalten, daher jeden Kandidaten am Aufbau des Rests prüfen.
        $Limit = min(strlen($Plain), Crypto::BlockSize + 1);
        $Offset = 0;
        while ((($Separator = strpos($Plain, '|', $Offset)) !== false) && ($Separator < $Limit)) {
            $Rest = substr($Plain, $Separator + 1);
            if (preg_match(self::PaddedContentPattern, $Rest)) {
                return $Rest;
            }
            $Offset = $Separator + 1;
        }
        $Close = strpos($Plain, ']');
        if (($Close === false) || !preg_match('/^[\x20-\x7A\x7E]*$/', substr($Plain, 0, $Close))) {
            throw new DecryptException('Decrypted content has no data block');
        }
        if (!preg_match('/^[\x20-\x7E\x80-\xFF]+$/', $Plain)) {
            throw new DecryptException('Decrypted content is not printable');
        }
        // Ohne Trennzeichen (z. B. Antworten von pysiaalarm) besteht alles vor `]` aus Füllzeichen.
        return substr($Plain, $Close);
    }
}
