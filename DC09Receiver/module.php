<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/DC09Protocol.php';

eval('declare(strict_types=1);namespace DC09Receiver {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace DC09Receiver {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace DC09Receiver {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/ParentIOHelper.php') . '}');
eval('declare(strict_types=1);namespace DC09Receiver {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/SemaphoreHelper.php') . '}');

use SIADC09\Account;
use SIADC09\AccountException;
use SIADC09\DecryptException;
use SIADC09\Field;
use SIADC09\Frame;
use SIADC09\FrameBuilder;
use SIADC09\FrameFormatException;
use SIADC09\FrameSplitter;
use SIADC09\GUID;
use SIADC09\KeyFormat;
use SIADC09\Limits;
use SIADC09\MessageType;
use SIADC09\ReceiverFunction;
use SIADC09\UnknownAccount;

/**
 * DC09 Receiver: empfängt Meldungen von Alarmzentralen nach ANSI/SIA DC-09 per Server Socket (TCP)
 * oder UDP Socket, prüft und entschlüsselt sie, quittiert sie und verteilt sie an die Kinder.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.01
 *
 * @property int $ParentID ID des Parent
 * @property array $Streams TCP-Puffer je Verbindung (ClientIP:ClientPort => Daten)
 * @property array $Seen Gesehene Konten (Konto => Angaben), auch unbekannte
 * @property array $Counters Zähler der Meldungen je Ergebnis
 * @property array $Diagnostics Die letzten empfangenen Rahmen mit Ergebnis (für die Diagnosedaten)
 * @method int RegisterParent()
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 */
class DC09Receiver extends IPSModuleStrict
{
    use \DC09Receiver\BufferHelper;
    use \DC09Receiver\DebugHelper;
    use \DC09Receiver\Semaphore;
    use \DC09Receiver\InstanceStatus {
        \DC09Receiver\InstanceStatus::MessageSink as IOMessageSink;
        \DC09Receiver\InstanceStatus::RequestAction as IORequestAction;
    }

    /** Eigenschaften */
    private const PropertyAccounts = 'Accounts';
    private const PropertyUnknownAccount = 'UnknownAccount';
    /** Spalten der Kontenliste */
    private const ColumnAccount = 'Account';
    private const ColumnKey = 'Key';
    private const ColumnWindowPast = 'WindowPast';
    private const ColumnWindowFuture = 'WindowFuture';
    /** Status: Kontenliste fehlerhaft */
    private const StatusInvalidAccounts = IS_EBASE + 1;
    /** Typ der Verbindung im Server Socket */
    /** Feste Einstellungen des Server Sockets: ohne SSL (die Geräte senden ohne TLS), Verbindungen nicht protokollieren, Abbrüche nicht als Fehler melden */
    private const ServerSocketConfiguration = ['UseSSL' => false, 'LogConnections' => false, 'SilenceErrors' => true];

    private const SocketData = 0;
    private const SocketConnected = 1;
    private const SocketDisconnected = 2;
    /** Semaphoren */
    private const LockStreams = 'Streams';
    private const LockSeen = 'Seen';
    private const LockDiagnostics = 'Diagnostics';
    /** Anzahl der Rahmen in den Diagnosedaten und größte Länge eines Rahmens darin */
    private const DiagnosticsEntries = 50;
    private const DiagnosticsLength = 600;
    /** Zähler */
    private const CountAccepted = 'Accepted';
    private const CountDuplicate = 'Duplicate';
    private const CountFormat = 'Format';
    private const CountCrc = 'CRC';
    private const CountAccount = 'Account';
    private const CountKey = 'Key';
    private const CountContent = 'Content';
    private const CountTimestamp = 'Timestamp';

    /** @var array Angaben zum Rahmen, der gerade verarbeitet wird (für die Diagnosedaten) */
    private array $Trace = [];

    /**
     * Create
     *
     * @return void
     */
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString(self::PropertyAccounts, '[]');
        $this->RegisterPropertyInteger(self::PropertyUnknownAccount, UnknownAccount::Duh);
        $this->ParentID = 0;
        $this->Streams = [];
        $this->Seen = [];
        $this->Counters = [];
        // Die Diagnosedaten bleiben bei ApplyChanges erhalten, damit eine Änderung der Konfiguration den Verlauf nicht löscht.
        $this->Diagnostics = [];
    }

    /**
     * Server Socket (TCP) oder UDP Socket.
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
                    'initial'  => ['Open' => true] + self::ServerSocketConfiguration
                ],
                [
                    'moduleID' => GUID::UDPSocket,
                    'initial'  => ['Open' => true, 'BindIP' => '0.0.0.0']
                ]
            ]
        ]);
    }

    /**
     * GetConfigurationForParent
     *
     * Sperrt im Server Socket SSL (aus) sowie die Einstellungen zum Protokollieren von Verbindungen und zum Melden von Abbrüchen:
     * Die Zentralen bauen je Meldung eine Verbindung auf und wieder ab, das soll das Log nicht füllen.
     * Der UDP Socket kennt diese Einstellungen nicht.
     */
    public function GetConfigurationForParent(): string
    {
        $ParentID = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if (($ParentID > 0) && IPS_InstanceExists($ParentID) && (IPS_GetInstance($ParentID)['ModuleInfo']['ModuleID'] === GUID::ServerSocket)) {
            return json_encode(self::ServerSocketConfiguration);
        }
        return '{}';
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
        $this->Streams = [];
        $this->Seen = [];
        $this->Counters = [];

        parent::ApplyChanges();

        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        $this->RegisterParent();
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
        if ($this->IORequestAction($Ident, $Value)) {
            return;
        }
        echo sprintf($this->Translate('Invalid Ident: %s'), $Ident) . PHP_EOL;
    }

    /**
     * Daten vom UDP Socket (ein Rahmen je Paket) oder Server Socket (Datenstrom je Verbindung).
     *
     * @param string $JSONString
     * @return string
     */
    public function ReceiveData(string $JSONString): string
    {
        $Data = json_decode($JSONString, true);
        $ClientIP = (string) ($Data['ClientIP'] ?? '');
        $ClientPort = (int) ($Data['ClientPort'] ?? 0);
        $Buffer = (string) @hex2bin((string) ($Data['Buffer'] ?? ''));
        if (($Data['DataID'] ?? '') === GUID::UDPReceive) {
            $Frames = FrameSplitter::extract($Buffer);
            // Ein Paket ohne abschließendes CR ist trotzdem ein ganzer Rahmen.
            if (trim($Buffer) !== '') {
                $Frames[] = trim($Buffer);
            }
        } else {
            $Key = $ClientIP . ':' . $ClientPort;
            switch ((int) ($Data['Type'] ?? self::SocketData)) {
                case self::SocketConnected:
                    $this->SendDebug('Connected', $Key, 0);
                    $this->DropStream($Key);
                    return '';
                case self::SocketDisconnected:
                    $this->SendDebug('Disconnected', $Key, 0);
                    $this->DropStream($Key);
                    return '';
            }
            $Frames = $this->AppendStream($Key, $Buffer);
        }
        foreach ($Frames as $Line) {
            $this->ProcessFrame($Line, $ClientIP, $ClientPort);
        }
        return '';
    }

    /**
     * Liefert die Diagnosedaten als Data-URL: Der Formular-Button gibt sie per echo aus, die Konsole bietet sie zum Download an.
     * Enthalten sind die letzten Rahmen (auch entschlüsselt), Zähler, gesehene Konten und die Kontenliste ohne Schlüssel.
     *
     * @return string Data-URL (application/json, Base64)
     */
    public function GetDiagnostics(): string
    {
        $Accounts = [];
        foreach ($this->GetAccounts($Valid) as $Id => $Account) {
            $Accounts[] = [
                'Account'      => (string) $Id,
                // Nur die Schlüssellänge, nie der Schlüssel.
                'KeyBits'      => strlen($Account->Key) * 8,
                'WindowPast'   => $Account->WindowPast,
                'WindowFuture' => $Account->WindowFuture
            ];
        }
        $Seen = [];
        foreach ($this->Seen as $Id => $Entry) {
            unset($Entry['Hash']);
            $Seen[] = ['Account' => (string) $Id] + $Entry;
        }
        $Parent = [];
        $ParentID = $this->ParentID;
        if (($ParentID > 0) && IPS_InstanceExists($ParentID)) {
            $Instance = IPS_GetInstance($ParentID);
            $Configuration = json_decode(IPS_GetConfiguration($ParentID), true);
            $Parent = ['Module' => $Instance['ModuleInfo']['ModuleName'], 'Status' => $Instance['InstanceStatus']];
            // Nur unkritische Angaben des Sockets, keine Zertifikate oder Passwörter.
            foreach (['Port', 'BindPort', 'Open', 'UseSSL'] as $Name) {
                if (isset($Configuration[$Name])) {
                    $Parent[$Name] = $Configuration[$Name];
                }
            }
        }
        $Data = [
            'Module'           => static::class,
            'Created'          => date('c'),
            'Symcon'           => IPS_GetKernelVersion(),
            'Status'           => $this->GetStatus(),
            'Parent'           => $Parent,
            'UnknownAccount'   => $this->ReadPropertyInteger(self::PropertyUnknownAccount),
            'AccountListValid' => $Valid,
            'Accounts'         => $Accounts,
            'Seen'             => $Seen,
            'Counters'         => $this->Counters,
            'Frames'           => $this->Diagnostics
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
            foreach ($this->Seen as $Id => $Entry) {
                unset($Entry['Hash']);
                $Seen[] = [Field::Account => (string) $Id] + $Entry;
            }
            return json_encode(['Configured' => array_map('strval', array_keys($this->GetAccounts())), 'Seen' => $Seen]);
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
            $this->Streams = [];
        }
        $this->SetSummary($this->GetParentSummary());
        if (!$this->IsAccountListValid()) {
            $this->SetStatus(self::StatusInvalidAccounts);
            return;
        }
        $this->SetStatus(($State == IS_ACTIVE) ? IS_ACTIVE : IS_INACTIVE);
    }

    //################# PRIVATE

    /**
     * Prüft einen Rahmen, antwortet der Zentrale und verteilt die Meldung an die Kinder.
     */
    private function ProcessFrame(string $Line, string $ClientIP, int $ClientPort): void
    {
        $this->SendDebug('Receive', $Line, 0);
        $this->Trace = [
            'Time'     => date('c'),
            'Client'   => $ClientIP . ':' . $ClientPort,
            'Frame'    => self::Printable(substr($Line, 0, self::DiagnosticsLength)),
            'FrameHex' => bin2hex(substr($Line, 0, self::DiagnosticsLength)),
            'Result'   => '',
            'Response' => ''
        ];
        try {
            $Frame = Frame::parse($Line);
        } catch (FrameFormatException $Exception) {
            $this->Reject(self::CountFormat, 'Not a DC-09 frame');
            $this->StoreTrace();
            return;
        }
        try {
            $this->HandleFrame($Frame, $ClientIP, $ClientPort);
        } finally {
            if ($Frame->Plain !== '') {
                // Der entschlüsselte Inhalt enthält keinen Schlüssel, die Füllzeichen können beliebige Bytes sein.
                $this->SendDebug('Decrypted', self::Printable($Frame->Plain), 0);
                $this->Trace['Plain'] = self::Printable($Frame->Plain);
                $this->Trace['PlainHex'] = bin2hex($Frame->Plain);
            }
            $this->StoreTrace();
        }
    }

    /**
     * Prüft einen gelesenen Rahmen, antwortet der Zentrale und verteilt die Meldung an die Kinder.
     */
    private function HandleFrame(Frame $Frame, string $ClientIP, int $ClientPort): void
    {
        if (!$Frame->isCrcValid()) {
            // Rahmen mit falscher Prüfsumme werden nicht beantwortet, die Zentrale wiederholt sie.
            $this->Reject(self::CountCrc, 'Wrong CRC');
            return;
        }
        if (!$Frame->isLengthValid()) {
            $this->SendDebug('Notice', 'Wrong length in frame', 0);
        }
        if ($Frame->isResponse()) {
            $this->Reject(self::CountFormat, 'Frame is a response');
            return;
        }
        $Now = time();
        $Accounts = $this->GetAccounts();
        $Account = $Accounts[$Frame->Account] ?? null;

        if ($Frame->Encrypted) {
            if (($Account === null) || !$Account->isEncrypted()) {
                $this->Remember($Frame, $ClientIP, $Account !== null, $Now);
                if ($Account === null) {
                    $this->RejectUnknownAccount($Frame, $ClientIP, $ClientPort, $Now);
                } else {
                    $this->Reject(self::CountKey, 'Encrypted message for account without key: ' . $Frame->Account);
                    $this->Send(FrameBuilder::duh($Frame, '', $Now), $ClientIP, $ClientPort);
                }
                return;
            }
            try {
                $Frame->decode($Account->Key);
            } catch (DecryptException $Exception) {
                // Ohne passenden Schlüssel ist der Absender nicht bestätigt, daher keine Antwort.
                $this->Remember($Frame, $ClientIP, true, $Now);
                $this->Reject(self::CountKey, 'Decryption failed for account ' . $Frame->Account);
                $this->LogMessage(sprintf($this->Translate('Account %s: The message could not be decrypted. Check the key.'), $Frame->Account), KL_WARNING);
                return;
            } catch (FrameFormatException $Exception) {
                $this->Remember($Frame, $ClientIP, true, $Now);
                $this->Reject(self::CountContent, $Exception->getMessage());
                $this->Send(FrameBuilder::duh($Frame, $Account->Key, $Now), $ClientIP, $ClientPort);
                return;
            }
        } else {
            $ContentError = '';
            try {
                $Frame->decode();
            } catch (FrameFormatException $Exception) {
                $ContentError = $Exception->getMessage();
            }
            // Das Konto kann auch nur in der Nutzlast stehen.
            $Account = $Accounts[$Frame->Account] ?? null;
            $this->Remember($Frame, $ClientIP, $Account !== null, $Now);
            if ($Account === null) {
                $this->RejectUnknownAccount($Frame, $ClientIP, $ClientPort, $Now);
                return;
            }
            if ($Account->isEncrypted()) {
                // Unverschlüsselte Meldungen für ein Konto mit Schlüssel könnten gefälscht sein.
                $this->Reject(self::CountKey, 'Unencrypted message for account with key: ' . $Frame->Account);
                $this->Send(FrameBuilder::duh($Frame, '', $Now), $ClientIP, $ClientPort);
                return;
            }
            if ($ContentError !== '') {
                $this->Reject(self::CountContent, $ContentError);
                $this->Send(FrameBuilder::duh($Frame, '', $Now), $ClientIP, $ClientPort);
                return;
            }
        }

        if (($Frame->Timestamp !== null) && !$Account->isTimestampValid($Frame->Timestamp, $Now)) {
            $this->Reject(self::CountTimestamp, 'Timestamp outside the time window: ' . gmdate('Y-m-d H:i:s', $Frame->Timestamp) . ' UTC');
            $this->Send(FrameBuilder::nak($Now), $ClientIP, $ClientPort);
            return;
        }

        // Erst quittieren, dann verteilen: Zentralen warten nur kurz auf die Antwort.
        $this->Send(FrameBuilder::ack($Frame, $Account->Key, $Now), $ClientIP, $ClientPort);
        $this->Remember($Frame, $ClientIP, true, $Now);
        if ($this->IsDuplicate($Frame)) {
            $this->Count(self::CountDuplicate);
            $this->Trace['Result'] = 'Duplicate: acknowledged, not distributed';
            $this->SendDebug('Duplicate', 'Sequence ' . $Frame->Sequence . ' of account ' . $Frame->Account . ' already processed', 0);
            return;
        }
        $this->Count(self::CountAccepted);
        $this->Trace['Result'] = 'Accepted';
        $this->Dispatch($Frame, $ClientIP, $Now);
    }

    /**
     * Verteilt eine angenommene Meldung an die Kinder.
     */
    private function Dispatch(Frame $Frame, string $ClientIP, int $Now): void
    {
        $Events = [];
        foreach ($Frame->Events as $Event) {
            $Events[] = get_object_vars($Event);
        }
        // Zusatzdaten mit einem Schlüssel (K) werden nicht weitergegeben.
        $ExtendedData = array_values(array_filter($Frame->ExtendedData, fn ($Item) => $Item['Id'] !== 'K'));
        $this->SendDebug('Message', $Frame->Account . ' ' . $Frame->Type . ' ' . $Frame->Data, 0);
        $Payload = [
            'DataID'            => GUID::ToChildren,
            Field::Account      => $Frame->Account,
            Field::Type         => $Frame->Type,
            Field::Sequence     => $Frame->Sequence,
            Field::Receiver     => $Frame->Receiver,
            Field::Line         => $Frame->Line,
            Field::Encrypted    => $Frame->Encrypted,
            Field::Timestamp    => $Frame->Timestamp ?? 0,
            Field::Received     => $Now,
            Field::Data         => $Frame->Data,
            Field::ExtendedData => $ExtendedData,
            Field::Events       => $Events,
            Field::ClientIP     => $ClientIP
        ];
        // Zentralen senden Texte auch als ISO-8859-1 , der Datenfluss verlangt UTF-8.
        array_walk_recursive($Payload, function (&$Value)
        {
            if (is_string($Value) && !mb_check_encoding($Value, 'UTF-8')) {
                $Value = mb_convert_encoding($Value, 'UTF-8', 'ISO-8859-1');
            }
        });
        $this->SendDataToChildren(json_encode($Payload));
    }

    /**
     * Sendet eine Antwort an die Zentrale.
     */
    private function Send(string $Raw, string $ClientIP, int $ClientPort): void
    {
        $this->SendDebug('Send', trim($Raw), 0);
        $this->Trace['Response'] = self::Printable(trim($Raw));
        if (!$this->HasActiveParent()) {
            return;
        }
        $this->SendDataToParent(json_encode([
            'DataID'     => GUID::SocketSend,
            'Buffer'     => bin2hex($Raw),
            'Type'       => self::SocketData,
            'ClientIP'   => $ClientIP,
            'ClientPort' => $ClientPort
        ]));
    }

    /**
     * Behandelt die Meldung eines Kontos, das nicht in der Kontenliste steht.
     */
    private function RejectUnknownAccount(Frame $Frame, string $ClientIP, int $ClientPort, int $Now): void
    {
        $this->Reject(self::CountAccount, 'Unknown account: ' . $Frame->Account);
        if ($this->ReadPropertyInteger(self::PropertyUnknownAccount) == UnknownAccount::Duh) {
            // Ohne Schlüssel kann die Antwort nur unverschlüsselt sein.
            $this->Send(FrameBuilder::duh($Frame, '', $Now), $ClientIP, $ClientPort);
        }
    }

    /**
     * Zählt eine abgewiesene Meldung und gibt den Grund im Debug aus.
     */
    private function Reject(string $Counter, string $Reason): void
    {
        $this->Count($Counter);
        $this->SendDebug('Rejected', $Reason, 0);
        $this->Trace['Result'] = 'Rejected: ' . $Reason;
    }

    /**
     * Hängt die Angaben zum verarbeiteten Rahmen an die Diagnosedaten an (nur im Speicher, begrenzte Anzahl).
     */
    private function StoreTrace(): void
    {
        $Locked = $this->lock(self::LockDiagnostics);
        $Entries = $this->Diagnostics;
        $Entries[] = $this->Trace;
        $this->Diagnostics = array_slice($Entries, -self::DiagnosticsEntries);
        if ($Locked) {
            $this->unlock(self::LockDiagnostics);
        }
        $this->Trace = [];
    }

    /**
     * Macht Bytes lesbar und zu gültigem UTF-8: Steuerzeichen werden zu Punkten, der Rest gilt als ISO-8859-1.
     */
    private static function Printable(string $Bytes): string
    {
        return mb_convert_encoding((string) preg_replace('/[\x00-\x1F\x7F-\x9F]/', '.', $Bytes), 'UTF-8', 'ISO-8859-1');
    }

    /**
     * Erhöht einen Zähler und gibt alle Zähler im Debug aus.
     */
    private function Count(string $Counter): void
    {
        $Counters = $this->Counters;
        $Counters[$Counter] = ($Counters[$Counter] ?? 0) + 1;
        $this->Counters = $Counters;
        $this->SendDebug('Counters', $Counters, 0);
    }

    /**
     * Merkt sich das Konto für den Konfigurator (nur im Speicher).
     */
    private function Remember(Frame $Frame, string $ClientIP, bool $Known, int $Now): void
    {
        if ($Frame->Account === '') {
            return;
        }
        $Locked = $this->lock(self::LockSeen);
        $Seen = $this->Seen;
        $Old = $Seen[$Frame->Account] ?? [];
        $Seen[$Frame->Account] = [
            'Known'           => $Known,
            Field::Type       => $Frame->Type,
            Field::Encrypted  => $Frame->Encrypted,
            Field::ClientIP   => $ClientIP,
            'LastSeen'        => $Now,
            'Hash'            => $Old['Hash'] ?? ''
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
     * Erkennt die Wiederholung der zuletzt angenommenen Meldung eines Kontos (z. B. weil die Quittung verloren ging).
     * Geprüft wird nur bei Meldungen mit Zeitstempel, da sich Meldungen ohne Zeitstempel gleichen können.
     */
    private function IsDuplicate(Frame $Frame): bool
    {
        if ($Frame->Timestamp === null) {
            return false;
        }
        $Hash = md5($Frame->Sequence . '|' . $Frame->Timestamp . '|' . $Frame->Type . '|' . $Frame->Data);
        $Locked = $this->lock(self::LockSeen);
        $Seen = $this->Seen;
        $Duplicate = ($Seen[$Frame->Account]['Hash'] ?? '') === $Hash;
        if (isset($Seen[$Frame->Account])) {
            $Seen[$Frame->Account]['Hash'] = $Hash;
            $this->Seen = $Seen;
        }
        if ($Locked) {
            $this->unlock(self::LockSeen);
        }
        return $Duplicate;
    }

    /**
     * Liefert die gültigen Konten der Kontenliste.
     *
     * @param null|bool $Valid wird auf false gesetzt, wenn die Liste ungültige oder doppelte Einträge hat
     *
     * @return Account[] Konto => Account
     */
    private function GetAccounts(?bool &$Valid = null): array
    {
        $Valid = true;
        $Accounts = [];
        $Rows = json_decode($this->ReadPropertyString(self::PropertyAccounts), true);
        if (!is_array($Rows)) {
            $Valid = false;
            return [];
        }
        foreach ($Rows as $Row) {
            try {
                $Account = new Account(
                    (string) ($Row[self::ColumnAccount] ?? ''),
                    trim((string) ($Row[self::ColumnKey] ?? '')),
                    KeyFormat::Hex,
                    (int) ($Row[self::ColumnWindowPast] ?? 40),
                    (int) ($Row[self::ColumnWindowFuture] ?? 20)
                );
            } catch (AccountException $Exception) {
                $Valid = false;
                continue;
            }
            if (isset($Accounts[$Account->Id])) {
                $Valid = false;
                continue;
            }
            $Accounts[$Account->Id] = $Account;
        }
        return $Accounts;
    }

    /**
     * Prüft die Kontenliste auf ungültige und doppelte Einträge.
     */
    private function IsAccountListValid(): bool
    {
        $Valid = true;
        $this->GetAccounts($Valid);
        return $Valid;
    }

    /**
     * Hängt Daten an den Puffer einer Verbindung und liefert die vollständigen Rahmen.
     *
     * @return string[]
     */
    private function AppendStream(string $Key, string $Data): array
    {
        $Locked = $this->lock(self::LockStreams);
        $Streams = $this->Streams;
        $Buffer = ($Streams[$Key] ?? '') . $Data;
        $Frames = FrameSplitter::extract($Buffer);
        if ($Buffer === '') {
            unset($Streams[$Key]);
        } else {
            $Streams[$Key] = $Buffer;
        }
        $this->Streams = $Streams;
        if ($Locked) {
            $this->unlock(self::LockStreams);
        }
        return $Frames;
    }

    /**
     * Verwirft den Puffer einer Verbindung (Verbindungsauf- und -abbau).
     */
    private function DropStream(string $Key): void
    {
        $Locked = $this->lock(self::LockStreams);
        $Streams = $this->Streams;
        unset($Streams[$Key]);
        $this->Streams = $Streams;
        if ($Locked) {
            $this->unlock(self::LockStreams);
        }
    }

    /**
     * Protokoll und Port des Parent für die Zusammenfassung.
     */
    private function GetParentSummary(): string
    {
        if (($this->ParentID <= 0) || !IPS_InstanceExists($this->ParentID)) {
            return '';
        }
        switch (IPS_GetInstance($this->ParentID)['ModuleInfo']['ModuleID']) {
            case GUID::UDPSocket:
                return 'UDP ' . IPS_GetProperty($this->ParentID, 'BindPort');
            case GUID::ServerSocket:
                return 'TCP ' . IPS_GetProperty($this->ParentID, 'Port');
        }
        return '';
    }
}
