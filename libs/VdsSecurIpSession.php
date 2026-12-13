<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Ablauf einer Verbindung nach VdS-SecurIP (VdS 2465-2) aus Sicht der Empfangsstelle, ohne Symcon:
 * Eingabe sind empfangene Bytes und die Zeit, Ausgabe die zu sendenden Telegramme und die empfangenen Meldungen.
 *
 * Anmeldung: Sync Request (unverschlüsselt, mit Prä-IV) → Sync Response (Identifikator, MASTER_KEY bzw. INIT_KEY)
 * → nach 2 bis 4 s Schlüsselwechsel (IK 08H) → Zeitabgleich (Satz 50H) → Abfrage mit Überwachungszeit → Meldungserlaubnis.
 * Mit dem INIT_KEY gibt es nur die Inbetriebnahme: neuer MASTER_KEY, Bestätigung, eine Abfrage, danach trennt das Gerät.
 * Jeder Fehler (Prüfsumme, Zähler, keine Antwort) trennt die Verbindung, weil die Verschlüsselung über die Telegramme verkettet ist.
 *
 * Der Zustand enthält den SESSION_KEY der Verbindung und darf deshalb nur im Speicher liegen, nie im Debug oder in Diagnosedaten.
 * MASTER_KEY und INIT_KEY kommen bei jedem Schritt über setDevices und werden nicht mit gespeichert.
 *
 * Mit einem Gerät bestätigt (2026-12-13): Sync Response und Inbetriebnahme bis zur Bestätigung des MASTER_KEY; das Gerät nutzte den
 * INIT_KEY wie eingetippt, RC = TC + 1 und wünschte AES-128 für den SESSION_KEY. Beide Lesarten der Schlüsselbytes und des
 * Empfangszählers der Sync Response bleiben zugelassen. Alles nach der Inbetriebnahme ist noch Annahme.
 */
class VdsSecurIpSession
{
    public const PhaseSync = 0;
    public const PhaseKeyDelay = 1;
    public const PhaseMasterKey = 2;
    public const PhaseMasterDone = 3;
    public const PhaseSessionKey = 4;
    public const PhaseTimeSync = 5;
    public const PhaseSupervision = 6;
    public const PhaseOnline = 7;
    public const PhaseClosed = 9;

    /** SESSION_KEY spätestens nach 7 Tagen oder 65536 Telegrammpaaren wechseln */
    public const SessionKeyLifetime = 604800;
    public const SessionKeyPairs = 65536;
    /** Zeitabgleich beim Aufbau und mindestens einmal in 25 Stunden */
    public const TimeSyncInterval = 86400;
    /** Länge der Abfragen hinter dem Kopf: so lang wie eine übliche Meldung */
    public const PollLength = 64;
    /** Hinweis beim Trennen nach der Inbetriebnahme (kein Fehler) */
    public const NoteCommissioned = 'Commissioning finished, waiting for the next connection';
    /** Abfragen ohne Pause nach eigenen Sätzen (Schaltbefehl, Statusabfrage) */
    private const BurstAfterQueue = 3;

    /** Abstand der Abfragen in Sekunden */
    public float $PollInterval;
    /** Wartezeit auf die Antwort des Geräts in Sekunden; danach wird getrennt */
    public float $AnswerTimeout;
    /** Überwachungszeit in Sekunden, die dem Gerät mit jeder Abfrage genannt wird (muss größer sein als der Abstand der Abfragen) */
    public int $SupervisionTime;
    /** Wartezeit nach der Sync Response in Sekunden (Richtlinie: zufällig 2 bis 4 s) */
    public float $KeyDelayMin = 2.0;
    public float $KeyDelayMax = 4.0;
    /**
     * Statusmeldungen (Satz 20H) des Geräts mit dem Satz 03H quittieren. Die Richtlinie verlangt das nicht;
     * ein Gerät trennte aber rund 25 s nach seiner Antwort auf eine Zustandsabfrage, wenn nur weiter abgefragt wurde.
     */
    public bool $AcknowledgeStatus = true;
    /**
     * Datentelegramme des Geräts ohne Meldung (z. B. Quittung 03H, Fehlersatz 11H, Blockstatus) mit einem leeren Datentelegramm beantworten.
     * Das Gerät trennte rund 25 s nach einem solchen Telegramm, wenn danach nur Abfragen (IK 03H) kamen.
     */
    public bool $ConfirmData = true;

    public int $Phase = self::PhaseClosed;
    /** Identifikator des Geräts als 12 Hex-Zeichen, leer vor der Sync Response */
    public string $Identifier = '';
    /** Verschlüsselungsart der Verbindung nach der Anmeldung (Länge des SESSION_KEY) */
    public int $Encryption = VdsEncryption::None;

    /** Zeit des letzten gesendeten und des letzten empfangenen Telegramms (für die Diagnose), 0 = noch keines */
    public float $LastSent = 0.0;
    public float $LastReceived = 0.0;

    private ?VdsSecurIpChannel $Channel = null;
    private string $PreIv = '';
    private string $SessionKey = '';
    /** Neuer Schlüssel, der auf seine Bestätigung wartet */
    private string $PendingKey = '';
    private bool $KeyDirect = false;
    private bool $Awaiting = false;
    private float $Deadline = 0.0;
    private ?float $NextSend = null;
    /** Abfragen ohne Pause nach einer Meldung oder einem Service Request */
    private int $Burst = 0;
    /** @var string[] Wartende Nutzdaten (je Eintrag ein Datentelegramm), z. B. Schaltbefehle */
    private array $Queue = [];
    private float $SessionKeyTime = 0.0;
    private int $Pairs = 0;
    private float $LastTimeSync = 0.0;
    private bool $TimeSyncPending = false;
    private bool $Rekey = false;
    private string $Buffer = '';
    /** Für die Diagnose: IV aus dem Prä-IV und letzter Chiffreblock der Sync Response */
    private string $ProbeIv0 = '';
    private string $ProbeSync = '';
    /** @var array<string, array{Key: string, Init: bool, Direct?: bool}> nicht gespeichert */
    private array $Devices = [];

    public function __construct(float $PollInterval = 30.0, float $AnswerTimeout = 10.0, ?int $SupervisionTime = null)
    {
        $this->PollInterval = $PollInterval;
        $this->AnswerTimeout = $AnswerTimeout;
        $this->SupervisionTime = $SupervisionTime ?? (int) ceil($PollInterval * 2 + $AnswerTimeout);
    }

    public function __serialize(): array
    {
        $Data = get_object_vars($this);
        unset($Data['Devices']);
        return $Data;
    }

    public function __unserialize(array $Data): void
    {
        foreach ($Data as $Name => $Value) {
            // Felder eines älteren Stands der Klasse entfallen.
            if (property_exists($this, $Name)) {
                $this->{$Name} = $Value;
            }
        }
    }

    /**
     * Schlüssel der bekannten Geräte, vor jedem Schritt zu setzen.
     *
     * @param array<string, array{Key: string, Init: bool, Direct?: bool}> $Devices Identifikator (12 Hex-Zeichen) => Schlüssel (32 Bytes),
     *                                                                              Init = INIT_KEY (Inbetriebnahme), Direct = gespeicherte Reihenfolge der Schlüsselbytes
     */
    public function setDevices(array $Devices): void
    {
        $this->Devices = array_change_key_case($Devices, CASE_UPPER);
    }

    public function isOnline(): bool
    {
        return $this->Phase === self::PhaseOnline;
    }

    public function isClosed(): bool
    {
        return $this->Phase === self::PhaseClosed;
    }

    /**
     * Zeitpunkt, zu dem tick() das nächste Mal gebraucht wird, null ohne offene Verbindung.
     */
    public function nextDue(): ?float
    {
        if ($this->Phase === self::PhaseClosed) {
            return null;
        }
        return $this->Awaiting ? $this->Deadline : $this->NextSend;
    }

    /**
     * Neue Verbindung: sendet den Sync Request mit dem Prä-IV.
     *
     * @param int|null $Tc Startwert des Sendezählers (für Tests), sonst zufällig
     */
    public function connect(float $Now, ?int $Tc = null): VdsSessionResult
    {
        $Result = new VdsSessionResult();
        $this->Channel = new VdsSecurIpChannel($Tc);
        $this->PreIv = VdsCipher::preIv((int) $Now);
        $this->Phase = self::PhaseSync;
        $this->Identifier = '';
        $this->SessionKey = '';
        $this->PendingKey = '';
        $this->Buffer = '';
        $this->Burst = 0;
        $this->Queue = [];
        $this->Rekey = false;
        $this->send($Result, $Now, VdsIk::Connect, $this->PreIv, '');
        return $Result;
    }

    /**
     * Stellt Sätze für das Gerät in die Warteschlange (z. B. Schaltbefehl, Statusabfrage). Sie gehen statt der nächsten Abfrage raus.
     *
     * @param VdsRecord[] $Records
     */
    public function queue(array $Records): void
    {
        $this->Queue[] = VdsRecordParser::build($Records);
    }

    /**
     * Zieht das nächste Telegramm vor, wenn gerade keine Antwort aussteht. Danach tick() aufrufen.
     */
    public function hurry(float $Now): void
    {
        if (!$this->Awaiting && ($this->Phase === self::PhaseOnline) && ($this->NextSend !== null)) {
            $this->NextSend = $Now;
        }
    }

    /**
     * Verarbeitet empfangene Bytes.
     */
    public function receive(string $Bytes, float $Now): VdsSessionResult
    {
        $Result = new VdsSessionResult();
        if ($this->Phase === self::PhaseClosed) {
            return $Result;
        }
        $this->Buffer .= $Bytes;
        $this->LastReceived = $Now;
        try {
            foreach (VdsFrameSecurIp::extract($this->Buffer) as $Raw) {
                $this->handle($Result, $Raw, $Now);
                if ($this->Phase === self::PhaseClosed) {
                    break;
                }
            }
        } catch (ProtocolException $Exception) {
            $this->close($Result, $Exception->getMessage());
        }
        return $Result;
    }

    /**
     * Zeitsteuerung: trennt, wenn die Antwort ausbleibt, und sendet fällige Telegramme.
     */
    public function tick(float $Now): VdsSessionResult
    {
        $Result = new VdsSessionResult();
        if ($this->Phase === self::PhaseClosed) {
            return $Result;
        }
        if ($this->Awaiting) {
            if ($Now >= $this->Deadline) {
                $this->close($Result, ($this->Phase === self::PhaseMasterDone) ? self::NoteCommissioned : 'No answer');
            }
            return $Result;
        }
        if (($this->NextSend !== null) && ($Now >= $this->NextSend)) {
            try {
                $this->sendNext($Result, $Now);
            } catch (ProtocolException $Exception) {
                $this->close($Result, $Exception->getMessage());
            }
        }
        return $Result;
    }

    /**
     * Verarbeitet ein vollständiges Telegramm.
     */
    private function handle(VdsSessionResult $Result, string $Raw, float $Now): void
    {
        if (VdsFrameSecurIp::encryption($Raw) === VdsEncryption::None) {
            $this->close($Result, 'Unencrypted frame');
            return;
        }
        if ($this->Phase === self::PhaseSync) {
            $this->handleSyncResponse($Result, $Raw, $Now);
            return;
        }
        if (strtoupper(bin2hex(VdsFrameSecurIp::identifier($Raw))) !== $this->Identifier) {
            $this->close($Result, 'Identifier changed');
            return;
        }
        // Die Bestätigung eines Schlüsselwechsels ist bereits mit dem neuen Schlüssel verschlüsselt.
        $Keys = ($this->PendingKey !== '') ? [$this->PendingKey, $this->currentKey()] : [$this->currentKey()];
        $Frame = null;
        foreach ($Keys as $Key) {
            if (strlen($Key) !== VdsCipher::keyLength(VdsFrameSecurIp::encryption($Raw))) {
                continue;
            }
            $Candidate = $this->Channel->parse($Raw, $Key);
            if ($Candidate->ChecksumValid) {
                $Frame = $Candidate;
                break;
            }
        }
        if ($Frame === null) {
            $Result->KeyMismatch = true;
            $this->probe($Result, $Raw);
            $this->close($Result, 'Checksum error');
            return;
        }
        $Error = $this->Channel->checkCounters($Frame);
        if ($Error !== '') {
            $this->close($Result, $Error);
            return;
        }
        if (!$this->Awaiting && ($Frame->Ik !== VdsIk::ServiceRequest)) {
            $this->close($Result, 'Unexpected frame');
            return;
        }
        if ($this->Awaiting && ($Frame->Ik === VdsIk::ServiceRequest)) {
            // Überschneidung mit einer eigenen Abfrage: Die Verkettung der IV passt danach nicht mehr.
            $this->close($Result, 'Service request crossed a poll');
            return;
        }
        $this->Channel->accept($Frame, $Raw);
        $this->Awaiting = false;
        $Result->Alive = true;
        if ($Frame->Pk !== VdsPk::SecurIp) {
            $this->close($Result, sprintf('Unknown protocol identifier %02X', $Frame->Pk));
            return;
        }
        switch ($this->Phase) {
            case self::PhaseMasterKey:
                $this->handleMasterKeyConfirm($Result, $Frame, $Now);
                break;
            case self::PhaseMasterDone:
                // Das Gerät trennt nach der Abfrage selbst; sonst trennt tick() nach der Wartezeit.
                $this->Awaiting = true;
                $this->Deadline = $Now + $this->AnswerTimeout;
                break;
            case self::PhaseSessionKey:
                $this->handleSessionKeyConfirm($Result, $Frame, $Now);
                break;
            default:
                $this->handleOnline($Result, $Frame, $Now);
        }
    }

    /**
     * Sync Response: Der Identifikator im Kopf wählt den Schlüssel, die Nutzdaten nennen die Länge des SESSION_KEY.
     */
    private function handleSyncResponse(VdsSessionResult $Result, string $Raw, float $Now): void
    {
        $Identifier = strtoupper(bin2hex(VdsFrameSecurIp::identifier($Raw)));
        $Device = $this->Devices[$Identifier] ?? null;
        if (($Device === null) || (strlen($Device['Key']) !== VdsCipher::MasterKeyLength)) {
            $Result->Rejected = $Identifier;
            $this->close($Result, 'Unknown identifier ' . $Identifier);
            return;
        }
        if (VdsFrameSecurIp::encryption($Raw) !== VdsEncryption::Aes256) {
            $this->close($Result, 'Sync response is not encrypted with AES-256');
            return;
        }
        $this->Identifier = $Identifier;
        // Reihenfolge der Schlüsselbytes: gespeicherte Lesart, bei der Inbetriebnahme beide probieren.
        $Orders = isset($Device['Direct']) ? [(bool) $Device['Direct']] : [false, true];
        $Frame = null;
        foreach ($Orders as $Direct) {
            $this->KeyDirect = $Direct;
            $this->Channel->start(VdsCipher::initialVector($this->PreIv, $this->currentKey()));
            $Candidate = $this->Channel->parse($Raw, $this->currentKey());
            if ($Candidate->ChecksumValid) {
                $Frame = $Candidate;
                break;
            }
        }
        if ($Frame === null) {
            $Result->KeyMismatch = true;
            $this->close($Result, 'Checksum error in sync response (wrong key?)');
            return;
        }
        $Error = $this->Channel->checkCounters($Frame, true);
        if (($Error !== '') || ($Frame->Pk !== VdsPk::SecurIp) || ($Frame->Ik !== VdsIk::ConnectResponse)) {
            $this->close($Result, ($Error !== '') ? $Error : 'Sync response expected');
            return;
        }
        $Kind = ($Frame->Payload !== '') ? ord($Frame->Payload[0]) : VdsEncryption::Aes256;
        if (VdsCipher::keyLength($Kind) === 0) {
            $this->close($Result, sprintf('Unknown session key length %02X', $Kind));
            return;
        }
        $this->Encryption = $Kind;
        $this->ProbeIv0 = $this->Channel->IvPeer;
        $this->ProbeSync = VdsFrameSecurIp::lastBlock($Raw);
        $Result->Notes[] = sprintf('Sync response accepted: key bytes %s, RC = TC%s, session key kind %02X, length %d', $this->KeyDirect ? 'as entered' : 'reversed', ($Frame->Rc === $this->Channel->Tc) ? '' : ' + 1', $Kind, strlen($Raw));
        $this->Channel->Identifier = VdsFrameSecurIp::identifier($Raw);
        $this->Channel->accept($Frame, $Raw);
        $Result->Alive = true;
        $this->Awaiting = false;
        $this->Phase = self::PhaseKeyDelay;
        $Spread = max(0.0, $this->KeyDelayMax - $this->KeyDelayMin);
        $this->NextSend = $Now + $this->KeyDelayMin + $Spread * (random_int(0, 1000) / 1000);
    }

    private function handleMasterKeyConfirm(VdsSessionResult $Result, VdsFrameSecurIp $Frame, float $Now): void
    {
        if (($Frame->Ik !== VdsIk::KeyExchange) || (strlen($Frame->Payload) < 3) || (ord($Frame->Payload[2]) !== VdsKeyControl::MasterKeyConfirm)) {
            $this->close($Result, 'Confirmation of the master key expected');
            return;
        }
        $Result->NewMasterKey = $this->PendingKey;
        $Result->KeyDirect = $this->KeyDirect;
        $Result->Notes[] = 'Master key confirmed';
        // Die Abfrage danach ist bereits mit dem neuen MASTER_KEY verschlüsselt.
        $this->Phase = self::PhaseMasterDone;
        $this->send($Result, $Now, VdsIk::Poll, pack('n', $this->SupervisionTime), $this->PendingKey, self::PollLength);
    }

    private function handleSessionKeyConfirm(VdsSessionResult $Result, VdsFrameSecurIp $Frame, float $Now): void
    {
        if (($Frame->Ik !== VdsIk::KeyExchange) || (strlen($Frame->Payload) < 3) || (ord($Frame->Payload[2]) !== VdsKeyControl::SessionKeyConfirm)) {
            $this->close($Result, 'Confirmation of the session key expected');
            return;
        }
        $this->SessionKey = $this->PendingKey;
        $this->PendingKey = '';
        $this->SessionKeyTime = $Now;
        $this->Pairs = 0;
        $Result->Notes[] = 'Session key confirmed';
        if ($this->Rekey) {
            $this->Rekey = false;
            $this->Phase = self::PhaseOnline;
            $this->NextSend = $Now + $this->PollInterval;
            return;
        }
        // Zeitabgleich: ein Datentelegramm nur mit dem Satz 50H.
        $this->Phase = self::PhaseTimeSync;
        $this->sendTimeSync($Result, $Now);
    }

    /**
     * Antworten nach dem Schlüsselwechsel: Zeitabgleich, Abfragen, Meldungen, Service Request.
     */
    private function handleOnline(VdsSessionResult $Result, VdsFrameSecurIp $Frame, float $Now): void
    {
        $this->Pairs++;
        $HasMessage = false;
        $Confirm = false;
        switch ($Frame->Ik) {
            case VdsIk::ServiceRequest:
                $this->Burst = max($this->Burst, random_int(3, 10));
                break;
            case VdsIk::Data:
                $Records = VdsRecordParser::parse($Frame->Payload);
                $Telegram = new VdsTelegram($Records, $this->Identifier, 0);
                $Info = $Telegram->record(VdsRecordType::DeviceId)?->toDeviceId();
                if ($Info !== null) {
                    $Result->DeviceInfo = $Info;
                }
                $Message = $Telegram->record(VdsRecordType::Message);
                if ($Message !== null) {
                    // Die Quittung ist das nächste Telegramm, danach 3 bis 10 Abfragen ohne Pause.
                    $HasMessage = true;
                    $Result->Telegrams[] = $Telegram;
                    $this->Burst = max($this->Burst, random_int(3, 10));
                    $this->advance($Result, $Now);
                    $this->send($Result, $Now, VdsIk::Data, VdsRecordParser::build([VdsRecord::acknowledge($Message, VdsAckCode::Positive)]), $this->currentKey(), self::PollLength);
                    return;
                }
                $Status = $Telegram->record(VdsRecordType::Status);
                if (($Status !== null) && $this->AcknowledgeStatus) {
                    // Antwort auf eine Zustandsabfrage: wie eine Meldung quittieren (Versuch, siehe AcknowledgeStatus).
                    try {
                        $Acknowledge = VdsRecord::acknowledge(VdsRecord::message($Status->toMessage()), VdsAckCode::Positive);
                        $Result->Telegrams[] = $Telegram;
                        $Result->Notes[] = 'Status acknowledged';
                        $this->Burst = max($this->Burst, self::BurstAfterQueue);
                        $this->advance($Result, $Now);
                        $this->send($Result, $Now, VdsIk::Data, VdsRecordParser::build([$Acknowledge]), $this->currentKey(), self::PollLength);
                        return;
                    } catch (FrameFormatException $Exception) {
                        $Result->Notes[] = 'Status record not readable: ' . $Exception->getMessage();
                    }
                }
                if (($this->Phase !== self::PhaseTimeSync) && (count($Records) > 0) && ($Telegram->record(VdsRecordType::DeviceId) === null) && !$this->TimeSyncPending) {
                    $Result->Telegrams[] = $Telegram;
                    // Antwort auf eigene Sätze (Quittung, Fehlersatz, Blockstatus): mit einem Datentelegramm bestätigen, siehe ConfirmData.
                    $Confirm = $this->ConfirmData;
                }
                $this->TimeSyncPending = false;
                break;
            case VdsIk::Poll:
                break;
            case VdsIk::UnknownIk:
            case VdsIk::UnknownPk:
                $Result->Notes[] = sprintf('Device rejected the last frame (IK %02X)', $Frame->Ik);
                break;
            default:
                $Result->Notes[] = sprintf('Unknown information identifier %02X', $Frame->Ik);
        }
        $this->advance($Result, $Now);
        if ($this->Phase === self::PhaseTimeSync) {
            // Nach dem Zeitabgleich nennt die erste Abfrage die Überwachungszeit.
            $this->Phase = self::PhaseSupervision;
            $this->send($Result, $Now, VdsIk::Poll, pack('n', $this->SupervisionTime), $this->currentKey(), self::PollLength);
            return;
        }
        if ($Confirm && (count($this->Queue) === 0) && ($this->Phase === self::PhaseOnline)) {
            $Result->Notes[] = 'Answer confirmed with an empty data frame';
            $this->send($Result, $Now, VdsIk::Data, '', $this->currentKey(), self::PollLength);
            return;
        }
        // Wartende eigene Sätze (z. B. ein Schaltbefehl) gehen sofort raus, nicht erst nach der Pause.
        if (($this->Burst > 0) || ((count($this->Queue) > 0) && ($this->Phase === self::PhaseOnline))) {
            $this->Burst = max(0, $this->Burst - 1);
            $this->sendNext($Result, $Now);
            return;
        }
        $this->NextSend = $Now + $this->PollInterval;
    }

    /**
     * Die erste beantwortete Abfrage nach dem Zeitabgleich gibt die Meldungen frei.
     */
    private function advance(VdsSessionResult $Result, float $Now): void
    {
        if ($this->Phase === self::PhaseSupervision) {
            $this->Phase = self::PhaseOnline;
            $Result->Online = true;
            $Result->Notes[] = 'Connection established';
        }
    }

    /**
     * Sendet das nächste fällige Telegramm.
     */
    private function sendNext(VdsSessionResult $Result, float $Now): void
    {
        $this->NextSend = null;
        if ($this->Phase === self::PhaseKeyDelay) {
            $Device = $this->Devices[$this->Identifier] ?? null;
            if ($Device === null) {
                $this->close($Result, 'Device is no longer in the list');
                return;
            }
            if ($Device['Init']) {
                // Inbetriebnahme: neuer MASTER_KEY, verschlüsselt mit dem INIT_KEY.
                do {
                    $this->PendingKey = random_bytes(VdsCipher::MasterKeyLength);
                } while ($this->PendingKey === $this->currentKey());
                $this->Phase = self::PhaseMasterKey;
                $Result->Notes[] = 'Sending the new master key';
                $this->send($Result, $Now, VdsIk::KeyExchange, $this->keyPayload(VdsKeyControl::MasterKeySend, $this->PendingKey), $this->currentKey());
                return;
            }
            $this->Phase = self::PhaseSessionKey;
            $this->sendSessionKey($Result, $Now);
            return;
        }
        if ($this->Phase !== self::PhaseOnline) {
            return;
        }
        if (($this->Pairs >= self::SessionKeyPairs) || ($Now - $this->SessionKeyTime >= self::SessionKeyLifetime)) {
            $this->Rekey = true;
            $this->Phase = self::PhaseSessionKey;
            $this->sendSessionKey($Result, $Now);
            return;
        }
        if ($Now - $this->LastTimeSync >= self::TimeSyncInterval) {
            $this->sendTimeSync($Result, $Now);
            return;
        }
        if (count($this->Queue) > 0) {
            // Eigene Sätze; danach ohne Pause abfragen, damit die Antwort des Geräts (Quittung, Status) sofort kommt.
            $this->Burst = max($this->Burst, self::BurstAfterQueue);
            $this->send($Result, $Now, VdsIk::Data, array_shift($this->Queue), $this->currentKey(), self::PollLength);
            return;
        }
        $this->send($Result, $Now, VdsIk::Poll, pack('n', $this->SupervisionTime), $this->currentKey(), self::PollLength);
    }

    private function sendSessionKey(VdsSessionResult $Result, float $Now): void
    {
        $Current = $this->currentKey();
        do {
            $this->PendingKey = random_bytes(VdsCipher::keyLength($this->Encryption));
        } while (($this->PendingKey === $Current) || ($this->PendingKey === $this->masterKey()));
        $this->send($Result, $Now, VdsIk::KeyExchange, $this->keyPayload(VdsKeyControl::SessionKeySend, $this->PendingKey), $Current);
    }

    private function sendTimeSync(VdsSessionResult $Result, float $Now): void
    {
        $this->LastTimeSync = $Now;
        $this->TimeSyncPending = true;
        $Offset = intdiv((new \DateTimeImmutable('@' . (int) $Now))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->getOffset(), 60);
        $this->send($Result, $Now, VdsIk::Data, VdsRecordParser::build([VdsRecord::dateTimeUtc((int) $Now, $Offset)]), $this->currentKey(), self::PollLength);
    }

    /**
     * Nutzdaten des Schlüsselwechsels: Länge des Schlüssels in Bit (2), Kennung (1), Schlüssel mit dem niederwertigsten Byte zuerst.
     */
    private function keyPayload(int $Control, string $Key): string
    {
        return pack('nC', strlen($Key) * 8, $Control) . ($this->KeyDirect ? $Key : strrev($Key));
    }

    /**
     * MASTER_KEY bzw. INIT_KEY des Geräts in der Reihenfolge, in der das Gerät ihn nutzt.
     */
    private function masterKey(): string
    {
        $Device = $this->Devices[$this->Identifier] ?? null;
        if ($Device === null) {
            throw new ProtocolException('Device is no longer in the list');
        }
        // Der INIT_KEY liegt in der Reihenfolge der Richtlinie vor; nutzt das Gerät die eingetippte Reihenfolge, wird er gedreht.
        return ($Device['Init'] && $this->KeyDirect) ? strrev($Device['Key']) : $Device['Key'];
    }

    /**
     * Schlüssel, mit dem gerade gesendet wird.
     */
    private function currentKey(): string
    {
        return ($this->SessionKey !== '') ? $this->SessionKey : $this->masterKey();
    }

    private function send(VdsSessionResult $Result, float $Now, int $Ik, string $Payload, string $Key, int $MinLength = 0): void
    {
        $Result->Send[] = $this->Channel->build($Ik, $Payload, $Key, $MinLength);
        $this->LastSent = $Now;
        $this->Awaiting = true;
        $this->Deadline = $Now + $this->AnswerTimeout;
        $this->NextSend = null;
    }

    /**
     * Diagnose für ein nicht lesbares Telegramm: probiert die möglichen Lesarten von Schlüssel und IV und nennt die passenden.
     * Die Hinweise enthalten nur die Namen der Lesarten und die Kopffelder, nie Schlüsselmaterial.
     */
    private function probe(VdsSessionResult $Result, string $Raw): void
    {
        $Keys = [];
        if ($this->PendingKey !== '') {
            $Keys['new key'] = $this->PendingKey;
            $Keys['new key reversed'] = strrev($this->PendingKey);
        }
        try {
            $Keys['current key'] = $this->currentKey();
            $Keys['current key reversed'] = strrev($this->currentKey());
        } catch (ProtocolException $Exception) {
        }
        $Ivs = ['own last block' => $this->Channel->IvOwn, 'peer last block (expected)' => $this->Channel->IvPeer, 'IV0' => $this->ProbeIv0, 'sync response last block' => $this->ProbeSync, 'zero' => str_repeat("\0", VdsCipher::BlockSize)];
        $Found = false;
        foreach ($Keys as $KeyName => $Key) {
            if (strlen($Key) !== VdsCipher::keyLength(VdsFrameSecurIp::encryption($Raw))) {
                continue;
            }
            foreach ($Ivs as $IvName => $Iv) {
                if (strlen($Iv) !== VdsCipher::BlockSize) {
                    continue;
                }
                try {
                    $Frame = VdsFrameSecurIp::parse($Raw, $Key, $Iv);
                } catch (ProtocolException $Exception) {
                    continue;
                }
                if ($Frame->ChecksumValid) {
                    $Found = true;
                    $Result->Notes[] = sprintf('Probe: readable with %s and IV %s: PK %02X, IK %02X, TC %08X, RC %08X (own TC %08X), payload %d bytes, first bytes %s', $KeyName, $IvName, $Frame->Pk, $Frame->Ik, $Frame->Tc, $Frame->Rc, $this->Channel->Tc, strlen($Frame->Payload), bin2hex(substr($Frame->Payload, 0, 3)));
                }
            }
        }
        if (!$Found) {
            $Result->Notes[] = sprintf('Probe: not readable with any variant (encryption %02X, length %d, phase %d)', VdsFrameSecurIp::encryption($Raw), strlen($Raw), $this->Phase);
        }
    }

    private function close(VdsSessionResult $Result, string $Note): void
    {
        $Result->Notes[] = $Note;
        $Result->Disconnect = true;
        $this->Phase = self::PhaseClosed;
        $this->Awaiting = false;
        $this->NextSend = null;
        $this->SessionKey = '';
        $this->PendingKey = '';
        $this->Buffer = '';
        $this->Queue = [];
    }
}
