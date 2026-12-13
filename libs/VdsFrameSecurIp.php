<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Telegrammrahmen von VdS-SecurIP (VdS 2465-2), alle Werte mit dem höchstwertigen Byte zuerst.
 *
 * Klartext-Kopf (12 Bytes): Version (1) = 01H, Verschlüsselungsart (1), 0000H (2), Identifikator (6), Länge TL (2).
 * Danach TL Bytes, außer beim Sync Request verschlüsselt:
 * TC (4), Prüfsumme (2), RC (4), PK (1), IK (1), Paketnummer (2), Länge der Nutzdaten L (2), Nutzdaten, Füllbytes.
 * Die Prüfsumme (RFC 1071) läuft über diese TL Bytes mit dem Prüfsummenfeld als 0.
 * Verschlüsselte Telegramme haben mindestens 8 zufällige Füllbytes und eine durch 16 teilbare Länge.
 */
class VdsFrameSecurIp
{
    public const Version = 0x01;
    public const HeaderLength = 12;
    /** Länge des festen Teils hinter dem Kopf (TC bis L) */
    public const BlockHeaderLength = 16;
    public const MaxBlockLength = 0x0400;
    public const MinPadding = 8;
    public const IdentifierLength = 6;
    /** Identifikator des Sync Request */
    public const NoIdentifier = "\0\0\0\0\0\0";
    /** Identifikator, mit dem die Empfangsstelle einen unbekannten Identifikator meldet */
    public const UnknownIdentifier = "\xFF\xFF\xFF\xFF\xFF\xFF";

    /** Verschlüsselungsart, siehe VdsEncryption */
    public int $Encryption = VdsEncryption::None;
    /** Identifikator des Geräts, 6 Bytes */
    public string $Identifier = self::NoIdentifier;
    public int $Tc = 0;
    public int $Rc = 0;
    public int $Pk = VdsPk::SecurIp;
    public int $Ik = VdsIk::Poll;
    public int $PacketNumber = 0;
    public string $Payload = '';
    /** Nach parse(): Die Prüfsumme stimmt (sonst passt meist der Schlüssel oder der IV nicht). */
    public bool $ChecksumValid = true;

    public function __construct(int $Ik = VdsIk::Poll, int $Tc = 0, int $Rc = 0, string $Payload = '', string $Identifier = self::NoIdentifier)
    {
        $this->Ik = $Ik;
        $this->Tc = $Tc & 0xFFFFFFFF;
        $this->Rc = $Rc & 0xFFFFFFFF;
        $this->Payload = $Payload;
        $this->Identifier = $Identifier;
    }

    /**
     * Prüft, ob die ersten Bytes zu einem Rahmen von VdS-SecurIP gehören können (Version 01H, Bytes 3 und 4 gleich 0).
     */
    public static function looksLikeHeader(string $Bytes): bool
    {
        return (strlen($Bytes) >= 4) && (ord($Bytes[0]) === self::Version) && (substr($Bytes, 2, 2) === "\0\0");
    }

    /**
     * Trennt vollständige Telegramme aus dem Empfangspuffer. Ein unvollständiger Rest bleibt im Puffer.
     *
     * @return string[] vollständige Telegramme samt Kopf
     *
     * @throws FrameFormatException bei einem unmöglichen Kopf (der Puffer wird dann geleert)
     */
    public static function extract(string &$Buffer): array
    {
        $Frames = [];
        while (strlen($Buffer) >= self::HeaderLength) {
            $Length = unpack('n', $Buffer, 10)[1];
            if (!self::looksLikeHeader($Buffer) || ($Length < self::BlockHeaderLength) || ($Length > self::MaxBlockLength)) {
                $Buffer = '';
                throw new FrameFormatException('Invalid frame header');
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
     * Liefert die Verschlüsselungsart aus dem Kopf.
     */
    public static function encryption(string $Raw): int
    {
        return ord($Raw[1]);
    }

    /**
     * Liefert den Identifikator (6 Bytes) aus dem Kopf.
     */
    public static function identifier(string $Raw): string
    {
        return substr($Raw, 4, self::IdentifierLength);
    }

    /**
     * Liefert den letzten Chiffreblock eines Telegramms (Verkettung der IV über die Verbindung).
     */
    public static function lastBlock(string $Raw): string
    {
        return substr($Raw, -VdsCipher::BlockSize);
    }

    /**
     * Liest ein Telegramm. Eine falsche Prüfsumme ist kein Fehler des Aufbaus, sie steht in ChecksumValid.
     *
     * @throws FrameFormatException bei falschem Aufbau
     * @throws ProtocolException wenn Schlüssel oder IV fehlen
     */
    public static function parse(string $Raw, string $Key = '', string $Iv = ''): self
    {
        if ((strlen($Raw) < self::HeaderLength + self::BlockHeaderLength) || !self::looksLikeHeader($Raw)) {
            throw new FrameFormatException('Invalid frame header');
        }
        $Length = unpack('n', $Raw, 10)[1];
        if (strlen($Raw) !== self::HeaderLength + $Length) {
            throw new FrameFormatException('Frame length does not match');
        }
        $Frame = new self();
        $Frame->Encryption = self::encryption($Raw);
        $Frame->Identifier = self::identifier($Raw);
        $Block = substr($Raw, self::HeaderLength);
        if ($Frame->Encryption !== VdsEncryption::None) {
            if (strlen($Key) !== VdsCipher::keyLength($Frame->Encryption)) {
                throw new DecryptException('No valid key for encrypted content');
            }
            $Block = VdsCipher::decryptCbc($Block, $Key, $Iv);
        }
        $Fields = unpack('NTc/nChecksum/NRc/CPk/CIk/nPacket/nLength', $Block);
        $Frame->Tc = $Fields['Tc'];
        $Frame->Rc = $Fields['Rc'];
        $Frame->Pk = $Fields['Pk'];
        $Frame->Ik = $Fields['Ik'];
        $Frame->PacketNumber = $Fields['Packet'];
        $Frame->ChecksumValid = ($Fields['Checksum'] === self::checksum($Block));
        if ($Frame->ChecksumValid) {
            if (self::BlockHeaderLength + $Fields['Length'] > strlen($Block)) {
                throw new FrameFormatException('Payload length exceeds the frame');
            }
            $Frame->Payload = substr($Block, self::BlockHeaderLength, $Fields['Length']);
        }
        return $Frame;
    }

    /**
     * Baut das Telegramm. Mit Schlüssel wird verschlüsselt und mit zufälligen Bytes aufgefüllt,
     * $MinLength (Länge hinter dem Kopf) hält Abfragen so lang wie eine übliche Meldung.
     *
     * @throws ProtocolException bei zu langen Nutzdaten oder ungültigem Schlüssel
     */
    public function build(string $Key = '', string $Iv = '', int $MinLength = 0): string
    {
        $Length = self::BlockHeaderLength + strlen($this->Payload);
        $Padding = '';
        if ($Key !== '') {
            $Target = max($Length + self::MinPadding, $MinLength);
            $Target += (VdsCipher::BlockSize - $Target % VdsCipher::BlockSize) % VdsCipher::BlockSize;
            $Padding = random_bytes($Target - $Length);
            $Length = $Target;
        }
        if ($Length > self::MaxBlockLength) {
            throw new ProtocolException('Payload is too long');
        }
        $Head = pack('N', $this->Tc);
        $Tail = pack('NCCnn', $this->Rc, $this->Pk, $this->Ik, $this->PacketNumber, strlen($this->Payload)) . $this->Payload . $Padding;
        $Block = $Head . pack('n', self::checksum($Head . "\0\0" . $Tail)) . $Tail;
        if ($Key !== '') {
            $Block = VdsCipher::encryptCbc($Block, $Key, $Iv);
        }
        return pack('CCn', self::Version, $this->Encryption, 0) . $this->Identifier . pack('n', $Length) . $Block;
    }

    /**
     * Prüfsumme über den Block, das Prüfsummenfeld (Bytes 4 und 5) zählt als 0.
     */
    private static function checksum(string $Block): int
    {
        return VdsChecksum::calculate(substr($Block, 0, 4) . "\0\0" . substr($Block, 6));
    }
}
