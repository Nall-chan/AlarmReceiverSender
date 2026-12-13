<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Simuliertes Übertragungsgerät nach VdS-SecurIP, Gegenstelle für Tests und Versuche ohne Hardware.
 * Es folgt denselben Annahmen wie VdsSecurIpSession (Reihenfolge der Schlüsselbytes, IV nach der Sync Response)
 * und belegt deshalb nur, dass beide Seiten zueinander passen, nicht das Verhalten echter Geräte.
 */
class VdsSecurIpDevice
{
    /** Identifikator als 12 Hex-Zeichen */
    public string $Identifier;
    /** MASTER_KEY bzw. INIT_KEY, wie das Gerät ihn zum Verschlüsseln nutzt (32 Bytes) */
    public string $Key;
    /** Wahr, solange das Gerät nur den INIT_KEY kennt (Inbetriebnahme). */
    public bool $Init;
    /** Gewünschte Länge des SESSION_KEY, siehe VdsEncryption */
    public int $SessionKind = VdsEncryption::Aes128;
    /** Wahr: Schlüssel stehen auf der Leitung in der Reihenfolge, in der das Gerät sie nutzt. Falsch: gedreht (niederwertigstes Byte zuerst). */
    public bool $KeyDirect = false;
    /** Wahr: Die Sync Response nennt als Empfangszähler den Sendezähler der Empfangsstelle + 1 statt des Sendezählers. */
    public bool $SyncRcPlusOne = false;
    /** Das Gerät übernimmt die Uhrzeit der Empfangsstelle. */
    public bool $AdoptTime = true;
    /** Eigene Uhrzeit, wenn das Gerät die Uhrzeit nicht übernimmt */
    public int $Clock = 0;

    /** Das Gerät hat die Verbindung getrennt (nach der Inbetriebnahme oder nach einem Fehler). */
    public bool $Disconnected = false;
    /** Die Anmeldung ist abgeschlossen, Meldungen dürfen gesendet werden. */
    public bool $Online = false;
    public int $Polls = 0;
    public int $Errors = 0;
    /** Zuletzt genannte Überwachungszeit in Sekunden */
    public int $SupervisionTime = 0;
    /** Anzahl der angenommenen SESSION_KEY */
    public int $SessionKeys = 0;
    /** @var VdsRecord[] alle von der Empfangsstelle empfangenen Sätze */
    public array $Received = [];
    /** Letzter Fehler als Text */
    public string $LastError = '';
    /** @var array<int, bool> Zustand der Schaltausgänge (Nummer => ein); nur diese Ausgänge gibt es */
    public array $Outputs = [];
    /** @var int[] Ausgänge, die sich nicht fernschalten lassen */
    public array $LockedOutputs = [];

    private ?VdsSecurIpChannel $Channel = null;
    private string $SessionKey = '';
    private bool $MasterKeyChanged = false;
    private bool $Identified = false;
    /** @var array<int, VdsRecord[]> wartende Telegramme */
    private array $Queue = [];
    private int $EventCounter = 0;
    private ?int $Tc;

    /**
     * @param int|null $Tc Startwert des Sendezählers (für Tests), sonst zufällig
     */
    public function __construct(string $Identifier, string $Key, bool $Init = false, ?int $Tc = null)
    {
        $this->Identifier = strtoupper($Identifier);
        $this->Key = $Key;
        $this->Init = $Init;
        $this->Tc = $Tc;
    }

    /**
     * Stellt eine Meldung in die Warteschlange (mit Uhrzeit und Transportdienstkennung, optional mit Text).
     */
    public function queueMessage(VdsMessage $Message, string $Text = '', int $Timestamp = 0): void
    {
        $Message->EventCounter = ++$this->EventCounter;
        $Records = [VdsRecord::message($Message), VdsRecord::dateTimeUtc($Timestamp), VdsRecord::transportService(0x90, 1, 1)];
        if ($Text !== '') {
            $Records[] = VdsRecord::text($Text);
        }
        $this->Queue[] = $Records;
    }

    /**
     * Anzahl der Meldungen, die noch nicht quittiert sind.
     */
    public function pending(): int
    {
        return count($this->Queue);
    }

    /**
     * @return VdsRecord[] empfangene Sätze eines Typs
     */
    public function received(int $Type): array
    {
        return array_values(array_filter($this->Received, fn (VdsRecord $Record): bool => $Record->Type === $Type));
    }

    /**
     * Service Request: Das Gerät möchte sofort abgefragt werden. Die Zähler des letzten Telegramms werden wiederholt.
     */
    public function serviceRequest(): string
    {
        if (($this->Channel === null) || ($this->SessionKey === '')) {
            return '';
        }
        return $this->Channel->build(VdsIk::ServiceRequest, '', $this->SessionKey, 0, true);
    }

    /**
     * Verarbeitet Bytes der Empfangsstelle und liefert die Antwort.
     */
    public function receive(string $Bytes): string
    {
        $Answer = '';
        foreach (VdsFrameSecurIp::extract($Bytes) as $Raw) {
            if ($this->Disconnected) {
                break;
            }
            $Answer .= $this->handle($Raw);
        }
        return $Answer;
    }

    private function handle(string $Raw): string
    {
        if (VdsFrameSecurIp::encryption($Raw) === VdsEncryption::None) {
            $Frame = VdsFrameSecurIp::parse($Raw);
            if (($Frame->Ik !== VdsIk::Connect) || (strlen($Frame->Payload) !== VdsCipher::BlockSize) || !$Frame->ChecksumValid) {
                return $this->fail('Sync request expected');
            }
            // Neue Verbindung: neue Zähler, IV aus dem Prä-IV, Antwort mit MASTER_KEY bzw. INIT_KEY.
            $this->Channel = new VdsSecurIpChannel($this->Tc);
            $this->Channel->Identifier = (string) hex2bin($this->Identifier);
            $this->Channel->start(VdsCipher::initialVector($Frame->Payload, $this->Key));
            $this->Channel->accept($Frame, $Raw);
            $this->SessionKey = '';
            $this->Online = false;
            $this->Identified = false;
            $this->MasterKeyChanged = false;
            return $this->Channel->build(VdsIk::ConnectResponse, chr($this->SessionKind), $this->Key, 0, false, $Frame->Tc + ($this->SyncRcPlusOne ? 1 : 0));
        }
        if ($this->Channel === null) {
            return $this->fail('No sync request received');
        }
        $Key = ($this->SessionKey !== '') ? $this->SessionKey : $this->Key;
        if (strlen($Key) !== VdsCipher::keyLength(VdsFrameSecurIp::encryption($Raw))) {
            return $this->fail('Wrong encryption type');
        }
        $Frame = $this->Channel->parse($Raw, $Key);
        if (!$Frame->ChecksumValid) {
            return $this->fail('Checksum error');
        }
        $Error = $this->Channel->checkCounters($Frame);
        if ($Error !== '') {
            return $this->fail($Error);
        }
        $this->Channel->accept($Frame, $Raw);
        switch ($Frame->Ik) {
            case VdsIk::KeyExchange:
                return $this->handleKey($Frame);
            case VdsIk::Poll:
                $this->Polls++;
                $this->SupervisionTime = (strlen($Frame->Payload) >= 2) ? unpack('n', $Frame->Payload)[1] : 0;
                if ($this->MasterKeyChanged) {
                    // Inbetriebnahme: Abfrage beantworten, dann trennen und mit dem MASTER_KEY neu verbinden.
                    $this->Disconnected = true;
                    return $this->Channel->build(VdsIk::Poll, $Frame->Payload, $this->Key);
                }
                if ($this->Identified) {
                    $this->Online = true;
                }
                return $this->next($Frame->Payload);
            case VdsIk::Data:
                return $this->handleData($Frame);
            default:
                return $this->Channel->build(VdsIk::UnknownIk, '', $Key);
        }
    }

    /**
     * Schlüsselwechsel: Der neue Schlüssel gilt ab der Bestätigung.
     */
    private function handleKey(VdsFrameSecurIp $Frame): string
    {
        if (strlen($Frame->Payload) < 3) {
            return $this->fail('Key exchange too short');
        }
        $Fields = unpack('nBits/CControl', $Frame->Payload);
        $Wire = substr($Frame->Payload, 3);
        if (strlen($Wire) * 8 !== $Fields['Bits']) {
            return $this->fail('Key length does not match');
        }
        $Key = $this->KeyDirect ? $Wire : strrev($Wire);
        switch ($Fields['Control']) {
            case VdsKeyControl::MasterKeySend:
                if (!$this->Init || (strlen($Key) !== VdsCipher::MasterKeyLength)) {
                    return $this->fail('Master key not expected');
                }
                $this->Key = $Key;
                $this->Init = false;
                $this->MasterKeyChanged = true;
                return $this->Channel->build(VdsIk::KeyExchange, pack('nC', $Fields['Bits'], VdsKeyControl::MasterKeyConfirm), $this->Key);
            case VdsKeyControl::SessionKeySend:
                if ($this->Init || (strlen($Key) !== VdsCipher::keyLength($this->SessionKind))) {
                    return $this->fail('Session key not expected');
                }
                $this->SessionKey = $Key;
                $this->SessionKeys++;
                return $this->Channel->build(VdsIk::KeyExchange, pack('nC', $Fields['Bits'], VdsKeyControl::SessionKeyConfirm), $this->SessionKey);
            default:
                return $this->fail('Unknown key control');
        }
    }

    private function handleData(VdsFrameSecurIp $Frame): string
    {
        $Records = VdsRecordParser::parse($Frame->Payload);
        array_push($this->Received, ...$Records);
        foreach ($Records as $Record) {
            if (($Record->Type === VdsRecordType::Acknowledge) && (count($this->Queue) > 0)) {
                // Quittung: Rückmeldecode, danach der gespiegelte Inhalt der Meldung.
                $Sent = $this->Queue[0][0];
                if ((ord($Record->Data[0]) === VdsAckCode::Positive) && (substr($Record->Data, 1) === $Sent->Data)) {
                    array_shift($this->Queue);
                }
            }
            if (($Record->Type === VdsRecordType::Message) && $Record->toMessage()->isOutput()) {
                // Schaltbefehl: sofort mit dem Rückmeldecode quittieren.
                $Message = $Record->toMessage();
                $Code = VdsAckCode::Positive;
                if (!isset($this->Outputs[$Message->Address])) {
                    $Code = VdsAckCode::UnknownAddress;
                } elseif (in_array($Message->Address, $this->LockedOutputs, true)) {
                    $Code = VdsAckCode::NotPossible;
                } else {
                    $this->Outputs[$Message->Address] = !$Message->isRestore();
                }
                return $this->Channel->build(VdsIk::Data, VdsRecordParser::build([VdsRecord::acknowledge($Record, $Code)]), $this->SessionKey);
            }
            if ($Record->Type === VdsRecordType::Query) {
                $Target = $Record->toStatusQuery();
                if (($Target !== null) && $Target->isOutput()) {
                    $Answer = isset($this->Outputs[$Target->Address])
                        ? VdsRecord::message(VdsMessage::output($Target->Address, $this->Outputs[$Target->Address], true), VdsRecordType::Status)
                        : VdsRecord::error(VdsAckCode::UnknownError);
                    return $this->Channel->build(VdsIk::Data, VdsRecordParser::build([$Answer]), $this->SessionKey);
                }
            }
            if (($Record->Type === VdsRecordType::DateTime) && (count($Records) === 1)) {
                // Zeitabgleich: mit der übernommenen oder der eigenen Uhrzeit antworten, beim ersten Mal mit Geräteidentifikation.
                $Time = $this->AdoptTime ? $Record : VdsRecord::dateTimeUtc($this->Clock);
                $Answer = [$Time];
                if (!$this->Identified) {
                    $this->Identified = true;
                    $Answer[] = VdsRecord::deviceId(0, 'SN-0001', 'Test', 'Simulator', '1.0');
                    $Answer[] = VdsRecord::transportService(0x90, 1, 1);
                }
                return $this->Channel->build(VdsIk::Data, VdsRecordParser::build($Answer), $this->SessionKey);
            }
        }
        return $this->next(pack('n', $this->SupervisionTime));
    }

    /**
     * Antwort auf eine Abfrage: die nächste wartende Meldung oder eine leere Antwort mit der Überwachungszeit.
     */
    private function next(string $PollPayload): string
    {
        if ($this->Online && (count($this->Queue) > 0)) {
            return $this->Channel->build(VdsIk::Data, VdsRecordParser::build($this->Queue[0]), $this->SessionKey);
        }
        return $this->Channel->build(VdsIk::Poll, $PollPayload, $this->SessionKey, VdsSecurIpSession::PollLength);
    }

    private function fail(string $Error): string
    {
        $this->Errors++;
        $this->LastError = $Error;
        $this->Disconnected = true;
        return '';
    }
}
