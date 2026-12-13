<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Ergebnis eines Schritts einer Verbindung: was zu senden ist, was empfangen wurde und ob zu trennen ist.
 */
class VdsSessionResult
{
    /** @var string[] Telegramme, die in dieser Reihenfolge an das Gerät zu senden sind */
    public array $Send = [];
    /** @var VdsTelegram[] Empfangene Datentelegramme */
    public array $Telegrams = [];
    /** @var string[] Hinweise für das Debug (englisch), nie mit Schlüsselmaterial */
    public array $Notes = [];
    /** Die Verbindung ist zu trennen. */
    public bool $Disconnect = false;
    /** Das Gerät hat in diesem Schritt ein gültiges Telegramm gesendet. */
    public bool $Alive = false;
    /** Konto, dessen Telegramm abgewiesen wurde (nicht in der Geräteliste oder falsche Schlüsselnummer), sonst leer. */
    public string $Rejected = '';
    /** Schlüsselnummer eines Telegramms mit falscher Prüfsumme (bei Nummern > 0 meist ein falscher Schlüssel), sonst -1. */
    public int $ChecksumErrorKeyNumber = -1;
    /** VdS-SecurIP: Das Telegramm des Geräts ließ sich mit dem hinterlegten Schlüssel nicht lesen. */
    public bool $KeyMismatch = false;
    /** VdS-SecurIP: neuer MASTER_KEY nach der Inbetriebnahme (Bytes, dauerhaft zu speichern, nie ausgeben), sonst leer. */
    public string $NewMasterKey = '';
    /** VdS-SecurIP: Das Gerät nutzt die Bytes des Schlüssels in der Reihenfolge der Leitung (zum MASTER_KEY zu speichern). */
    public bool $KeyDirect = false;
    /** Die Anmeldung ist in diesem Schritt abgeschlossen (alter Stand: Das Gerät hat seine Identnummer genannt). */
    public bool $Online = false;
    /** VdS-SecurIP: Geräteidentifikation aus dem Satz 57H (Device, Serial, Manufacturer, Model, Firmware), sonst null. */
    public ?array $DeviceInfo = null;
}

/**
 * Ablauf einer Verbindung nach VdS 2465-S2 aus Sicht der Empfangsstelle, ohne Symcon.
 *
 * Die Empfangsstelle sendet nach dem Verbinden den Verbindungsaufbau (IK 1), das Gerät antwortet (IK 2),
 * danach fragt die Empfangsstelle zyklisch ab (IK 3). Das Gerät antwortet mit IK 3 (nichts zu senden)
 * oder IK 4 (Sätze). Meldungen (Satz 02H) werden mit dem Satz 03H quittiert, Testmeldungen (40H) mit 41H und 50H.
 *
 * Eingaben sind empfangene Bytes und die aktuelle Zeit, Ausgaben stehen in VdsSessionResult. Das Objekt lässt sich
 * serialisieren; die Schlüssel gehören nicht zum Zustand und werden nach dem Laden mit setKeys() gesetzt.
 *
 * Ablauf, Zähler und Zeiten sind aus offenen Implementierungen nachvollzogen und mit keinem Gerät geprüft.
 */
class VdsSession
{
    public const PhaseIdle = 0;
    /** Verbindungsaufbau gesendet, Antwort steht aus. */
    public const PhaseConnecting = 1;
    public const PhaseRunning = 2;
    public const PhaseClosed = 3;

    /** Fenstergröße im Verbindungsaufbau. */
    private const WindowSize = "\x01";
    /** Abfragen ohne Pause nach einem Service Request des Geräts. */
    private const FastPollsAfterServiceRequest = 5;
    /** Abfragen ohne Pause nach eigenen Sätzen (Schaltbefehl, Statusabfrage). */
    private const FastPollsAfterQueue = 3;

    /** Pause zwischen zwei Abfragen in Sekunden. */
    public float $PollInterval;
    /** Wartezeit auf die Antwort in Sekunden, danach wird das letzte Telegramm wiederholt. */
    public float $AnswerTimeout;
    /** Wiederholungen ohne Antwort, danach wird getrennt. */
    public int $MaxRetries;
    /** Stehende Verbindung. Sonst hängt die Empfangsstelle an ihr letztes Datentelegramm den Satz FFH an. */
    public bool $Persistent = true;

    public int $Phase = self::PhaseIdle;
    /** Identnummer aus dem Satz 56H, leer bis zum ersten Telegramm mit diesem Satz. */
    public string $IdentNumber = '';
    /** Schlüsselnummer, mit der das Gerät sendet; 0 = unverschlüsselt. */
    public int $KeyNumber = 0;

    /** Nächster eigener Sendezähler. */
    private int $Tc = 0;
    /** Zuletzt empfangener Sendezähler des Geräts. */
    private int $TcReceived = 0;
    private string $Buffer = '';
    /** @var string[] Wartende Nutzdaten (je Eintrag ein Datentelegramm) */
    private array $Queue = [];
    /** @var string[] Zuletzt gesendete Telegramme für die Wiederholung */
    private array $LastSent = [];
    private int $Retries = 0;
    /** Zeitpunkt, zu dem die Antwort überfällig ist; 0 = es wird keine erwartet. */
    private float $AnswerDeadline = 0.0;
    /** Zeitpunkt der nächsten Abfrage; 0 = keine geplant. */
    private float $NextPoll = 0.0;
    private int $FastPolls = 0;

    /** @var array<int, string> Schlüsselnummer => Schlüssel (16 Bytes), nicht Teil des gespeicherten Zustands */
    private array $Keys = [];
    /** @var array<string, int>|null Konto => Schlüsselnummer; null = jede Identnummer annehmen. Nicht Teil des gespeicherten Zustands */
    private ?array $Accounts = null;

    public function __construct(float $PollInterval = 8.0, float $AnswerTimeout = 9.0, int $MaxRetries = 3)
    {
        $this->PollInterval = $PollInterval;
        $this->AnswerTimeout = $AnswerTimeout;
        $this->MaxRetries = $MaxRetries;
    }

    public function __serialize(): array
    {
        $State = get_object_vars($this);
        unset($State['Keys'], $State['Accounts']);
        return $State;
    }

    public function __unserialize(array $State): void
    {
        foreach ($State as $Name => $Value) {
            $this->{$Name} = $Value;
        }
        $this->Keys = [];
        $this->Accounts = null;
    }

    /**
     * Konto zu einer Identnummer: die Ziffern, links mit Nullen auf mindestens drei Stellen aufgefüllt.
     */
    public static function account(string $IdentNumber): string
    {
        return str_pad($IdentNumber, 3, '0', STR_PAD_LEFT);
    }

    /**
     * Setzt die Geräteliste. Telegramme anderer Identnummern oder mit einer anderen Schlüsselnummer werden
     * nicht quittiert, die Verbindung wird getrennt. Nach dem Laden eines gespeicherten Zustands erneut aufrufen.
     *
     * @param array<string, int>|null $Accounts Konto (siehe account()) => Schlüsselnummer; null = alle annehmen
     */
    public function setAccounts(?array $Accounts): void
    {
        $this->Accounts = $Accounts;
    }

    /**
     * Setzt die bekannten Schlüssel. Nach dem Laden eines gespeicherten Zustands erneut aufrufen.
     *
     * @param array<int, string> $Keys Schlüsselnummer => Schlüssel (16 Bytes)
     */
    public function setKeys(array $Keys): void
    {
        $this->Keys = $Keys;
    }

    /**
     * Das Gerät hat sich verbunden: Verbindungsaufbau senden.
     *
     * @param int|null $Tc Startwert des Sendezählers, ohne Angabe zufällig
     */
    public function connect(float $Now, ?int $Tc = null): VdsSessionResult
    {
        $Result = new VdsSessionResult();
        $this->Tc = ($Tc ?? random_int(0, 0xFFFFFFFF)) & 0xFFFFFFFF;
        $this->TcReceived = 0;
        $this->KeyNumber = 0;
        $this->IdentNumber = '';
        $this->Buffer = '';
        $this->Queue = [];
        $this->Retries = 0;
        $this->FastPolls = 0;
        $this->Phase = self::PhaseConnecting;
        // Der Verbindungsaufbau ist immer unverschlüsselt, der Empfangszähler ist 0.
        $Frame = new VdsFrameS2(VdsIk::Connect, $this->nextTc(), 0, self::WindowSize);
        $this->send($Result, [$Frame->build()], $Now);
        return $Result;
    }

    /**
     * Verarbeitet empfangene Bytes.
     */
    public function receive(string $Bytes, float $Now): VdsSessionResult
    {
        $Result = new VdsSessionResult();
        if (($this->Phase === self::PhaseIdle) || ($this->Phase === self::PhaseClosed)) {
            return $Result;
        }
        $this->Buffer .= $Bytes;
        try {
            $Frames = VdsFrameS2::extract($this->Buffer);
        } catch (FrameFormatException $Exception) {
            return $this->close($Result, $Exception->getMessage());
        }
        foreach ($Frames as $Raw) {
            $this->handleFrame($Raw, $Now, $Result);
            if ($Result->Disconnect) {
                break;
            }
        }
        return $Result;
    }

    /**
     * Zeitsteuerung: wiederholt das letzte Telegramm, wenn die Antwort ausbleibt, und sendet fällige Abfragen.
     */
    public function tick(float $Now): VdsSessionResult
    {
        $Result = new VdsSessionResult();
        if (($this->Phase === self::PhaseIdle) || ($this->Phase === self::PhaseClosed)) {
            return $Result;
        }
        if (($this->AnswerDeadline > 0) && ($Now >= $this->AnswerDeadline)) {
            $this->Retries++;
            if ($this->Retries > $this->MaxRetries) {
                return $this->close($Result, 'No answer after ' . $this->MaxRetries . ' retries');
            }
            $Result->Notes[] = 'No answer, repeating last frame (' . $this->Retries . ')';
            $Result->Send = $this->LastSent;
            $this->AnswerDeadline = $Now + $this->AnswerTimeout;
            return $Result;
        }
        if (($this->NextPoll > 0) && ($Now >= $this->NextPoll)) {
            $this->sendPoll($Result, $Now);
        }
        return $Result;
    }

    /**
     * Zeitpunkt, zu dem tick() das nächste Mal etwas zu tun hat; 0 = nichts geplant.
     */
    public function nextDue(): float
    {
        if (($this->Phase === self::PhaseIdle) || ($this->Phase === self::PhaseClosed)) {
            return 0.0;
        }
        return ($this->AnswerDeadline > 0) ? $this->AnswerDeadline : $this->NextPoll;
    }

    /**
     * Stellt Sätze für das Gerät in die Warteschlange. Sie gehen mit der nächsten Antwort des Geräts raus.
     *
     * @param VdsRecord[] $Records
     */
    public function queue(array $Records): void
    {
        $this->Queue[] = VdsRecordParser::build($Records);
        // Danach ohne Pause abfragen, damit die Antwort des Geräts (Quittung, Status) sofort kommt.
        $this->FastPolls = max($this->FastPolls, self::FastPollsAfterQueue);
    }

    /**
     * Zieht die nächste Abfrage vor, wenn gerade keine Antwort aussteht. Danach tick() aufrufen.
     */
    public function hurry(float $Now): void
    {
        if ($this->NextPoll > 0) {
            $this->NextPoll = $Now;
        }
    }

    /**
     * Wahr, sobald das Gerät seine Identnummer genannt hat und Sätze annehmen kann.
     */
    public function isOnline(): bool
    {
        return ($this->Phase === self::PhaseRunning) && ($this->IdentNumber !== '');
    }

    private function handleFrame(string $Raw, float $Now, VdsSessionResult $Result): void
    {
        try {
            $KeyNumber = VdsFrameS2::keyNumber($Raw);
            if (($KeyNumber > 0) && !isset($this->Keys[$KeyNumber])) {
                $this->close($Result, 'Unknown key number ' . $KeyNumber);
                return;
            }
            $Frame = VdsFrameS2::parse($Raw, $this->Keys[$KeyNumber] ?? '');
        } catch (ProtocolException $Exception) {
            $this->close($Result, $Exception->getMessage());
            return;
        }
        if (!$Frame->ChecksumValid) {
            // Keine Antwort: Nach Ablauf der Wartezeit wird das letzte Telegramm wiederholt.
            $Result->Notes[] = 'Checksum error' . (($KeyNumber > 0) ? ' (wrong key?)' : '');
            $Result->ChecksumErrorKeyNumber = $KeyNumber;
            return;
        }
        $Counted = !in_array($Frame->Ik, [VdsIk::Connect, VdsIk::ConnectResponse, VdsIk::ServiceRequest], true);
        if ($Counted && ($Frame->Rc !== $this->Tc)) {
            $Result->Notes[] = sprintf('Counter mismatch: received RC %08X, expected %08X', $Frame->Rc, $this->Tc);
            return;
        }
        // Beim Service Request bleibt der gemerkte Zähler des Geräts stehen.
        if ($Frame->Ik !== VdsIk::ServiceRequest) {
            $this->TcReceived = $Frame->Tc;
        }
        $this->KeyNumber = $Frame->KeyNumber;
        $this->Retries = 0;
        $Result->Alive = true;
        if ($Frame->Pk !== VdsPk::Legacy) {
            $Result->Notes[] = 'Unknown protocol identifier ' . $Frame->Pk;
            $this->send($Result, [$this->frame(VdsIk::UnknownPk), $this->frame(VdsIk::Poll)], $Now);
            return;
        }
        switch ($Frame->Ik) {
            case VdsIk::Connect:
                // Kommt vom Gerät nicht; ohne Wirkung.
                break;
            case VdsIk::ConnectResponse:
                $this->Phase = self::PhaseRunning;
                $this->sendPoll($Result, $Now);
                break;
            case VdsIk::Poll:
                $this->sendDataOrWait($Result, $Now);
                break;
            case VdsIk::Data:
                if ($this->handleData($Frame, $Result)) {
                    $this->sendDataOrWait($Result, $Now);
                }
                break;
            case VdsIk::UnknownIk:
            case VdsIk::UnknownPk:
                $Result->Notes[] = 'Device reports an unknown ' . (($Frame->Ik === VdsIk::UnknownIk) ? 'information' : 'protocol') . ' identifier';
                $this->wait($Now);
                break;
            case VdsIk::ServiceRequest:
                $this->FastPolls = self::FastPollsAfterServiceRequest;
                $this->sendPoll($Result, $Now);
                break;
            default:
                $Result->Notes[] = 'Unknown information identifier ' . $Frame->Ik;
                $this->send($Result, [$this->frame(VdsIk::UnknownIk), $this->frame(VdsIk::Poll)], $Now);
        }
    }

    /**
     * Wertet die Sätze eines Datentelegramms aus und stellt die Antwort an den Anfang der Warteschlange.
     *
     * @return bool false, wenn das Telegramm abgewiesen und die Verbindung geschlossen wurde
     */
    private function handleData(VdsFrameS2 $Frame, VdsSessionResult $Result): bool
    {
        try {
            $Records = VdsRecordParser::parse($Frame->Payload);
        } catch (FrameFormatException $Exception) {
            $Result->Notes[] = 'Records ignored: ' . $Exception->getMessage();
            return true;
        }
        // Erst die Identnummer lesen und prüfen, dann quittieren.
        $Known = $this->IdentNumber !== '';
        foreach ($Records as $Record) {
            if ($Record->Type === VdsRecordType::IdentNumber) {
                $this->IdentNumber = $Record->toIdentNumber();
            }
        }
        if ($this->Accounts !== null) {
            $Account = self::account($this->IdentNumber);
            if ($this->IdentNumber === '') {
                $this->close($Result, 'Telegram without ident number');
                return false;
            }
            if (!isset($this->Accounts[$Account])) {
                $Result->Rejected = $Account;
                $this->close($Result, 'Unknown ident number ' . $this->IdentNumber);
                return false;
            }
            if ($this->Accounts[$Account] !== $Frame->KeyNumber) {
                $Result->Rejected = $Account;
                $this->close($Result, 'Ident number ' . $this->IdentNumber . ' uses key number ' . $Frame->KeyNumber . ', expected ' . $this->Accounts[$Account]);
                return false;
            }
        }
        $Answer = [];
        $DisconnectRequested = false;
        foreach ($Records as $Record) {
            switch ($Record->Type) {
                case VdsRecordType::Message:
                    $Answer[] = VdsRecord::acknowledge($Record);
                    break;
                case VdsRecordType::Status:
                    // Antwort auf eine Zustandsabfrage: wie eine Meldung quittieren. Die Richtlinie verlangt das nicht; ein Gerät
                    // trennte bei VdS-SecurIP aber rund 25 s nach seiner Antwort, wenn nur weiter abgefragt wurde. Im alten Stand ungeprüft.
                    $Answer[] = VdsRecord::acknowledge($Record);
                    break;
                case VdsRecordType::TestMessage:
                    $Answer[] = VdsRecord::testAcknowledge();
                    $Answer[] = VdsRecord::dateTime(time());
                    break;
                case VdsRecordType::Disconnect:
                    $DisconnectRequested = true;
                    break;
            }
        }
        // Das Gerät braucht die Verbindung nicht mehr: bestätigen, wenn auch hier nichts mehr wartet.
        if ($DisconnectRequested && (count($this->Queue) === 0)) {
            $Answer[] = VdsRecord::disconnect();
        }
        if (count($Answer) > 0) {
            array_unshift($this->Queue, VdsRecordParser::build($Answer));
        }
        $Result->Telegrams[] = new VdsTelegram($Records, $this->IdentNumber, $Frame->KeyNumber);
        if (!$Known && ($this->IdentNumber !== '')) {
            // Erstes Telegramm mit Identnummer: Ab jetzt ist bekannt, welches Gerät verbunden ist.
            $Result->Online = true;
        }
        return true;
    }

    /**
     * Sendet das nächste wartende Datentelegramm oder plant die nächste Abfrage.
     */
    private function sendDataOrWait(VdsSessionResult $Result, float $Now): void
    {
        if (count($this->Queue) > 0) {
            $Payload = array_shift($this->Queue);
            $Disconnect = chr(0) . chr(VdsRecordType::Disconnect);
            if (!$this->Persistent && (count($this->Queue) === 0) && !str_ends_with($Payload, $Disconnect)) {
                $Payload .= $Disconnect;
            }
            $this->send($Result, [$this->frame(VdsIk::Data, $Payload)], $Now);
            return;
        }
        if ($this->FastPolls > 0) {
            $this->FastPolls--;
            $this->sendPoll($Result, $Now);
            return;
        }
        $this->wait($Now);
    }

    private function sendPoll(VdsSessionResult $Result, float $Now): void
    {
        $this->send($Result, [$this->frame(VdsIk::Poll)], $Now);
    }

    /**
     * Es wird keine Antwort erwartet, die nächste Abfrage folgt nach der Pause.
     */
    private function wait(float $Now): void
    {
        $this->AnswerDeadline = 0.0;
        $this->NextPoll = $Now + $this->PollInterval;
    }

    /**
     * @param string[] $Frames
     */
    private function send(VdsSessionResult $Result, array $Frames, float $Now): void
    {
        array_push($Result->Send, ...$Frames);
        $this->LastSent = $Frames;
        $this->AnswerDeadline = $Now + $this->AnswerTimeout;
        $this->NextPoll = 0.0;
    }

    /**
     * Baut ein Telegramm mit den aktuellen Zählern und der Schlüsselnummer des Geräts.
     */
    private function frame(int $Ik, string $Payload = ''): string
    {
        $Frame = new VdsFrameS2($Ik, $this->nextTc(), $this->TcReceived + 1, $Payload, $this->KeyNumber);
        return $Frame->build($this->Keys[$this->KeyNumber] ?? '');
    }

    private function nextTc(): int
    {
        $Tc = $this->Tc;
        $this->Tc = ($this->Tc + 1) & 0xFFFFFFFF;
        return $Tc;
    }

    private function close(VdsSessionResult $Result, string $Note): VdsSessionResult
    {
        $Result->Notes[] = $Note;
        $Result->Disconnect = true;
        $this->Phase = self::PhaseClosed;
        $this->AnswerDeadline = 0.0;
        $this->NextPoll = 0.0;
        $this->Queue = [];
        $this->Buffer = '';
        return $Result;
    }
}
