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
use SIADC09\VdsAckCode;
use SIADC09\VdsAddressExtension;
use SIADC09\VdsCipher;
use SIADC09\VdsMessage;
use SIADC09\VdsRecord;
use SIADC09\VdsRecordType;
use SIADC09\VdsSecurIpSession;
use SIADC09\VdsSession;
use SIADC09\VdsSessionResult;
use SIADC09\VdsTelegram;

/**
 * VdS 2465 Receiver: Empfangsstelle für Übertragungsgeräte nach VdS 2465 über TCP/IP (Server Socket).
 * Baut je Verbindung den Dialog auf, fragt das Gerät zyklisch ab, quittiert Meldungen und verteilt sie an die Kinder.
 * Je Instanz gilt ein Protokollstand: der bisherige Stand (z. B. VdS 2465-S2) oder VdS-SecurIP (VdS 2465-2). Die Empfangsstelle sendet
 * das erste Telegramm und muss den Stand deshalb vorher kennen.
 *
 * VdS-SecurIP: Der INIT_KEY entsteht auf Knopfdruck und wird einmal angezeigt; der MASTER_KEY entsteht bei der Inbetriebnahme.
 * Beide liegen nur im Attribut SecurIpKeys, nie in Eigenschaften, Debug oder Diagnosedaten.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.04
 *
 * @property int $ParentID ID des Parent
 * @property array $Sessions Zustand je Verbindung (ClientIP:ClientPort => VdsSession bzw. VdsSecurIpSession)
 * @property array $Seen Gesehene Konten (Konto => Angaben), auch unbekannte
 * @property array $Alive Letztes verteiltes Lebenszeichen je Konto (Konto => Unix-Zeit)
 * @property array $Counters Zähler je Ergebnis
 * @property array $Diagnostics Die letzten Schritte mit Ergebnis (für die Diagnosedaten)
 * @property array $Commands Schaltbefehle, die auf die Quittung des Geräts warten (Kennung => Account, Number, On, Result)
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
    private const PropertyProtocol = 'Protocol';
    /** Protokollstand: bisheriger Stand (z. B. VdS 2465-S2) oder VdS-SecurIP (VdS 2465-2) */
    private const ProtocolLegacy = 0;
    private const ProtocolSecurIp = 1;
    /** Attribut mit INIT_KEY bzw. MASTER_KEY je Identifikator (JSON: Identifikator => Key als Hex, Init, Direct) */
    private const AttributeSecurIpKeys = 'SecurIpKeys';
    private const KeyField = 'Key';
    private const KeyInit = 'Init';
    private const KeyDirect = 'Direct';
    /** Länge des Identifikators von VdS-SecurIP in Hex-Zeichen */
    private const IdentifierLength = 12;
    /** Wartezeit auf die Antwort des Geräts bei VdS-SecurIP in Sekunden; danach wird getrennt (keine Wiederholungen) */
    private const SecurIpAnswerTimeout = 10.0;
    /** Namen im Formular */
    private const FormHintLegacy = 'HintLegacy';
    private const FormHintSecurIp = 'HintSecurIp';
    private const FormPanel = 'SecurIpPanel';
    private const FormState = 'SecurIpState';
    private const FormButtonCreate = 'SecurIpCreate';
    private const FormButtonRestart = 'SecurIpRestart';
    /** Ab dieser Version meldet eine Liste die gewählte Zeile (onSelectionChanged) */
    private const SelectionEventVersion = '9.1';
    private const FormPopup = 'SecurIpPopup';
    private const FormResult = 'SecurIpResult';
    private const FormKey = 'SecurIpKey';
    private const FormChecksum = 'SecurIpChecksum';
    /** Länge des INIT_KEY in der Anzeige (32 Zweiergruppen mit Leerzeichen); dahinter folgt die Prüfsumme */
    private const InitKeyTextLength = 95;
    private const FormHint = 'SecurIpHint';
    /** Aktionen der Buttons im Formular */
    private const ActionCreateInitKey = 'CreateInitKey';
    private const ActionRestartCommissioning = 'RestartCommissioning';
    private const ActionSelectDevice = 'SelectDevice';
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
    private const LockCommands = 'Commands';
    /** Ergebnis eines Schaltbefehls ohne Fehlercode des Geräts */
    private const CommandFailed = VdsAckCode::UnknownError;
    /** Höchste Nummer eines Schaltausgangs im bisherigen Stand (Adresse mit einem Byte) */
    private const MaxLegacyOutput = 255;
    /** Texte zu den Rückmeldecodes eines abgelehnten Schaltbefehls */
    private const CommandErrors = [
        VdsAckCode::NotPossible         => 'not possible',
        VdsAckCode::Negative            => 'negative acknowledgement',
        VdsAckCode::UnknownAddress      => 'the output does not exist',
        VdsAckCode::FunctionNotPossible => 'the output cannot be switched remotely',
        VdsAckCode::OutOfRange          => 'value out of range'
    ];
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

    /** Wartezeit auf die Quittung eines Schaltbefehls in Sekunden */
    public static float $CommandTimeout = 10.0;

    /** Ersetzt in den Unit-Tests das Warten auf die Quittung eines Schaltbefehls (dort gibt es keinen zweiten Thread). */
    public static ?\Closure $Idle = null;

    /** Ersetzt in den Unit-Tests die Version von Symcon. */
    public static ?string $KernelVersion = null;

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
        $this->RegisterPropertyInteger(self::PropertyProtocol, self::ProtocolLegacy);
        $this->RegisterAttributeString(self::AttributeSecurIpKeys, '{}');
        $this->RegisterTimer(self::TimerPoll, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . self::TimerPoll . '", true);');
        $this->ParentID = 0;
        $this->Sessions = [];
        $this->Seen = [];
        $this->Alive = [];
        $this->Counters = [];
        $this->Commands = [];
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
        $this->Commands = [];

        parent::ApplyChanges();

        // Schlüssel von Geräten, die nicht mehr in der Liste stehen, werden verworfen; eine unlesbare Liste löscht nichts.
        if ($this->IsSecurIp()) {
            $Devices = $this->GetDevices($Valid);
            if ($Valid) {
                $Keys = $this->ReadSecurIpKeys();
                $Kept = array_filter($Keys, fn ($Identifier): bool => isset($Devices[$Identifier]), ARRAY_FILTER_USE_KEY);
                if (count($Kept) !== count($Keys)) {
                    $this->WriteSecurIpKeys($Kept);
                }
            }
        }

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
        if (($Ident === self::ActionCreateInitKey) || ($Ident === self::ActionRestartCommissioning)) {
            // Buttons des Formulars: Der INIT_KEY bzw. der Hinweis erscheint in einem Dialog, die Liste mit dem Stand wird aktualisiert.
            $InitKey = '';
            if ((string) $Value === '') {
                // Keine Zeile gewählt (vor Symcon 9.1 lassen sich die Buttons dafür nicht sperren)
                $Error = $this->Translate('Please select a device in the list first.');
            } else {
                $this->NewInitKey((string) $Value, $Ident === self::ActionRestartCommissioning, $Error, $InitKey);
            }
            // Der Schlüssel steht in einem Textfeld, damit er sich kopieren lässt; bei einem Fehler bleibt nur die Meldung.
            $this->UpdateFormField(self::FormResult, 'caption', ($Error !== '') ? $Error : sprintf($this->Translate('INIT_KEY of the device %s:'), $this->NormalizeIdentifier((string) $Value)));
            // Schlüssel und Prüfsumme getrennt: Viele Geräte errechnen die Prüfsumme bei der Eingabe selbst und zeigen sie zum Vergleich.
            $this->UpdateFormField(self::FormKey, 'value', substr($InitKey, 0, self::InitKeyTextLength));
            $this->UpdateFormField(self::FormKey, 'visible', $InitKey !== '');
            $this->UpdateFormField(self::FormChecksum, 'value', $this->ChecksumWord($InitKey));
            $this->UpdateFormField(self::FormChecksum, 'visible', $InitKey !== '');
            $this->UpdateFormField(self::FormHint, 'visible', $InitKey !== '');
            $this->UpdateFormField(self::FormPopup, 'visible', true);
            $this->RefreshStateList();
            if ($this->HasSelectionEvent()) {
                $this->UpdateButtons((string) $Value);
            }
            return;
        }
        if ($Ident === self::ActionSelectDevice) {
            // Zeile der Liste gewählt: nur der passende Button ist bedienbar.
            $this->UpdateButtons((string) $Value);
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
                $this->Step($Key, 'Connect', '', $Now, true, fn (VdsSession|VdsSecurIpSession $Session): VdsSessionResult => $Session->connect($Now));
                break;
            case self::SocketDisconnected:
                $this->SendDebug('Disconnected', $Key, 0);
                $Dropped = $this->DropSession($Key);
                $Notes = [];
                if (($Dropped instanceof VdsSecurIpSession) && ($Dropped->LastSent > 0)) {
                    // Zeigt, ob vor der Trennung Abfragen oder Antworten ausgeblieben sind.
                    $Notes[] = sprintf('Last frame sent %.1f s ago, last frame received %.1f s ago, phase %d, poll interval %.0f s, supervision time %d s', $Now - $Dropped->LastSent, $Now - $Dropped->LastReceived, $Dropped->Phase, $Dropped->PollInterval, $Dropped->SupervisionTime);
                    $this->SendDebug('Disconnected ' . $Key, $Notes[0], 0);
                }
                if ($Dropped instanceof VdsSecurIpSession) {
                    $this->RefreshStateList();
                }
                $this->StoreTrace(['Time' => date('c'), 'Client' => $Key, 'Step' => 'Disconnected by device', 'Received' => '', 'Sent' => [], 'Notes' => $Notes, 'Telegrams' => [], 'Closed' => true]);
                break;
            default:
                $Bytes = (string) @hex2bin((string) ($Data['Buffer'] ?? ''));
                $this->SendDebug('Receive ' . $Key, $Bytes, 1);
                $this->Step($Key, 'Receive', $Bytes, $Now, false, fn (VdsSession|VdsSecurIpSession $Session): VdsSessionResult => $Session->receive($Bytes, $Now));
        }
        $this->UpdateTimer();
        return '';
    }

    /**
     * GetConfigurationForm
     *
     * Passt das Formular an den Protokollstand an: Bei VdS-SecurIP entfallen Schlüsselnummer und Schlüssel der Liste,
     * dafür erscheint der Bereich zur Inbetriebnahme mit dem Stand je Gerät.
     *
     * @return string
     */
    public function GetConfigurationForm(): string
    {
        $Form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        if (!$this->IsSecurIp()) {
            return (string) json_encode($Form);
        }
        foreach ($Form['elements'] as &$Element) {
            switch ($Element['name'] ?? '') {
                case self::FormHintLegacy:
                    $Element['visible'] = false;
                    break;
                case self::FormHintSecurIp:
                    $Element['visible'] = true;
                    break;
                case self::PropertyDevices:
                    foreach ($Element['columns'] as &$Column) {
                        if ($Column['name'] === self::ColumnAccount) {
                            $Column['caption'] = 'Identifier';
                            $Column['edit']['validate'] = '^[0-9A-Fa-f]{1,' . self::IdentifierLength . '}$';
                        } else {
                            // Ohne edit fragt der Dialog der Zeile die Spalte nicht ab; save erhält die Werte für den bisherigen Stand.
                            $Column['visible'] = false;
                            $Column['save'] = true;
                            unset($Column['edit']);
                        }
                    }
                    unset($Column);
                    break;
            }
        }
        unset($Element);
        $Values = $this->SecurIpState();
        // Die Buttons gelten für die gewählte Zeile der Liste. Ab Symcon 9.1 meldet die Liste die Auswahl, die Buttons sind bis dahin gesperrt;
        // davor sind sie bedienbar, sobald es ein Gerät gibt, und ohne Auswahl erscheint ein Hinweis.
        $SelectionEvent = $this->HasSelectionEvent();
        $Enabled = !$SelectionEvent && (count($Values) > 0);
        foreach ($Form['actions'] as &$Action) {
            if (($Action['name'] ?? '') !== self::FormPanel) {
                continue;
            }
            $Action['visible'] = true;
            foreach ($Action['items'] as &$Item) {
                if (($Item['name'] ?? '') === self::FormState) {
                    $Item['values'] = $Values;
                    if ($SelectionEvent) {
                        $Item['onSelectionChanged'] = 'IPS_RequestAction($id, "' . self::ActionSelectDevice . '", $' . self::FormState . '["Identifier"]);';
                    }
                } elseif (($Item['type'] ?? '') === 'RowLayout') {
                    foreach ($Item['items'] as &$Button) {
                        $Button['enabled'] = $Enabled;
                    }
                    unset($Button);
                }
            }
            unset($Item);
        }
        unset($Action);
        return (string) json_encode($Form);
    }

    /**
     * Erzeugt für ein Gerät der Liste den INIT_KEY (VdS-SecurIP) und liefert ihn als Text zur Anzeige im Formular.
     * Der Schlüssel wird nur dieses eine Mal ausgegeben. Hat das Gerät schon einen Schlüssel, bleibt er unverändert (Fehlermeldung).
     *
     * @param string $Identifier Identifikator des Geräts (bis 12 Hex-Zeichen)
     *
     * @return string Text mit dem INIT_KEY im Format der Richtlinie, leer bei einem Fehler
     */
    public function CreateInitKey(string $Identifier): string
    {
        $Text = $this->NewInitKey($Identifier, false, $Error);
        if ($Error !== '') {
            echo $Error . PHP_EOL;
        }
        return $Text;
    }

    /**
     * Verwirft den Schlüssel eines Geräts (INIT_KEY oder MASTER_KEY), erzeugt einen neuen INIT_KEY und trennt die Verbindung des Geräts.
     * Das Gerät muss danach mit dem neuen INIT_KEY in Betrieb genommen werden.
     *
     * @param string $Identifier Identifikator des Geräts (bis 12 Hex-Zeichen)
     *
     * @return string Text mit dem INIT_KEY im Format der Richtlinie, leer bei einem Fehler
     */
    public function RestartCommissioning(string $Identifier): string
    {
        $Text = $this->NewInitKey($Identifier, true, $Error);
        if ($Error !== '') {
            echo $Error . PHP_EOL;
        }
        return $Text;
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
        $SecurIp = $this->IsSecurIp();
        $Keys = $SecurIp ? $this->ReadSecurIpKeys() : [];
        foreach ($this->GetDevices($Valid) as $Account => $Device) {
            // Nur die Schlüsselnummer bzw. der Stand der Inbetriebnahme, nie der Schlüssel.
            $Entry = ['Account' => (string) $Account, 'KeyNumber' => $Device[self::ColumnKeyNumber]];
            if ($SecurIp) {
                $Entry['KeyState'] = !isset($Keys[$Account]) ? 'none' : ($Keys[$Account][self::KeyInit] ? 'init' : 'master');
            }
            $Devices[] = $Entry;
        }
        $Seen = [];
        foreach ($this->Seen as $Account => $Entry) {
            $Seen[] = ['Account' => (string) $Account] + $Entry;
        }
        $Connections = [];
        foreach ($this->Sessions as $Key => $Session) {
            $Connections[] = ['Client' => (string) $Key, 'Account' => $this->SessionAccount($Session), 'KeyNumber' => ($Session instanceof VdsSession) ? $Session->KeyNumber : 0, 'Phase' => $Session->Phase];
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
            'Protocol'        => $SecurIp ? 'VdS-SecurIP' : 'VdS 2465',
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
        if (($Data['Function'] ?? '') === ReceiverFunction::SwitchOutput) {
            $Error = $this->SwitchOutput((string) ($Data[Field::Account] ?? ''), (int) ($Data[ReceiverFunction::Number] ?? 0), (bool) ($Data[ReceiverFunction::State] ?? false));
            return json_encode([ReceiverFunction::Success => $Error === '', ReceiverFunction::Error => $Error]);
        }
        if (($Data['Function'] ?? '') === ReceiverFunction::QueryOutputs) {
            $Error = $this->QueryOutputs((string) ($Data[Field::Account] ?? ''), array_map('intval', (array) ($Data[ReceiverFunction::Numbers] ?? [])));
            return json_encode([ReceiverFunction::Success => $Error === '', ReceiverFunction::Error => $Error]);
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
     * Schaltet einen Schaltausgang des Geräts und wartet auf dessen Quittung.
     * Befehl: Satz 02H mit der Nummer des Ausgangs als Adresse, Adresserweiterung 02H, Meldungsart 00H (ein) bzw. 80H (aus).
     *
     * @return string leer bei Erfolg, sonst die übersetzte Fehlermeldung
     */
    private function SwitchOutput(string $Account, int $Number, bool $On): string
    {
        $SecurIp = $this->IsSecurIp();
        if (($Number < 1) || ($Number > ($SecurIp ? 0xFFFF : self::MaxLegacyOutput))) {
            return sprintf($this->Translate('Output %d: The number is out of range.'), $Number);
        }
        $Key = $this->FindSession($Account);
        if ($Key === null) {
            return sprintf($this->Translate('Account %s: The device is not connected.'), $Account);
        }
        $Id = uniqid('', true);
        $this->UpdateCommands(function (array $Commands) use ($Id, $Account, $Number, $On): array
        {
            $Commands[$Id] = ['Account' => $Account, 'Number' => $Number, 'On' => $On, 'Result' => null];
            return $Commands;
        });
        $Record = VdsRecord::message(VdsMessage::output($Number, $On, $SecurIp));
        $this->SendRecords($Key, [$Record], sprintf('Switch output %d %s', $Number, $On ? 'on' : 'off'));
        // Die Quittung trifft in einem anderen Thread ein (ReceiveData) und steht dann im Buffer.
        $End = microtime(true) + self::$CommandTimeout;
        do {
            $Result = $this->Commands[$Id]['Result'] ?? null;
            if ($Result !== null) {
                break;
            }
            if (self::$Idle !== null) {
                (self::$Idle)();
            } else {
                usleep(20000);
            }
        } while (microtime(true) < $End);
        $Result = $this->Commands[$Id]['Result'] ?? null;
        $this->UpdateCommands(function (array $Commands) use ($Id): array
        {
            unset($Commands[$Id]);
            return $Commands;
        });
        if ($Result === null) {
            return sprintf($this->Translate('Output %d: The device did not acknowledge the command.'), $Number);
        }
        if ($Result !== VdsAckCode::Positive) {
            $Reason = isset(self::CommandErrors[$Result]) ? $this->Translate(self::CommandErrors[$Result]) : sprintf($this->Translate('error code %02X'), $Result);
            return sprintf($this->Translate('Output %d: The device rejected the command (%s).'), $Number, $Reason);
        }
        return '';
    }

    /**
     * Fragt den Zustand von Schaltausgängen ab (Satz 10H mit Abfragetyp 20H je Ausgang). Die Antworten gehen als Meldung an die Kinder.
     * Eine Abfrage des Blockstatus (26H) für alle Ausgänge beantwortete das Testgerät über VdS-SecurIP nur mit dem Fehlersatz.
     *
     * @param int[] $Numbers
     *
     * @return string leer, wenn die Abfragen gesendet wurden, sonst die übersetzte Fehlermeldung
     */
    private function QueryOutputs(string $Account, array $Numbers): string
    {
        $Key = $this->FindSession($Account);
        if ($Key === null) {
            return sprintf($this->Translate('Account %s: The device is not connected.'), $Account);
        }
        $SecurIp = $this->IsSecurIp();
        foreach ($Numbers as $Number) {
            if (($Number < 1) || ($Number > ($SecurIp ? 0xFFFF : self::MaxLegacyOutput))) {
                continue;
            }
            $this->SendRecords($Key, [VdsRecord::statusQuery(VdsMessage::output($Number, true, $SecurIp))], sprintf('Query output %d', $Number));
        }
        return '';
    }

    /**
     * Stellt Sätze für das Gerät einer Verbindung in die Warteschlange und zieht die nächste Abfrage vor.
     *
     * @param VdsRecord[] $Records
     */
    private function SendRecords(string $Key, array $Records, string $Note): void
    {
        $Now = $this->Now();
        $this->Step($Key, 'Command', '', $Now, false, function (VdsSession|VdsSecurIpSession $Session) use ($Records, $Note, $Now): VdsSessionResult
        {
            $Session->queue($Records);
            $Session->hurry($Now);
            $Result = $Session->tick($Now);
            array_unshift($Result->Notes, $Note);
            return $Result;
        });
        $this->UpdateTimer();
    }

    /**
     * Sucht die stehende Verbindung eines Kontos; null, wenn das Gerät nicht verbunden oder noch nicht angemeldet ist.
     */
    private function FindSession(string $Account): ?string
    {
        foreach ($this->Sessions as $Key => $Session) {
            if (($Account !== '') && $Session->isOnline() && ($this->SessionAccount($Session) === $Account)) {
                return (string) $Key;
            }
        }
        return null;
    }

    /**
     * Ändert die Liste der wartenden Schaltbefehle unter der Sperre.
     *
     * @param callable $Change erhält die Liste und liefert die geänderte Liste
     */
    private function UpdateCommands(callable $Change): void
    {
        $Locked = $this->lock(self::LockCommands);
        $Commands = $this->Commands;
        $this->Commands = $Change(is_array($Commands) ? $Commands : []);
        if ($Locked) {
            $this->unlock(self::LockCommands);
        }
    }

    /**
     * Wertet die Sätze eines Telegramms zu Schaltausgängen aus: Quittungen und Fehler beenden wartende Schaltbefehle,
     * Quittungen, Statusmeldungen und Meldungen des Geräts ergeben den Zustand der Ausgänge.
     *
     * @return array<int, array{Number: int, On: bool}> Zustände für die Kinder
     */
    private function OutputStates(string $Account, VdsTelegram $Telegram): array
    {
        $Outputs = [];
        foreach ($Telegram->Records as $Record) {
            $Code = $Record->errorCode();
            if ($Code !== null) {
                // Fehlersatz: Er nennt den Befehl nicht, deshalb gilt er dem ältesten wartenden Schaltbefehl des Kontos.
                $this->FinishCommand($Account, null, null, ($Code === VdsAckCode::Positive) ? self::CommandFailed : $Code);
                continue;
            }
            // Angehängter Blockstatus: Zustand aller Schaltausgänge (die übrigen Gruppen werden nicht ausgewertet).
            foreach (($Record->toBlockStatus() ?? [])[VdsAddressExtension::Output] ?? [] as $Number => $On) {
                $Outputs[] = [Field::OutputNumber => $Number, Field::OutputOn => $On];
            }
            if (!in_array($Record->Type, [VdsRecordType::Message, VdsRecordType::MessageNoAck, VdsRecordType::Acknowledge, VdsRecordType::Status], true)) {
                continue;
            }
            try {
                $Message = $Record->toMessage();
            } catch (\SIADC09\FrameFormatException $Exception) {
                continue;
            }
            if (!$Message->isOutput()) {
                continue;
            }
            $On = !$Message->isRestore();
            if ($Record->Type === VdsRecordType::Acknowledge) {
                $Code = $Record->acknowledgeCode();
                $this->FinishCommand($Account, $Message->Address, $On, $Code);
                if ($Code !== VdsAckCode::Positive) {
                    continue;
                }
            }
            $Outputs[] = [Field::OutputNumber => $Message->Address, Field::OutputOn => $On];
        }
        return $Outputs;
    }

    /**
     * Trägt das Ergebnis beim ältesten wartenden Schaltbefehl des Kontos ein, der zum Ausgang und Zustand passt (null = jeder).
     */
    private function FinishCommand(string $Account, ?int $Number, ?bool $On, int $Code): void
    {
        $this->UpdateCommands(function (array $Commands) use ($Account, $Number, $On, $Code): array
        {
            foreach ($Commands as $Id => $Command) {
                if (($Command['Result'] === null) && ($Command['Account'] === $Account) && (($Number === null) || (($Command['Number'] === $Number) && ($Command['On'] === $On)))) {
                    $Commands[$Id]['Result'] = $Code;
                    break;
                }
            }
            return $Commands;
        });
    }

    /**
     * Timer: wiederholt unbeantwortete Telegramme und sendet fällige Abfragen aller Verbindungen.
     */
    private function Tick(): void
    {
        $Now = $this->Now();
        foreach (array_keys($this->Sessions) as $Key) {
            $this->Step((string) $Key, 'Timer', '', $Now, false, fn (VdsSession|VdsSecurIpSession $Session): VdsSessionResult => $Session->tick($Now));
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
                $PollInterval = (float) max(1, $this->ReadPropertyInteger(self::PropertyPollInterval));
                $Sessions[$Key] = $this->IsSecurIp() ? new VdsSecurIpSession($PollInterval, self::SecurIpAnswerTimeout) : new VdsSession($PollInterval, self::AnswerTimeout, self::MaxRetries);
            }
            if (!isset($Sessions[$Key])) {
                // Verbindung ohne Zustand (z. B. nach dem Ändern der Konfiguration): trennen, das Gerät verbindet sich neu.
                $this->SendDebug('Unknown connection', $Key, 0);
                $this->Disconnect($Key);
                return;
            }
            /** @var VdsSession|VdsSecurIpSession $Session */
            $Session = $Sessions[$Key];
            if ($Session instanceof VdsSecurIpSession) {
                // Nur Geräte der Liste, für die ein INIT_KEY erzeugt oder die Inbetriebnahme abgeschlossen wurde.
                $Session->setDevices(array_filter($this->ReadSecurIpKeys(), fn ($Identifier): bool => isset($Devices[$Identifier]), ARRAY_FILTER_USE_KEY));
            } else {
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
            }
            /** @var VdsSessionResult $Result */
            $Result = $Action($Session);
            if (($Result->NewMasterKey !== '') && ($Session instanceof VdsSecurIpSession)) {
                // Inbetriebnahme: Das Gerät hat den neuen MASTER_KEY bestätigt, er ersetzt den INIT_KEY.
                $Keys = $this->ReadSecurIpKeys();
                $Keys[$Session->Identifier] = [self::KeyField => $Result->NewMasterKey, self::KeyInit => false, self::KeyDirect => $Result->KeyDirect];
                $this->WriteSecurIpKeys($Keys);
            }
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
    private function Evaluate(string $Key, string $Name, string $Bytes, float $Now, VdsSession|VdsSecurIpSession $Session, VdsSessionResult $Result): void
    {
        $ClientIP = substr($Key, 0, (int) strrpos($Key, ':'));
        $SecurIp = $Session instanceof VdsSecurIpSession;
        $Account = $this->SessionAccount($Session);
        $Encrypted = $SecurIp || ($Session->KeyNumber > 0);
        foreach ($Result->Notes as $Note) {
            $this->SendDebug('Notice ' . $Key, $Note, 0);
        }
        // Ein geöffnetes Formular zeigt den Stand der Inbetriebnahme und der Verbindung sofort (nur beim Aufbau und Trennen, nicht bei jeder Abfrage).
        if ($SecurIp && (($Result->NewMasterKey !== '') || $Result->Online || $Result->Disconnect || (!$Session->isOnline() && ($Name !== 'Timer')))) {
            $this->RefreshStateList();
        }
        if ($Result->DeviceInfo !== null) {
            $this->SendDebug('Device info ' . $Key, (string) json_encode($Result->DeviceInfo, JSON_INVALID_UTF8_SUBSTITUTE), 0);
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
        if ($Result->KeyMismatch) {
            $this->LogMessage(sprintf($this->Translate('Device %s, identifier %s: The telegram could not be decrypted. Check the INIT_KEY in the device or restart the commissioning.'), $ClientIP, $Account), KL_WARNING);
        }
        if ($Result->NewMasterKey !== '') {
            $this->LogMessage(sprintf($this->Translate('Identifier %s: The commissioning is complete, the device has received its key.'), $Account), KL_NOTIFY);
        }
        if ($Result->Rejected !== '') {
            $this->Count(self::CountRejected);
            $this->Remember($Result->Rejected, $ClientIP, false, $Encrypted, (int) $Now);
            if ($SecurIp) {
                $this->LogMessage(sprintf($this->Translate('Identifier %s: The connection was rejected. Check the device list and create an INIT_KEY for the device.'), $Result->Rejected), KL_WARNING);
            } else {
                $this->LogMessage(sprintf($this->Translate('Account %s: The connection was rejected. Check the device list and the key number.'), $Result->Rejected), KL_WARNING);
            }
        } elseif ($Result->Disconnect) {
            $this->Count(self::CountDisconnected);
            // Nach der Inbetriebnahme endet die Verbindung planmäßig, das Gerät meldet sich danach mit seinem Schlüssel an.
            if (($Account !== '') && !in_array(VdsSecurIpSession::NoteCommissioned, $Result->Notes, true)) {
                $this->LogMessage(sprintf($this->Translate('Account %s: The connection was closed (%s).'), $Account, implode(', ', $Result->Notes)), KL_WARNING);
            }
        }
        if (($Account === '') || ($Result->Rejected !== '')) {
            return;
        }
        $Dispatched = false;
        foreach ($Result->Telegrams as $Telegram) {
            $this->Remember($Account, $ClientIP, true, $Encrypted, (int) $Now);
            $this->Dispatch($Account, $Telegram, $ClientIP, (int) $Now, $Encrypted, $Result->Online && !$Dispatched);
            $Dispatched = true;
        }
        // VdS-SecurIP: Erst die Meldungserlaubnis nach der Anmeldung zählt als stehende Verbindung.
        if ($SecurIp && !$Session->isOnline()) {
            return;
        }
        if ($Result->Online) {
            $this->Remember($Account, $ClientIP, true, $Encrypted, (int) $Now);
        }
        // Stehende Verbindung: Die Abfragen werden beantwortet, das gilt für die Kinder als Lebenszeichen.
        $Alive = $this->Alive;
        if ($Dispatched || $Result->Online || ($Result->Alive && (($Alive[$Account] ?? 0) + self::AliveInterval <= (int) $Now))) {
            if (!$Dispatched) {
                $this->DispatchAlive($Account, $Encrypted, $ClientIP, (int) $Now, $Result->Online);
            }
            $Alive[$Account] = (int) $Now;
            $this->Alive = $Alive;
        }
    }

    /**
     * Verteilt ein Datentelegramm als Meldung an die Kinder.
     */
    private function Dispatch(string $Account, VdsTelegram $Telegram, string $ClientIP, int $Now, bool $Encrypted, bool $Connected = false): void
    {
        $Message = $Telegram->message();
        $Outputs = $this->OutputStates($Account, $Telegram);
        // Angehängter Blockstatus: Nummern der ausgelösten Meldelinien, null ohne Blockstatus.
        $Lines = null;
        $Faults = null;
        foreach ($Telegram->Records as $Record) {
            $Block = $Record->toBlockStatus();
            if (isset($Block[VdsAddressExtension::Input])) {
                $Lines = array_keys(array_filter($Block[VdsAddressExtension::Input]));
            }
            if (isset($Block[VdsAddressExtension::Status])) {
                $Faults = array_keys(array_filter($Block[VdsAddressExtension::Status]));
            }
        }
        if (($Message !== null) && $Message->isOutput()) {
            // Zustand eines Schaltausgangs: kein Ereignis, er geht als Zustand an die Kinder.
            $Message = null;
        }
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
            if ($Message->Extended) {
                // VdS-SecurIP: fortlaufender Ereigniszähler des Geräts und Meldepunktnummer
                $ExtendedData[] = ['Id' => 'EventCounter', 'Value' => (string) $Message->EventCounter];
                $ExtendedData[] = ['Id' => 'PointNumber', 'Value' => $Message->PointNumber];
            }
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
            Field::Encrypted    => $Encrypted,
            Field::Timestamp    => $Time,
            Field::Received     => $Now,
            Field::Data         => $Data,
            Field::ExtendedData => $ExtendedData,
            Field::Events       => $Events,
            Field::ClientIP     => $ClientIP,
            Field::Connected    => $Connected,
            Field::Outputs      => $Outputs,
            Field::Lines        => $Lines,
            Field::Faults       => $Faults
        ], JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Meldet den Kindern, dass die Verbindung des Kontos steht (Lebenszeichen ohne Ereignis).
     */
    private function DispatchAlive(string $Account, bool $Encrypted, string $ClientIP, int $Now, bool $Connected = false): void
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
            Field::ClientIP     => $ClientIP,
            Field::Connected    => $Connected,
            Field::Outputs      => []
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
    private function DropSession(string $Key): VdsSession|VdsSecurIpSession|null
    {
        $Locked = $this->lock(self::LockSessions);
        $Sessions = $this->Sessions;
        $Session = $Sessions[$Key] ?? null;
        unset($Sessions[$Key]);
        $this->Sessions = $Sessions;
        if ($Locked) {
            $this->unlock(self::LockSessions);
        }
        return $Session;
    }

    /**
     * Stellt den Timer auf den nächsten fälligen Schritt aller Verbindungen.
     */
    private function UpdateTimer(): void
    {
        $Due = 0.0;
        foreach ($this->Sessions as $Session) {
            $Next = (float) ($Session->nextDue() ?? 0.0);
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
        if ($this->IsSecurIp()) {
            // VdS-SecurIP: Das Konto ist der Identifikator (6 Bytes, 12 Hex-Zeichen), Schlüsselnummer und Schlüssel der Liste gelten nicht.
            foreach ($Rows as $Row) {
                $Identifier = $this->NormalizeIdentifier((string) ($Row[self::ColumnAccount] ?? ''));
                if (($Identifier === '') || isset($Devices[$Identifier])) {
                    $Valid = false;
                    continue;
                }
                $Devices[$Identifier] = [self::ColumnKeyNumber => 0, self::ColumnKey => ''];
            }
            return $Devices;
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

    private function IsSecurIp(): bool
    {
        return $this->ReadPropertyInteger(self::PropertyProtocol) === self::ProtocolSecurIp;
    }

    /**
     * Konto einer Verbindung: Identnummer mit mindestens drei Stellen bzw. Identifikator (VdS-SecurIP), leer solange unbekannt.
     */
    private function SessionAccount(VdsSession|VdsSecurIpSession $Session): string
    {
        if ($Session instanceof VdsSecurIpSession) {
            return $Session->Identifier;
        }
        return ($Session->IdentNumber !== '') ? VdsSession::account($Session->IdentNumber) : '';
    }

    /**
     * Identifikator als 12 Hex-Zeichen in Großbuchstaben, links mit Nullen aufgefüllt; leer, wenn er ungültig ist.
     * Die Werte 00…00 und FF…FF sind im Protokoll vergeben (noch kein bzw. unbekannter Identifikator).
     */
    private function NormalizeIdentifier(string $Identifier): string
    {
        $Identifier = strtoupper(trim($Identifier));
        if (($Identifier === '') || !ctype_xdigit($Identifier) || (strlen($Identifier) > self::IdentifierLength)) {
            return '';
        }
        $Identifier = str_pad($Identifier, self::IdentifierLength, '0', STR_PAD_LEFT);
        if (($Identifier === str_repeat('0', self::IdentifierLength)) || ($Identifier === str_repeat('F', self::IdentifierLength))) {
            return '';
        }
        return $Identifier;
    }

    /**
     * Prüfsumme des INIT_KEY als Wort (4 Hex-Zeichen, höherwertiges Byte zuerst), so wie Geräte sie bei der Eingabe anzeigen.
     * Im Format der Richtlinie steht sie hinter dem Schlüssel mit dem niederwertigen Byte zuerst.
     *
     * @param string $InitKey INIT_KEY samt Prüfsumme in Zweiergruppen
     */
    private function ChecksumWord(string $InitKey): string
    {
        return implode('', array_reverse(explode(' ', trim(substr($InitKey, self::InitKeyTextLength)))));
    }

    /**
     * Schreibt den Stand der Geräte in die Liste eines geöffneten Formulars.
     */
    private function RefreshStateList(): void
    {
        $this->UpdateFormField(self::FormState, 'values', (string) json_encode($this->SecurIpState()));
    }

    private function HasSelectionEvent(): bool
    {
        return version_compare(self::$KernelVersion ?? IPS_GetKernelVersion(), self::SelectionEventVersion, '>=');
    }

    /**
     * Gibt die Buttons passend zum gewählten Gerät frei: ohne Schlüssel „INIT_KEY erzeugen“, mit Schlüssel „Inbetriebnahme neu starten“.
     */
    private function UpdateButtons(string $Identifier): void
    {
        $Identifier = $this->NormalizeIdentifier($Identifier);
        $Known = ($Identifier !== '') && isset($this->GetDevices()[$Identifier]);
        $HasKey = $Known && isset($this->ReadSecurIpKeys()[$Identifier]);
        $this->UpdateFormField(self::FormButtonCreate, 'enabled', $Known && !$HasKey);
        $this->UpdateFormField(self::FormButtonRestart, 'enabled', $HasKey);
    }

    /**
     * Stand der Geräte von VdS-SecurIP für das Formular: Identifikator, Schlüssel, Verbindung (übersetzt).
     *
     * @return array<int, array{Identifier: string, State: string, Connection: string}>
     */
    private function SecurIpState(): array
    {
        $Keys = $this->ReadSecurIpKeys();
        $Connected = [];
        foreach ($this->Sessions as $Session) {
            if (($Session instanceof VdsSecurIpSession) && ($Session->Identifier !== '')) {
                $Connected[$Session->Identifier] = $Session->isOnline() || ($Connected[$Session->Identifier] ?? false);
            }
        }
        $Values = [];
        foreach (array_keys($this->GetDevices()) as $Identifier) {
            $Identifier = (string) $Identifier;
            if (!isset($Keys[$Identifier])) {
                $State = $this->Translate('No key, create an INIT_KEY');
            } else {
                $State = $Keys[$Identifier][self::KeyInit] ? $this->Translate('INIT_KEY created, waiting for the device') : $this->Translate('Commissioned');
            }
            if (!isset($Connected[$Identifier])) {
                $Connection = $this->Translate('Not connected');
            } else {
                $Connection = $Connected[$Identifier] ? $this->Translate('Connected') : $this->Translate('Connecting');
            }
            $Values[] = ['Identifier' => $Identifier, 'State' => $State, 'Connection' => $Connection];
        }
        return $Values;
    }

    /**
     * Liest die Schlüssel der Geräte von VdS-SecurIP. Der Inhalt darf nie in Debug, Log oder Diagnosedaten erscheinen.
     *
     * @return array<string, array{Key: string, Init: bool, Direct?: bool}> Identifikator => Schlüssel (32 Bytes), INIT_KEY ja/nein, Reihenfolge der Schlüsselbytes
     */
    private function ReadSecurIpKeys(): array
    {
        $Keys = [];
        $Stored = json_decode($this->ReadAttributeString(self::AttributeSecurIpKeys), true);
        foreach (is_array($Stored) ? $Stored : [] as $Identifier => $Entry) {
            $Key = (string) @hex2bin((string) ($Entry[self::KeyField] ?? ''));
            if (strlen($Key) !== VdsCipher::MasterKeyLength) {
                continue;
            }
            $Keys[(string) $Identifier] = [self::KeyField => $Key, self::KeyInit => (bool) ($Entry[self::KeyInit] ?? false)];
            if (isset($Entry[self::KeyDirect])) {
                $Keys[(string) $Identifier][self::KeyDirect] = (bool) $Entry[self::KeyDirect];
            }
        }
        return $Keys;
    }

    private function WriteSecurIpKeys(array $Keys): void
    {
        $Stored = [];
        foreach ($Keys as $Identifier => $Entry) {
            $Stored[(string) $Identifier] = [self::KeyField => bin2hex($Entry[self::KeyField]), self::KeyInit => $Entry[self::KeyInit], self::KeyDirect => $Entry[self::KeyDirect] ?? null];
        }
        $this->WriteAttributeString(self::AttributeSecurIpKeys, (string) json_encode($Stored, JSON_FORCE_OBJECT));
    }

    /**
     * Erzeugt einen INIT_KEY für ein Gerät der Liste und liefert den Text für die Anzeige.
     *
     * @param bool        $Replace Vorhandenen Schlüssel verwerfen (Inbetriebnahme neu starten)
     * @param null|string $Error   Übersetzte Fehlermeldung, leer bei Erfolg
     *
     * @param null|string $InitKey Der INIT_KEY im Format der Richtlinie in Zweiergruppen, leer bei einem Fehler
     *
     * @return string Text mit dem INIT_KEY, leer bei einem Fehler
     */
    private function NewInitKey(string $Identifier, bool $Replace, ?string &$Error = null, ?string &$InitKey = null): string
    {
        $Error = '';
        $InitKey = '';
        if (!$this->IsSecurIp()) {
            $Error = $this->Translate('This function is only available with the protocol VdS-SecurIP.');
            return '';
        }
        $Identifier = $this->NormalizeIdentifier($Identifier);
        if (($Identifier === '') || !isset($this->GetDevices()[$Identifier])) {
            $Error = $this->Translate('The device is not in the saved device list. Enter the device in the list and apply the changes first.');
            return '';
        }
        $Locked = $this->lock(self::LockSessions);
        try {
            $Keys = $this->ReadSecurIpKeys();
            if (isset($Keys[$Identifier]) && !$Replace) {
                $Error = sprintf($this->Translate('The device %s already has a key. Use "Restart commissioning" to discard it and create a new INIT_KEY.'), $Identifier);
                return '';
            }
            $Key = random_bytes(VdsCipher::MasterKeyLength);
            $Keys[$Identifier] = [self::KeyField => $Key, self::KeyInit => true];
            $this->WriteSecurIpKeys($Keys);
            // Eine bestehende Verbindung des Geräts nutzt noch den alten Schlüssel: trennen, das Gerät verbindet sich neu.
            $Sessions = $this->Sessions;
            foreach ($Sessions as $Client => $Session) {
                if (($Session instanceof VdsSecurIpSession) && ($Session->Identifier === $Identifier)) {
                    unset($Sessions[$Client]);
                    $this->Disconnect((string) $Client);
                }
            }
            $this->Sessions = $Sessions;
        } finally {
            if ($Locked) {
                $this->unlock(self::LockSessions);
            }
        }
        $this->SendDebug('INIT_KEY created', $Identifier, 0);
        $InitKey = implode(' ', str_split(VdsCipher::formatInitKey($Key), 2));
        return sprintf($this->Translate('INIT_KEY of the device %s:'), $Identifier) . PHP_EOL . PHP_EOL
            . substr($InitKey, 0, self::InitKeyTextLength) . PHP_EOL
            . $this->Translate('Checksum') . ': ' . $this->ChecksumWord($InitKey) . PHP_EOL . PHP_EOL
            . $this->Translate('Enter this key in the device (the spaces only make it easier to read). Devices that calculate the checksum themselves show it for comparison, otherwise enter it after the key. The key is shown only this once; if it gets lost, restart the commissioning.');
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
