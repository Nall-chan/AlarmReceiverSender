<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/DC09Protocol.php';
require_once dirname(__DIR__) . '/libs/VdsProtocol.php';

eval('declare(strict_types=1);namespace VdS2465Receiver {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace VdS2465Receiver {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace VdS2465Receiver {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/ParentIOHelper.php') . '}');
eval('declare(strict_types=1);namespace VdS2465Receiver {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/SemaphoreHelper.php') . '}');

use SIADC09\Account;
use SIADC09\AccountException;
use SIADC09\Event;
use SIADC09\Field;
use SIADC09\GUID;
use SIADC09\Limits;
use SIADC09\MessageType;
use SIADC09\ReceiverFunction;
use SIADC09\VdsCipher;
use SIADC09\VdsRecord;
use SIADC09\VdsRecordType;
use SIADC09\VdsSession;
use SIADC09\VdsSessionResult;
use SIADC09\VdsTelegram;

/**
 * VdS 2465 Receiver: Empfangsstelle für Übertragungsgeräte nach VdS 2465 über TCP/IP (Server Socket).
 * Baut je Verbindung den Dialog auf, fragt das Gerät zyklisch ab, quittiert Meldungen und verteilt sie an die Kinder.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.04
 *
 * @property int $ParentID ID des Parent
 * @property array $Sessions Zustand je Verbindung (ClientIP:ClientPort => VdsSession)
 * @property array $Seen Gesehene Konten (Konto => Angaben), auch unbekannte
 * @property array $Alive Letztes verteiltes Lebenszeichen je Konto (Konto => Unix-Zeit)
 * @property array $Counters Zähler je Ergebnis
 * @property array $Diagnostics Die letzten Schritte mit Ergebnis (für die Diagnosedaten)
 * @method int RegisterParent()
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 */
class VdS2465Receiver extends IPSModuleStrict
{
    use \VdS2465Receiver\BufferHelper;
    use \VdS2465Receiver\DebugHelper;
    use \VdS2465Receiver\Semaphore;
    use \VdS2465Receiver\InstanceStatus {
        \VdS2465Receiver\InstanceStatus::MessageSink as IOMessageSink;
        \VdS2465Receiver\InstanceStatus::RequestAction as IORequestAction;
    }

    /** Eigenschaften */
    private const PropertyDevices = 'Devices';
    private const PropertyPollInterval = 'PollInterval';
    /** Spalten der Geräteliste */
    private const ColumnAccount = 'Account';
    private const ColumnKeyNumber = 'KeyNumber';
    private const ColumnKey = 'Key';
    /** Timer für Abfragen und Wiederholungen */
    private const TimerPoll = 'Poll';
    /** Status: Geräteliste fehlerhaft */
    private const StatusInvalidDevices = IS_EBASE + 1;
    /** Typ der Verbindung im Server Socket */
    private const SocketData = 0;
    private const SocketConnected = 1;
    private const SocketDisconnected = 2;
    /** Semaphoren */
    private const LockSessions = 'Sessions';
    private const LockSeen = 'Seen';
    private const LockDiagnostics = 'Diagnostics';
    /** Anzahl der Einträge in den Diagnosedaten */
    private const DiagnosticsEntries = 50;
    /** Wartezeit auf die Antwort des Geräts in Sekunden und Wiederholungen */
    /** Feste Einstellungen des Server Sockets: ohne SSL (die Geräte senden ohne TLS), Verbindungen nicht protokollieren, Abbrüche nicht als Fehler melden */
    private const ParentConfiguration = ['UseSSL' => false, 'LogConnections' => false, 'SilenceErrors' => true];
    private const AnswerTimeout = 5.0;
    private const MaxRetries = 3;
    /** Kürzester Abstand des Timers in Millisekunden */
    private const MinTimerInterval = 50;
    /** Abstand in Sekunden, in dem eine stehende Verbindung als Lebenszeichen an die Kinder gemeldet wird */
    private const AliveInterval = 30;
    /** Weicht die Zeit des Geräts höchstens so viele Sekunden ab, gilt die Zeit des Empfangs. */
    private const ClockTolerance = 90;
    /** Zähler */
    private const CountConnections = 'Connections';
    private const CountMessages = 'Messages';
    private const CountTests = 'Tests';
    private const CountRejected = 'Rejected';
    private const CountDisconnected = 'Disconnected';
    /** Bezeichnungen der Gerätemerkmale (Satz 59H) */
    private const FeatureNames = [0 => 'MAC', 1 => 'IMEI', 2 => 'SIM', 3 => 'Phone'];

    /** Ersetzt in den Unit-Tests die Uhr: liefert die aktuelle Zeit als Unix-Zeit mit Nachkommastellen. */
    public static ?\Closure $Clock = null;

    /**
     * Create
     *
     * @return void
     */
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString(self::PropertyDevices, '[]');
        $this->RegisterPropertyInteger(self::PropertyPollInterval, 3);
        $this->RegisterTimer(self::TimerPoll, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . self::TimerPoll . '", true);');
        $this->ParentID = 0;
        $this->Sessions = [];
        $this->Seen = [];
        $this->Alive = [];
        $this->Counters = [];
        // Die Diagnosedaten bleiben bei ApplyChanges erhalten, damit eine Änderung der Konfiguration den Verlauf nicht löscht.
        $this->Diagnostics = [];
    }

    /**
     * Server Socket (TCP).
     *
     * @return string
     */
    public function GetCompatibleParents(): string
    {
        return json_encode([
            'type'    => 'require',
            'modules' => [
                [
                    'moduleID' => GUID::ServerSocket,
                    'initial'  => ['Open' => true] + self::ParentConfiguration
                ]
            ]
        ]);
    }

    /**
     * GetConfigurationForParent
     *
     * Sperrt im Server Socket SSL (aus) sowie die Einstellungen zum Protokollieren von Verbindungen und zum Melden von Abbrüchen:
     * Die Geräte bauen ihre Verbindung von sich aus ab und wieder auf, das soll das Log nicht füllen.
     */
    public function GetConfigurationForParent(): string
    {
        return json_encode(self::ParentConfiguration);
    }

    /**
     * ApplyChanges
     *
     * @return void
     */
    public function ApplyChanges(): void
    {
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
        $this->SetTimerInterval(self::TimerPoll, 0);
        $Ready = IPS_GetKernelRunlevel() == KR_READY;
        // Bestehende Verbindungen lassen sich mit neuer Konfiguration nicht fortsetzen: trennen, die Geräte verbinden sich neu.
        $Old = $this->Sessions;
        $this->Sessions = [];
        $this->Seen = [];
        $this->Alive = [];
        $this->Counters = [];

        parent::ApplyChanges();

        if (!$Ready) {
            return;
        }
        $this->RegisterParent();
        if ($this->HasActiveParent()) {
            foreach (array_keys($Old) as $Key) {
                $this->Disconnect((string) $Key);
            }
        }
        $this->IOChangeState($this->HasActiveParent() ? IS_ACTIVE : IS_INACTIVE);
    }

    /**
     * MessageSink
     *
     * @param  int $TimeStamp
     * @param  int $SenderID
     * @param  int $Message
     * @param  array $Data
     * @return void
     */
    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message == IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        $this->IOMessageSink($TimeStamp, $SenderID, $Message, $Data);
    }

    /**
     * RequestAction
     *
     * @param  string $Ident
     * @param  mixed $Value
     * @return void
     */
    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($Ident === self::TimerPoll) {
            $this->Tick();
            return;
        }
        if ($this->IORequestAction($Ident, $Value)) {
            return;
        }
        echo sprintf($this->Translate('Invalid Ident: %s'), $Ident) . PHP_EOL;
    }

    /**
     * Daten vom Server Socket: Verbinden, Trennen und Datenstrom je Verbindung.
     *
     * @param string $JSONString
     * @return string
     */
    public function ReceiveData(string $JSONString): string
    {
        $Data = json_decode($JSONString, true);
        $Key = (string) ($Data['ClientIP'] ?? '') . ':' . (int) ($Data['ClientPort'] ?? 0);
        $Now = $this->Now();
        switch ((int) ($Data['Type'] ?? self::SocketData)) {
            case self::SocketConnected:
                $this->SendDebug('Connected', $Key, 0);
                $this->Count(self::CountConnections);
                $this->Step($Key, 'Connect', '', $Now, true, fn (VdsSession $Session): VdsSessionResult => $Session->connect($Now));
                break;
            case self::SocketDisconnected:
                $this->SendDebug('Disconnected', $Key, 0);
                $this->DropSession($Key);
                $this->StoreTrace(['Time' => date('c'), 'Client' => $Key, 'Step' => 'Disconnected by device', 'Received' => '', 'Sent' => [], 'Notes' => [], 'Telegrams' => [], 'Closed' => true]);
                break;
            default:
                $Bytes = (string) @hex2bin((string) ($Data['Buffer'] ?? ''));
                $this->SendDebug('Receive ' . $Key, $Bytes, 1);
                $this->Step($Key, 'Receive', $Bytes, $Now, false, fn (VdsSession $Session): VdsSessionResult => $Session->receive($Bytes, $Now));
        }
        $this->UpdateTimer();
        return '';
    }

    /**
     * Liefert die Diagnosedaten als Data-URL: Der Formular-Button gibt sie per echo aus, die Konsole bietet sie zum Download an.
     * Enthalten sind die letzten Schritte der Verbindungen (empfangene und gesendete Telegramme, ausgewertete Sätze),
     * Zähler, gesehene Konten und die Geräteliste ohne Schlüssel.
     *
     * @return string Data-URL (application/json, Base64)
     */
    public function GetDiagnostics(): string
    {
        $Devices = [];
        foreach ($this->GetDevices($Valid) as $Account => $Device) {
            // Nur die Schlüsselnummer, nie der Schlüssel.
            $Devices[] = ['Account' => (string) $Account, 'KeyNumber' => $Device[self::ColumnKeyNumber]];
        }
        $Seen = [];
        foreach ($this->Seen as $Account => $Entry) {
            $Seen[] = ['Account' => (string) $Account] + $Entry;
        }
        $Connections = [];
        foreach ($this->Sessions as $Key => $Session) {
            $Connections[] = ['Client' => (string) $Key, 'Account' => ($Session->IdentNumber !== '') ? VdsSession::account($Session->IdentNumber) : '', 'KeyNumber' => $Session->KeyNumber, 'Phase' => $Session->Phase];
        }
        $Parent = [];
        $ParentID = $this->ParentID;
        if (($ParentID > 0) && IPS_InstanceExists($ParentID)) {
            $Instance = IPS_GetInstance($ParentID);
            $Configuration = json_decode(IPS_GetConfiguration($ParentID), true);
            $Parent = ['Module' => $Instance['ModuleInfo']['ModuleName'], 'Status' => $Instance['InstanceStatus']];
            // Nur unkritische Angaben des Sockets, keine Zertifikate oder Passwörter.
            foreach (['Port', 'Open', 'UseSSL'] as $Name) {
                if (isset($Configuration[$Name])) {
                    $Parent[$Name] = $Configuration[$Name];
                }
            }
        }
        $Data = [
            'Module'          => static::class,
            'Created'         => date('c'),
            'Symcon'          => IPS_GetKernelVersion(),
            'Status'          => $this->GetStatus(),
            'Parent'          => $Parent,
            'PollInterval'    => $this->ReadPropertyInteger(self::PropertyPollInterval),
            'DeviceListValid' => $Valid,
            'Devices'         => $Devices,
            'Connections'     => $Connections,
            'Seen'            => $Seen,
            'Counters'        => $this->Counters,
            'Steps'           => $this->Diagnostics
        ];
        return 'data:application/json;base64,' . base64_encode((string) json_encode($Data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Anfragen der Kinder.
     *
     * @param string $JSONString
     * @return string
     */
    public function ForwardData(string $JSONString): string
    {
        $Data = json_decode($JSONString, true);
        if (($Data['Function'] ?? '') === ReceiverFunction::GetAccounts) {
            // Rein numerische Kontonummern werden als Array-Schlüssel zu Zahlen, daher Listen mit Zeichenketten.
            $Seen = [];
            foreach ($this->Seen as $Account => $Entry) {
                $Seen[] = [Field::Account => (string) $Account] + $Entry;
            }
            return json_encode(['Configured' => array_map('strval', array_keys($this->GetDevices())), 'Seen' => $Seen]);
        }
        return '';
    }

    //################# PROTECTED

    /**
     * Wird vom InstanceStatus-Trait bei Statusänderungen des Parent aufgerufen.
     *
     * @param int $State Neuer Status des Parent.
     */
    protected function IOChangeState(int $State): void
    {
        if ($State != IS_ACTIVE) {
            $this->Sessions = [];
            $this->SetTimerInterval(self::TimerPoll, 0);
        }
        $this->SetSummary($this->GetParentSummary());
        $Valid = true;
        $this->GetDevices($Valid);
        if (!$Valid) {
            $this->SetStatus(self::StatusInvalidDevices);
            return;
        }
        $this->SetStatus(($State == IS_ACTIVE) ? IS_ACTIVE : IS_INACTIVE);
    }

    //################# PRIVATE

    /**
     * Timer: wiederholt unbeantwortete Telegramme und sendet fällige Abfragen aller Verbindungen.
     */
    private function Tick(): void
    {
        $Now = $this->Now();
        foreach (array_keys($this->Sessions) as $Key) {
            $this->Step((string) $Key, 'Timer', '', $Now, false, fn (VdsSession $Session): VdsSessionResult => $Session->tick($Now));
        }
        $this->UpdateTimer();
    }

    /**
     * Führt einen Schritt einer Verbindung aus: Zustand laden, Aktion ausführen, senden, Zustand speichern, Ergebnis auswerten.
     *
     * @param bool     $Create Neue Verbindung anlegen (Verbindungsaufbau)
     * @param callable $Action Aktion mit der Verbindung, liefert VdsSessionResult
     */
    private function Step(string $Key, string $Name, string $Bytes, float $Now, bool $Create, callable $Action): void
    {
        $Devices = $this->GetDevices();
        $Locked = $this->lock(self::LockSessions);
        try {
            $Sessions = $this->Sessions;
            if ($Create) {
                $Sessions[$Key] = new VdsSession((float) max(1, $this->ReadPropertyInteger(self::PropertyPollInterval)), self::AnswerTimeout, self::MaxRetries);
            }
            if (!isset($Sessions[$Key])) {
                // Verbindung ohne Zustand (z. B. nach dem Ändern der Konfiguration): trennen, das Gerät verbindet sich neu.
                $this->SendDebug('Unknown connection', $Key, 0);
                $this->Disconnect($Key);
                return;
            }
            /** @var VdsSession $Session */
            $Session = $Sessions[$Key];
            $Keys = [];
            $Accounts = [];
            foreach ($Devices as $Account => $Device) {
                $Accounts[(string) $Account] = $Device[self::ColumnKeyNumber];
                if ($Device[self::ColumnKeyNumber] > 0) {
                    $Keys[$Device[self::ColumnKeyNumber]] = $Device[self::ColumnKey];
                }
            }
            $Session->setKeys($Keys);
            $Session->setAccounts($Accounts);
            /** @var VdsSessionResult $Result */
            $Result = $Action($Session);
            foreach ($Result->Send as $Frame) {
                $this->Send($Key, $Frame);
            }
            if ($Result->Disconnect) {
                unset($Sessions[$Key]);
                $this->Disconnect($Key);
            } else {
                $Sessions[$Key] = $Session;
            }
            $this->Sessions = $Sessions;
        } finally {
            if ($Locked) {
                $this->unlock(self::LockSessions);
            }
        }
        $this->Evaluate($Key, $Name, $Bytes, $Now, $Session, $Result);
    }

    /**
     * Wertet das Ergebnis eines Schritts aus: Debug, Diagnosedaten, gesehene Konten, Verteilen an die Kinder.
     */
    private function Evaluate(string $Key, string $Name, string $Bytes, float $Now, VdsSession $Session, VdsSessionResult $Result): void
    {
        $ClientIP = substr($Key, 0, (int) strrpos($Key, ':'));
        $Account = ($Session->IdentNumber !== '') ? VdsSession::account($Session->IdentNumber) : '';
        foreach ($Result->Notes as $Note) {
            $this->SendDebug('Notice ' . $Key, $Note, 0);
        }
        $Quiet = ($Name === 'Timer') && (count($Result->Notes) === 0);
        if (!$Quiet && (($Bytes !== '') || (count($Result->Notes) > 0) || (count($Result->Telegrams) > 0) || ($Name === 'Connect'))) {
            $Telegrams = [];
            foreach ($Result->Telegrams as $Telegram) {
                $Records = [];
                foreach ($Telegram->Records as $Record) {
                    $Records[] = sprintf('%02X:%s', $Record->Type, bin2hex($Record->Data));
                }
                $Telegrams[] = ['Account' => $Account, 'KeyNumber' => $Telegram->KeyNumber, 'Text' => $Telegram->text(), 'Records' => $Records];
            }
            // Abfragen ohne Inhalt füllen die Diagnosedaten nicht: nur Schritte mit Sätzen, Hinweisen oder Verbindungsaufbau.
            if (($Name === 'Connect') || (count($Result->Notes) > 0) || (count($Telegrams) > 0)) {
                $this->StoreTrace([
                    'Time'      => date('c'),
                    'Client'    => $Key,
                    'Step'      => $Name,
                    'Received'  => bin2hex($Bytes),
                    'Sent'      => array_map('bin2hex', $Result->Send),
                    'Notes'     => $Result->Notes,
                    'Telegrams' => $Telegrams,
                    'Closed'    => $Result->Disconnect
                ]);
            }
        }
        if ($Result->ChecksumErrorKeyNumber > 0) {
            // Ohne lesbares Telegramm ist das Konto unbekannt, deshalb Absender und Schlüsselnummer nennen.
            $this->LogMessage(sprintf($this->Translate('Device %s, key number %d: The telegram could not be decrypted. Check the key.'), $ClientIP, $Result->ChecksumErrorKeyNumber), KL_WARNING);
        } elseif ($Result->ChecksumErrorKeyNumber === 0) {
            $this->LogMessage(sprintf($this->Translate('Device %s: Telegram with invalid checksum.'), $ClientIP), KL_WARNING);
        }
        if ($Result->Rejected !== '') {
            $this->Count(self::CountRejected);
            $this->Remember($Result->Rejected, $ClientIP, false, $Session->KeyNumber > 0, (int) $Now);
            $this->LogMessage(sprintf($this->Translate('Account %s: The connection was rejected. Check the device list and the key number.'), $Result->Rejected), KL_WARNING);
        } elseif ($Result->Disconnect) {
            $this->Count(self::CountDisconnected);
            if ($Account !== '') {
                $this->LogMessage(sprintf($this->Translate('Account %s: The connection was closed (%s).'), $Account, implode(', ', $Result->Notes)), KL_WARNING);
            }
        }
        if (($Account === '') || ($Result->Rejected !== '')) {
            return;
        }
        $Dispatched = false;
        foreach ($Result->Telegrams as $Telegram) {
            $this->Remember($Account, $ClientIP, true, $Telegram->KeyNumber > 0, (int) $Now);
            $this->Dispatch($Account, $Telegram, $ClientIP, (int) $Now);
            $Dispatched = true;
        }
        // Stehende Verbindung: Die Abfragen werden beantwortet, das gilt für die Kinder als Lebenszeichen.
        $Alive = $this->Alive;
        if ($Dispatched || ($Result->Alive && (($Alive[$Account] ?? 0) + self::AliveInterval <= (int) $Now))) {
            if (!$Dispatched) {
                $this->DispatchAlive($Account, $Session->KeyNumber > 0, $ClientIP, (int) $Now);
            }
            $Alive[$Account] = (int) $Now;
            $this->Alive = $Alive;
        }
    }

    /**
     * Verteilt ein Datentelegramm als Meldung an die Kinder.
     */
    private function Dispatch(string $Account, VdsTelegram $Telegram, string $ClientIP, int $Now): void
    {
        $Message = $Telegram->message();
        $Events = [];
        $Data = '';
        $ExtendedData = [];
        if ($Message !== null) {
            $this->Count(self::CountMessages);
            $Event = new Event();
            $Event->Format = MessageType::Vds;
            $Event->Code = sprintf('%02X', $Message->kind());
            $Event->Qualifier = $Message->isRestore() ? Event::VdsRestore : Event::VdsNew;
            $Event->Area = (string) $Message->Area;
            $Event->Zone = (string) $Message->Address;
            $Event->Text = $Telegram->text();
            $Events[] = get_object_vars($Event);
            $Record = $Telegram->record(VdsRecordType::Message) ?? $Telegram->record(VdsRecordType::MessageNoAck);
            $Data = strtoupper(bin2hex($Record->Data));
            $ExtendedData[] = ['Id' => 'Device', 'Value' => (string) $Message->Device];
            $ExtendedData[] = ['Id' => 'AddressSuffix', 'Value' => (string) $Message->AddressSuffix];
            $ExtendedData[] = ['Id' => 'AddressExtension', 'Value' => (string) $Message->AddressExtension];
            $ExtendedData[] = ['Id' => 'MessageType', 'Value' => sprintf('%02X', $Message->MessageType)];
        } elseif ($Telegram->isTestMessage()) {
            $this->Count(self::CountTests);
            $Event = new Event();
            $Event->Format = MessageType::Vds;
            // Die Testmeldung des alten Stands (Satz 40H) wird wie die Meldungsart 02H (Testmeldung) gemeldet.
            $Event->Code = '02';
            $Event->Qualifier = Event::VdsNew;
            $Event->Text = $Telegram->text();
            $Events[] = get_object_vars($Event);
            $Data = '40';
        }
        foreach ($Telegram->Records as $Record) {
            switch ($Record->Type) {
                case VdsRecordType::Manufacturer:
                    $ExtendedData[] = ['Id' => 'Manufacturer', 'Value' => $Record->toText()];
                    break;
                case VdsRecordType::PathStatus:
                    $ExtendedData[] = ['Id' => 'PathStatus', 'Value' => strtoupper(bin2hex($Record->Data))];
                    break;
                case VdsRecordType::TransportService:
                    $ExtendedData[] = ['Id' => 'TransportService', 'Value' => strtoupper(bin2hex($Record->Data))];
                    break;
                case VdsRecordType::Features:
                    foreach ($Record->toFeatures() as $Feature) {
                        $ExtendedData[] = ['Id' => (self::FeatureNames[$Feature['Type']] ?? ('Feature' . $Feature['Type'])) . $Feature['Index'], 'Value' => $Feature['Text']];
                    }
                    break;
            }
        }
        $Time = $Telegram->timestamp() ?? 0;
        // Die Uhr des Geräts zählt nur, wenn sie deutlich vom Empfang abweicht (nachgemeldete Meldung) und nicht unsinnig ist.
        if ((abs($Time - $Now) <= self::ClockTolerance) || ($Time > $Now) || ($Time < strtotime('2020-01-01'))) {
            $Time = 0;
        }
        $this->SendDebug('Message', $Account . ' ' . $Data . ' ' . $Telegram->text(), 0);
        $this->SendDataToChildren(json_encode([
            'DataID'            => GUID::ToChildren,
            Field::Account      => $Account,
            Field::Type         => MessageType::Vds,
            Field::Sequence     => '',
            Field::Receiver     => '',
            Field::Line         => '',
            Field::Encrypted    => $Telegram->KeyNumber > 0,
            Field::Timestamp    => $Time,
            Field::Received     => $Now,
            Field::Data         => $Data,
            Field::ExtendedData => $ExtendedData,
            Field::Events       => $Events,
            Field::ClientIP     => $ClientIP
        ], JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Meldet den Kindern, dass die Verbindung des Kontos steht (Lebenszeichen ohne Ereignis).
     */
    private function DispatchAlive(string $Account, bool $Encrypted, string $ClientIP, int $Now): void
    {
        $this->SendDataToChildren(json_encode([
            'DataID'            => GUID::ToChildren,
            Field::Account      => $Account,
            Field::Type         => MessageType::Supervision,
            Field::Sequence     => '',
            Field::Receiver     => '',
            Field::Line         => '',
            Field::Encrypted    => $Encrypted,
            Field::Timestamp    => 0,
            Field::Received     => $Now,
            Field::Data         => '',
            Field::ExtendedData => [],
            Field::Events       => [],
            Field::ClientIP     => $ClientIP
        ]));
    }

    /**
     * Sendet ein Telegramm an das Gerät der Verbindung.
     */
    private function Send(string $Key, string $Frame): void
    {
        $this->SendDebug('Send ' . $Key, $Frame, 1);
        $this->SendToSocket($Key, $Frame, self::SocketData);
    }

    /**
     * Lässt den Server Socket die Verbindung trennen.
     */
    private function Disconnect(string $Key): void
    {
        $this->SendDebug('Disconnect', $Key, 0);
        $this->SendToSocket($Key, '', self::SocketDisconnected);
    }

    private function SendToSocket(string $Key, string $Bytes, int $Type): void
    {
        if (!$this->HasActiveParent()) {
            return;
        }
        $Separator = (int) strrpos($Key, ':');
        $this->SendDataToParent(json_encode([
            'DataID'     => GUID::SocketSend,
            'Buffer'     => bin2hex($Bytes),
            'Type'       => $Type,
            'ClientIP'   => substr($Key, 0, $Separator),
            'ClientPort' => (int) substr($Key, $Separator + 1)
        ]));
    }

    /**
     * Verwirft den Zustand einer Verbindung (das Gerät hat getrennt).
     */
    private function DropSession(string $Key): void
    {
        $Locked = $this->lock(self::LockSessions);
        $Sessions = $this->Sessions;
        unset($Sessions[$Key]);
        $this->Sessions = $Sessions;
        if ($Locked) {
            $this->unlock(self::LockSessions);
        }
    }

    /**
     * Stellt den Timer auf den nächsten fälligen Schritt aller Verbindungen.
     */
    private function UpdateTimer(): void
    {
        $Due = 0.0;
        foreach ($this->Sessions as $Session) {
            $Next = $Session->nextDue();
            if (($Next > 0) && (($Due == 0.0) || ($Next < $Due))) {
                $Due = $Next;
            }
        }
        $this->SetTimerInterval(self::TimerPoll, ($Due > 0) ? max(self::MinTimerInterval, (int) ceil(($Due - $this->Now()) * 1000)) : 0);
    }

    private function Now(): float
    {
        return (self::$Clock !== null) ? (self::$Clock)() : microtime(true);
    }

    /**
     * Hängt einen Schritt an die Diagnosedaten an (nur im Speicher, begrenzte Anzahl).
     */
    private function StoreTrace(array $Trace): void
    {
        $Locked = $this->lock(self::LockDiagnostics);
        $Entries = $this->Diagnostics;
        $Entries[] = $Trace;
        $this->Diagnostics = array_slice($Entries, -self::DiagnosticsEntries);
        if ($Locked) {
            $this->unlock(self::LockDiagnostics);
        }
    }

    /**
     * Erhöht einen Zähler.
     */
    private function Count(string $Counter): void
    {
        $Counters = $this->Counters;
        $Counters[$Counter] = ($Counters[$Counter] ?? 0) + 1;
        $this->Counters = $Counters;
    }

    /**
     * Merkt sich das Konto für den Konfigurator (nur im Speicher).
     */
    private function Remember(string $Account, string $ClientIP, bool $Known, bool $Encrypted, int $Now): void
    {
        $Locked = $this->lock(self::LockSeen);
        $Seen = $this->Seen;
        $Seen[$Account] = [
            'Known'           => $Known,
            Field::Type       => MessageType::Vds,
            Field::Encrypted  => $Encrypted,
            Field::ClientIP   => $ClientIP,
            'LastSeen'        => $Now
        ];
        if (count($Seen) > Limits::MaxSeenAccounts) {
            uasort($Seen, fn ($a, $b) => $b['LastSeen'] <=> $a['LastSeen']);
            $Seen = array_slice($Seen, 0, Limits::MaxSeenAccounts, true);
        }
        $this->Seen = $Seen;
        if ($Locked) {
            $this->unlock(self::LockSeen);
        }
    }

    /**
     * Liefert die gültigen Zeilen der Geräteliste.
     *
     * @param null|bool $Valid wird auf false gesetzt, wenn die Liste ungültige oder doppelte Einträge hat
     *
     * @return array<string, array{KeyNumber: int, Key: string}> Konto => Schlüsselnummer und Schlüssel (Bytes)
     */
    private function GetDevices(?bool &$Valid = null): array
    {
        $Valid = true;
        $Devices = [];
        $KeyNumbers = [];
        $Rows = json_decode($this->ReadPropertyString(self::PropertyDevices), true);
        if (!is_array($Rows)) {
            $Valid = false;
            return [];
        }
        foreach ($Rows as $Row) {
            $IdentNumber = trim((string) ($Row[self::ColumnAccount] ?? ''));
            $KeyNumber = (int) ($Row[self::ColumnKeyNumber] ?? 0);
            $KeyHex = trim((string) ($Row[self::ColumnKey] ?? ''));
            $Key = '';
            try {
                // Die Identnummer hat 1 bis 12 Ziffern; als Konto gilt sie mit mindestens drei Stellen.
                if (!ctype_digit($IdentNumber) || (strlen($IdentNumber) > VdsRecord::MaxIdentDigits)) {
                    throw new AccountException('Invalid ident number');
                }
                $Account = Account::normalizeId(VdsSession::account($IdentNumber));
                if (($KeyNumber < 0) || ($KeyNumber > 0xFFFF)) {
                    throw new AccountException('Invalid key number');
                }
                if ($KeyNumber > 0) {
                    $Key = ctype_xdigit($KeyHex) ? (string) @hex2bin($KeyHex) : '';
                    if (!VdsCipher::isValidLegacyKey($Key) || isset($KeyNumbers[$KeyNumber])) {
                        throw new AccountException('Invalid key or duplicate key number');
                    }
                } elseif ($KeyHex !== '') {
                    throw new AccountException('Key without key number');
                }
                if (isset($Devices[$Account])) {
                    throw new AccountException('Duplicate account');
                }
            } catch (AccountException $Exception) {
                $Valid = false;
                continue;
            }
            if ($KeyNumber > 0) {
                $KeyNumbers[$KeyNumber] = true;
            }
            $Devices[$Account] = [self::ColumnKeyNumber => $KeyNumber, self::ColumnKey => $Key];
        }
        return $Devices;
    }

    /**
     * Port des Parent für die Zusammenfassung.
     */
    private function GetParentSummary(): string
    {
        if (($this->ParentID <= 0) || !IPS_InstanceExists($this->ParentID)) {
            return '';
        }
        if (IPS_GetInstance($this->ParentID)['ModuleInfo']['ModuleID'] === GUID::ServerSocket) {
            return 'TCP ' . IPS_GetProperty($this->ParentID, 'Port');
        }
        return '';
    }
}
