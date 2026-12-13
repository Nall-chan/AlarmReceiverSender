<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Die Sätze eines Datentelegramms mit Zugriff auf die für eine Meldung wichtigen Angaben.
 */
class VdsTelegram
{
    /** @var VdsRecord[] */
    public array $Records = [];
    /** Identnummer der Verbindung, soweit schon bekannt. */
    public string $IdentNumber = '';
    /** Schlüsselnummer, mit der das Telegramm kam; 0 = unverschlüsselt. */
    public int $KeyNumber = 0;

    /**
     * @param VdsRecord[] $Records
     */
    public function __construct(array $Records = [], string $IdentNumber = '', int $KeyNumber = 0)
    {
        $this->Records = $Records;
        $this->IdentNumber = $IdentNumber;
        $this->KeyNumber = $KeyNumber;
    }

    /**
     * Liefert den ersten Satz des Typs oder null.
     */
    public function record(int $Type): ?VdsRecord
    {
        foreach ($this->Records as $Record) {
            if ($Record->Type === $Type) {
                return $Record;
            }
        }
        return null;
    }

    /**
     * Inhalt des Meldungssatzes (02H, sonst 04H) oder null, wenn das Telegramm keine Meldung enthält.
     */
    public function message(): ?VdsMessage
    {
        $Record = $this->record(VdsRecordType::Message) ?? $this->record(VdsRecordType::MessageNoAck);
        try {
            return ($Record === null) ? null : $Record->toMessage();
        } catch (FrameFormatException $Exception) {
            return null;
        }
    }

    public function isTestMessage(): bool
    {
        return $this->record(VdsRecordType::TestMessage) !== null;
    }

    /**
     * Text aus dem Satz 54H, sonst leer.
     */
    public function text(): string
    {
        $Record = $this->record(VdsRecordType::Text);
        return ($Record === null) ? '' : $Record->toText();
    }

    /**
     * Zeit aus dem Satz 50H oder null.
     */
    public function timestamp(?\DateTimeZone $Zone = null): ?int
    {
        $Record = $this->record(VdsRecordType::DateTime);
        return ($Record === null) ? null : $Record->toTimestamp($Zone);
    }
}

/**
 * Zerlegt Nutzdaten in Sätze und setzt Sätze zu Nutzdaten zusammen.
 */
class VdsRecordParser
{
    /**
     * @return VdsRecord[]
     *
     * @throws FrameFormatException wenn ein Satz über das Ende der Nutzdaten hinausreicht
     */
    public static function parse(string $Payload): array
    {
        $Records = [];
        $Offset = 0;
        $End = strlen($Payload);
        while ($Offset < $End) {
            if ($Offset + 2 > $End) {
                throw new FrameFormatException('Record header is incomplete');
            }
            $Length = ord($Payload[$Offset]);
            $Type = ord($Payload[$Offset + 1]);
            if ($Offset + 2 + $Length > $End) {
                throw new FrameFormatException('Record is longer than the payload');
            }
            $Records[] = new VdsRecord($Type, substr($Payload, $Offset + 2, $Length));
            $Offset += 2 + $Length;
        }
        return $Records;
    }

    /**
     * Setzt Sätze zu Nutzdaten zusammen, aufsteigend nach Satztyp, wie es die Richtlinie verlangt.
     *
     * @param VdsRecord[] $Records
     *
     * @throws ProtocolException wenn die Nutzdaten länger als 255 Bytes werden
     */
    public static function build(array $Records): string
    {
        usort($Records, fn (VdsRecord $A, VdsRecord $B): int => $A->Type <=> $B->Type);
        $Payload = '';
        foreach ($Records as $Record) {
            $Payload .= chr(strlen($Record->Data)) . chr($Record->Type) . $Record->Data;
        }
        if (strlen($Payload) > VdsFrameS2::MaxPayloadLength) {
            throw new ProtocolException('Payload is longer than 255 bytes');
        }
        return $Payload;
    }
}
