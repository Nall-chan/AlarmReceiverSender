<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Telegramm nach VdS 2465-S2 (TCP/IP, alter Stand).
 *
 * Aufbau (höherwertiges Byte zuerst): Kopf im Klartext `Schlüsselnummer(2) Länge(2)`, danach der Block
 * `TC(4) Prüfsumme(2) RC(4) IK(1) PK(1) L(1) Nutzdaten(L) Füllbytes`. Bei einer Schlüsselnummer größer 0
 * ist der Block mit AES-128-CBC verschlüsselt und mit Nullbytes auf ganze Blöcke, mindestens 48 Bytes, aufgefüllt.
 *
 * Der Aufbau des Kopfes steht nicht in der Richtlinie Teil 1. Er ist aus offenen Implementierungen
 * nachvollzogen und mit keinem Gerät geprüft.
 */
class VdsFrameS2
{
    public const HeaderLength = 4;
    /** Länge des Blocks ohne Nutzdaten. */
    public const BlockHeaderLength = 13;
    public const MinEncryptedLength = 48;
    /** Größere Längenangaben gelten als Fehler, damit der Puffer nicht unbegrenzt wächst. */
    public const MaxBlockLength = 1024;
    public const MaxPayloadLength = 255;

    private const ChecksumOffset = 4;

    /** Schlüsselnummer aus dem Kopf, 0 = unverschlüsselt. */
    public int $KeyNumber = 0;
    /** Sendezähler des Absenders. */
    public int $Tc = 0;
    /** Empfangszähler des Absenders (zuletzt empfangener Sendezähler + 1). */
    public int $Rc = 0;
    public int $Ik = VdsIk::Poll;
    public int $Pk = VdsPk::Legacy;
    /** Nutzdaten (Sätze). */
    public string $Payload = '';
    /** Ergebnis der Prüfsumme beim Lesen. */
    public bool $ChecksumValid = true;

    public function __construct(int $Ik = VdsIk::Poll, int $Tc = 0, int $Rc = 0, string $Payload = '', int $KeyNumber = 0)
    {
        $this->Ik = $Ik;
        $this->Tc = $Tc & 0xFFFFFFFF;
        $this->Rc = $Rc & 0xFFFFFFFF;
        $this->Payload = $Payload;
        $this->KeyNumber = $KeyNumber;
    }

    /**
     * Entnimmt dem Puffer alle vollständigen Telegramme (samt Kopf). Ein unvollständiger Rest bleibt im Puffer.
     *
     * @param string $Buffer Empfangspuffer einer Verbindung, wird verändert
     *
     * @return string[]
     *
     * @throws FrameFormatException bei einer unmöglichen Längenangabe; der Puffer ist dann geleert
     */
    public static function extract(string &$Buffer): array
    {
        $Frames = [];
        while (strlen($Buffer) >= self::HeaderLength) {
            $Length = unpack('n', $Buffer, 2)[1];
            if (($Length < self::BlockHeaderLength) || ($Length > self::MaxBlockLength)) {
                $Buffer = '';
                throw new FrameFormatException('Invalid length in header: ' . $Length);
            }
            if (strlen($Buffer) < self::HeaderLength + $Length) {
                break;
            }
            $Frames[] = substr($Buffer, 0, self::HeaderLength + $Length);
            $Buffer = substr($Buffer, self::HeaderLength + $Length);
        }
        return $Frames;
    }

    /**
     * Liest die Schlüsselnummer aus dem Kopf eines Telegramms.
     *
     * @throws FrameFormatException wenn der Kopf fehlt
     */
    public static function keyNumber(string $Raw): int
    {
        if (strlen($Raw) < self::HeaderLength) {
            throw new FrameFormatException('Frame is shorter than the header');
        }
        return unpack('n', $Raw)[1];
    }

    /**
     * Liest ein vollständiges Telegramm (samt Kopf). Eine falsche Prüfsumme ist kein Fehler,
     * sie steht in `ChecksumValid`; die übrigen Felder sind dann nicht verlässlich.
     *
     * @param string $Key Schlüssel (16 Bytes) zur Schlüsselnummer, leer bei unverschlüsselten Telegrammen
     *
     * @throws DecryptException     wenn das Telegramm verschlüsselt ist und der Schlüssel fehlt oder nicht passt
     * @throws FrameFormatException wenn der Aufbau nicht stimmt
     */
    public static function parse(string $Raw, string $Key = ''): self
    {
        $Frame = new self();
        $Frame->KeyNumber = self::keyNumber($Raw);
        $Length = unpack('n', $Raw, 2)[1];
        $Block = substr($Raw, self::HeaderLength);
        if (($Length !== strlen($Block)) || ($Length < self::BlockHeaderLength)) {
            throw new FrameFormatException('Length in header does not match the frame');
        }
        if ($Frame->KeyNumber > 0) {
            $Block = VdsCipher::decryptLegacy($Block, $Key);
        }
        $Fields = unpack('NTc/nChecksum/NRc/CIk/CPk/CLength', $Block);
        $Frame->Tc = $Fields['Tc'];
        $Frame->Rc = $Fields['Rc'];
        $Frame->Ik = $Fields['Ik'];
        $Frame->Pk = $Fields['Pk'];
        $Frame->ChecksumValid = ($Fields['Checksum'] === self::checksum($Block));
        if (self::BlockHeaderLength + $Fields['Length'] > strlen($Block)) {
            if ($Frame->ChecksumValid) {
                throw new FrameFormatException('Payload is longer than the frame');
            }
            return $Frame;
        }
        $Frame->Payload = substr($Block, self::BlockHeaderLength, $Fields['Length']);
        return $Frame;
    }

    /**
     * Baut das Telegramm samt Kopf.
     *
     * @param string    $Key Schlüssel (16 Bytes) zur Schlüsselnummer; bei Schlüsselnummer 0 ohne Bedeutung
     * @param bool|null $Pad Block mit Nullbytes auffüllen; ohne Angabe nur bei verschlüsselten Telegrammen
     *
     * @throws ProtocolException bei zu langen Nutzdaten oder ungültigem Schlüssel
     */
    public function build(string $Key = '', ?bool $Pad = null): string
    {
        if (strlen($this->Payload) > self::MaxPayloadLength) {
            throw new ProtocolException('Payload is longer than 255 bytes');
        }
        $Encrypt = $this->KeyNumber > 0;
        $Block = pack('NnNCCC', $this->Tc, 0, $this->Rc, $this->Ik, $this->Pk, strlen($this->Payload)) . $this->Payload;
        if ($Pad ?? $Encrypt) {
            $Length = max(self::MinEncryptedLength, (int) ceil(strlen($Block) / VdsCipher::BlockSize) * VdsCipher::BlockSize);
            $Block = str_pad($Block, $Length, "\0");
        }
        $Block = substr_replace($Block, pack('n', self::checksum($Block)), self::ChecksumOffset, 2);
        if ($Encrypt) {
            $Block = VdsCipher::encryptLegacy($Block, $Key);
        }
        return pack('nn', $this->KeyNumber, strlen($Block)) . $Block;
    }

    /**
     * Prüfsumme über den ganzen Block samt Füllbytes, das Feld der Prüfsumme selbst zählt als 0.
     */
    private static function checksum(string $Block): int
    {
        return VdsChecksum::calculate(substr_replace($Block, "\0\0", self::ChecksumOffset, 2));
    }
}
