<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/DC09Protocol.php';

eval('declare(strict_types=1);namespace DC09AlarmPanel {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace DC09AlarmPanel {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/BufferHelper.php') . '}');

use SIADC09\Account;
use SIADC09\AccountException;
use SIADC09\AlarmType;
use SIADC09\ArmState;
use SIADC09\Category;
use SIADC09\Classification;
use SIADC09\Event;
use SIADC09\EventClassifier;
use SIADC09\EventCodes;
use SIADC09\Field;
use SIADC09\GUID;
use SIADC09\MessageType;
use SIADC09\PanelText;

/**
 * DC09 Alarm Panel: bildet eine Alarmzentrale (ein Konto des DC09 Receivers) ab und leitet
 * aus den gemeldeten Ereignissen die Zustände ab.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.01
 *
 * @property array $Diagnostics Die letzten Meldungen mit ihrer Auswertung (für die Diagnosedaten)
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 */
class DC09AlarmPanel extends IPSModuleStrict
{
    use \DC09AlarmPanel\BufferHelper;
    use \DC09AlarmPanel\DebugHelper;

    /** Eigenschaften */
    private const PropertyAccount = 'Account';
    private const PropertyAreas = 'Areas';
    private const PropertyZones = 'Zones';
    private const PropertySupervisionTimeout = 'SupervisionTimeout';
    private const PropertyVerification = 'VerificationVariable';
    private const PropertyScript = 'Script';
    /** Spalten der Listen */
    private const ColumnNumber = 'Number';
    private const ColumnName = 'Name';
    private const ColumnType = 'Type';
    /** Attribut mit den anstehenden Ereignissen */
    private const AttributeState = 'State';
    /** Timer der Überwachung */
    private const TimerSupervision = 'Supervision';
    /** Status: Konto ungültig */
    private const StatusInvalidAccount = IS_EBASE + 1;
    /** Variablen */
    private const VarState = 'STATE';
    private const VarAreaPrefix = 'AREA_';
    private const VarZonePrefix = 'ZONE_';
    private const VarAlarm = 'ALARM';
    private const VarAlarmType = 'ALARM_TYPE';
    private const VarTamper = 'TAMPER';
    private const VarTrouble = 'TROUBLE';
    private const VarAcLoss = 'AC_LOSS';
    private const VarLowBattery = 'LOW_BATTERY';
    private const VarLastCode = 'LAST_CODE';
    private const VarLastText = 'LAST_TEXT';
    private const VarLastZone = 'LAST_ZONE';
    private const VarLastArea = 'LAST_AREA';
    private const VarLastTime = 'LAST_TIME';
    private const VarRaw = 'RAW';
    private const VarPanelText = 'PANEL_TEXT';
    private const VarConnection = 'CONNECTION';
    private const VarVerification = 'VERIFICATION';

    /** Absender in $_IPS['SENDER'] des Skripts für die eigene Auswertung */
    private const ScriptSender = 'DC09';
    /** Anzahl der Meldungen in den Diagnosedaten */
    private const DiagnosticsEntries = 50;
    /** Gruppen der anstehenden Ereignisse im Attribut */
    private const Groups = [Category::Alarm, Category::Tamper, Category::Trouble, Category::AcLoss, Category::LowBattery];
    /** Farben */
    private const ColorGrey = 0x9E9E9E;
    private const ColorGreen = 0x4CAF50;
    private const ColorRed = 0xF44336;
    private const ColorOrange = 0xFF9800;

    /**
     * Create
     *
     * @return void
     */
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString(self::PropertyAccount, '');
        $this->RegisterPropertyString(self::PropertyAreas, '[]');
        $this->RegisterPropertyString(self::PropertyZones, '[]');
        $this->RegisterPropertyInteger(self::PropertySupervisionTimeout, 0);
        $this->RegisterPropertyBoolean(self::PropertyVerification, false);
        $this->RegisterPropertyInteger(self::PropertyScript, 1);
        $this->RegisterAttributeString(self::AttributeState, '[]');
        $this->RegisterTimer(self::TimerSupervision, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . self::TimerSupervision . '", true);');
        // Die Diagnosedaten bleiben bei ApplyChanges erhalten, damit eine Änderung der Konfiguration den Verlauf nicht löscht.
        $this->Diagnostics = ['Messages' => [], 'SupervisionCount' => 0, 'SupervisionLast' => ''];
    }

    /**
     * ApplyChanges
     *
     * @return void
     */
    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $Areas = $this->GetAreas();
        $Zones = $this->GetZones();

        if (count($Areas ?? []) === 0) {
            $this->MaintainArmState(self::VarState, $this->Translate('State'), 1);
        }
        $Position = 10;
        foreach ($Areas ?? [] as $Number => $Name) {
            $this->MaintainArmState(self::VarAreaPrefix . $Number, ($Name !== '') ? $Name : sprintf($this->Translate('Area %d'), $Number), $Position++);
        }
        $this->MaintainBoolean(self::VarAlarm, 'Alarm', 100, 'No alarm', 'Alarm', 'siren', true, false, 'siren-on');
        $Intervals = [];
        foreach (AlarmType::Names as $Value => $Name) {
            $Intervals[] = $this->Interval($Value, $Name, ($Value === AlarmType::None) ? self::ColorGrey : self::ColorRed);
        }
        $this->MaintainVariable(self::VarAlarmType, $this->Translate('Type of last alarm'), VARIABLETYPE_INTEGER, [
            'PRESENTATION'     => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'ICON'             => 'siren',
            'DIGITS'           => 0,
            'INTERVALS_ACTIVE' => true,
            'INTERVALS'        => json_encode($Intervals)
        ], 101, true);
        $this->MaintainBoolean(self::VarTamper, 'Tamper', 102, 'OK', 'Tamper', 'shield-halved');
        $this->MaintainBoolean(self::VarTrouble, 'Trouble', 103, 'OK', 'Trouble', 'triangle-exclamation');
        $this->MaintainBoolean(self::VarAcLoss, 'Mains failure', 104, 'OK', 'Mains failure', 'plug');
        $this->MaintainBoolean(self::VarLowBattery, 'Battery low', 105, 'OK', 'Battery low', 'battery-quarter');
        $Position = 200;
        foreach ($Zones ?? [] as $Number => $Zone) {
            $Name = ($Zone[self::ColumnName] !== '') ? $Zone[self::ColumnName] : sprintf($this->Translate('Zone %d'), $Number);
            $this->MaintainBoolean(self::VarZonePrefix . $Number, $Name, $Position++, 'Idle', 'Triggered', 'sensor', false, false, 'sensor-on');
        }
        $this->MaintainText(self::VarLastCode, 'Code of last message', 1000);
        $this->MaintainText(self::VarLastText, 'Last message', 1001);
        $this->MaintainNumber(self::VarLastZone, 'Zone of last message', 1002);
        $this->MaintainNumber(self::VarLastArea, 'Area of last message', 1003);
        $this->MaintainVariable(self::VarLastTime, $this->Translate('Time of last message'), VARIABLETYPE_INTEGER, [
            'PRESENTATION'    => VARIABLE_PRESENTATION_DATE_TIME,
            'DATE'            => 1,
            'MONTH_TEXT'      => false,
            'DAY_OF_THE_WEEK' => false,
            'TIME'            => 2
        ], 1004, true);
        $this->MaintainText(self::VarRaw, 'Raw message', 1005);
        $this->MaintainText(self::VarPanelText, 'Text of the alarm panel', 1006);
        // Zuschaltbar: Zusatzdaten V der letzten Meldung, z. B. der Link zu einem Kamerabild.
        $this->MaintainVariable(self::VarVerification, $this->Translate('Verification data'), VARIABLETYPE_STRING, [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION
        ], 1007, $this->ReadPropertyBoolean(self::PropertyVerification));

        // Skript für die eigene Auswertung als Referenz eintragen
        foreach ($this->GetReferenceList() as $ReferenceID) {
            $this->UnregisterReference($ReferenceID);
        }
        $ScriptID = $this->ReadPropertyInteger(self::PropertyScript);
        if (IPS_ScriptExists($ScriptID)) {
            $this->RegisterReference($ScriptID);
        }
        $this->MaintainBoolean(self::VarConnection, 'Connection', 1100, 'Disconnected', 'Connected', 'link', true, true);

        // Variablen von Bereichen und Zonen, die nicht mehr in den Listen stehen, werden entfernt (Hinweis im Formular).
        if (($Areas !== null) && ($Zones !== null)) {
            foreach (IPS_GetChildrenIDs($this->InstanceID) as $ChildID) {
                $Ident = IPS_GetObject($ChildID)['ObjectIdent'];
                if (preg_match('/^' . self::VarAreaPrefix . '(\d+)$/', $Ident, $Parts) && !isset($Areas[(int) $Parts[1]])) {
                    $this->UnregisterVariable($Ident);
                }
                if (preg_match('/^' . self::VarZonePrefix . '(\d+)$/', $Ident, $Parts) && !isset($Zones[(int) $Parts[1]])) {
                    $this->UnregisterVariable($Ident);
                }
            }
        }

        $Account = $this->GetAccount();
        $this->SetSummary($Account ?? '');
        // Ohne gültiges Konto passt der Filter auf keine Meldung.
        $this->SetReceiveDataFilter('.*"' . Field::Account . '":"' . ($Account ?? '-') . '".*');
        $Timeout = $this->ReadPropertyInteger(self::PropertySupervisionTimeout);
        $this->SetTimerInterval(self::TimerSupervision, (($Account !== null) && ($Timeout > 0)) ? $Timeout * 60000 : 0);

        if ($Account === null) {
            $this->SetStatus((trim($this->ReadPropertyString(self::PropertyAccount)) === '') ? IS_INACTIVE : self::StatusInvalidAccount);
            return;
        }
        $this->SetStatus(IS_ACTIVE);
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
        if ($Ident === self::TimerSupervision) {
            // Seit der eingestellten Zeit kam keine Meldung der Zentrale.
            $this->SetTimerInterval(self::TimerSupervision, 0);
            $this->SetValue(self::VarConnection, false);
            return;
        }
        echo sprintf($this->Translate('Invalid Ident: %s'), $Ident) . PHP_EOL;
    }

    /**
     * Liefert die Diagnosedaten als Data-URL: Der Formular-Button gibt sie per echo aus, die Konsole bietet sie zum Download an.
     * Enthalten sind die Konfiguration, die Werte der Statusvariablen und die letzten Meldungen mit ihrer Auswertung.
     *
     * @return string Data-URL (application/json, Base64)
     */
    public function GetDiagnostics(): string
    {
        $Variables = [];
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $ObjectID) {
            $Object = IPS_GetObject($ObjectID);
            if (($Object['ObjectType'] === OBJECTTYPE_VARIABLE) && ($Object['ObjectIdent'] !== '')) {
                $Variables[$Object['ObjectIdent']] = ['Name' => $Object['ObjectName'], 'Value' => $this->GetValue($Object['ObjectIdent'])];
            }
        }
        $Data = [
            'Module'             => static::class,
            'Created'            => date('c'),
            'Symcon'             => IPS_GetKernelVersion(),
            'Status'             => $this->GetStatus(),
            'Account'            => $this->ReadPropertyString(self::PropertyAccount),
            'SupervisionTimeout' => $this->ReadPropertyInteger(self::PropertySupervisionTimeout),
            'Areas'              => json_decode($this->ReadPropertyString(self::PropertyAreas), true),
            'Zones'              => json_decode($this->ReadPropertyString(self::PropertyZones), true),
            'Variables'          => $Variables,
            'Pending'            => $this->ReadState()
        ] + $this->Diagnostics;
        return 'data:application/json;base64,' . base64_encode((string) json_encode($Data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Meldung des Receivers.
     *
     * @param string $JSONString
     * @return string
     */
    public function ReceiveData(string $JSONString): string
    {
        $Data = json_decode($JSONString, true);
        $Account = $this->GetAccount();
        if (($Account === null) || (($Data[Field::Account] ?? '') !== $Account)) {
            return '';
        }
        $this->SendDebug('Message', $Data[Field::Type] . ' ' . $Data[Field::Data], 0);

        $this->SetValue(self::VarConnection, true);
        $Timeout = $this->ReadPropertyInteger(self::PropertySupervisionTimeout);
        $this->SetTimerInterval(self::TimerSupervision, ($Timeout > 0) ? $Timeout * 60000 : 0);

        $Events = $Data[Field::Events] ?? [];
        $Diagnostics = $this->Diagnostics;
        if (($Data[Field::Type] === MessageType::Supervision) || (count($Events) === 0)) {
            // Lebenszeichen nur zählen, sie würden die Meldungen sonst aus den Diagnosedaten verdrängen.
            $Diagnostics['SupervisionCount']++;
            $Diagnostics['SupervisionLast'] = date('c');
            $this->Diagnostics = $Diagnostics;
            return '';
        }
        $Trace = [
            'Received'     => date('c'),
            'Type'         => $Data[Field::Type],
            'Data'         => $Data[Field::Data],
            'Timestamp'    => (($Data[Field::Timestamp] ?? 0) > 0) ? gmdate('c', $Data[Field::Timestamp]) : '',
            'Encrypted'    => $Data[Field::Encrypted] ?? false,
            'ExtendedData' => $Data[Field::ExtendedData] ?? [],
            'Events'       => []
        ];
        $State = $this->ReadState();
        $Zones = $this->GetZones() ?? [];
        $Areas = $this->GetAreas() ?? [];
        // Text, den die Alarmzentrale selbst mitsendet: Zusatzdaten, sonst der Text im Ereignis (SIA-DCS).
        $PanelText = PanelText::fromExtendedData($Data[Field::ExtendedData] ?? []);
        $Verification = PanelText::verification($Data[Field::ExtendedData] ?? []);
        $EventText = '';
        $ScriptRuns = [];
        foreach ($Events as $Fields) {
            $Event = new Event();
            foreach ($Fields as $Name => $Value) {
                if (property_exists($Event, $Name)) {
                    $Event->{$Name} = $Value;
                }
            }
            $Classification = EventClassifier::classify($Event);
            $Area = $this->ToNumber($Event->Area);
            $Zone = $this->ToNumber($Event->Zone);
            if ($Classification !== null) {
                $this->ApplyEvent($State, $Classification, $Area, $Zone, $Zones, $Areas);
            } else {
                $this->SendDebug('Code without effect on the state', $Event->Code, 0);
            }
            $Text = '';
            if (($Classification !== null) && ($Classification->Text !== '')) {
                $Text = $this->Translate($Classification->Text);
            } else {
                // Codes ohne Wirkung auf den Zustand bzw. ohne eigenen Text im Klassifizierer
                $Description = EventCodes::describe($Event);
                if ($Description !== null) {
                    $Text = $this->Translate($Description[0]);
                    if ($Description[1]) {
                        $Text = sprintf($this->Translate(EventCodes::RestoredText), $Text);
                    }
                }
            }
            // Text der Zentrale anhängen, außer er lautet wie der eigene Text (z. B. „Unscharf: Unscharf“).
            if (($Event->Text !== '') && (mb_strtolower(trim($Event->Text)) !== mb_strtolower($Text))) {
                $Text = ($Text !== '') ? $Text . ': ' . $Event->Text : $Event->Text;
            }
            $this->SetValue(self::VarLastCode, $Event->Code);
            $this->SetValue(self::VarLastText, $Text);
            $this->SetValue(self::VarLastZone, max(0, $Zone));
            $this->SetValue(self::VarLastArea, max(0, $Area));
            $EventText = $Event->Text;
            $ScriptRuns[] = [
                'CODE'       => $Event->Code,
                'QUALIFIER'  => $Event->Qualifier,
                'AREA'       => max(0, $Area),
                'ZONE'       => max(0, $Zone),
                'TEXT'       => $Text,
                'PANEL_TEXT' => ($PanelText !== '') ? $PanelText : $Event->Text
            ];
            $Trace['Events'][] = [
                'Code'      => $Event->Code,
                'Qualifier' => $Event->Qualifier,
                'Area'      => $Event->Area,
                'Zone'      => $Event->Zone,
                'Text'      => $Event->Text,
                'Effect'    => ($Classification !== null) ? get_object_vars($Classification) : null,
                'ShownText' => $Text
            ];
        }
        $Trace['Pending'] = $State;
        $Diagnostics['Messages'][] = $Trace;
        $Diagnostics['Messages'] = array_slice($Diagnostics['Messages'], -self::DiagnosticsEntries);
        $this->Diagnostics = $Diagnostics;
        $this->SetValue(self::VarPanelText, ($PanelText !== '') ? $PanelText : $EventText);
        if ($this->ReadPropertyBoolean(self::PropertyVerification)) {
            $this->SetValue(self::VarVerification, $Verification);
        }
        $this->WriteAttributeString(self::AttributeState, json_encode($State));

        $this->SetValue(self::VarAlarm, count($State[Category::Alarm]) > 0);
        $this->SetValue(self::VarTamper, count($State[Category::Tamper]) > 0);
        $this->SetValue(self::VarTrouble, count($State[Category::Trouble]) > 0);
        $this->SetValue(self::VarAcLoss, count($State[Category::AcLoss]) > 0);
        $this->SetValue(self::VarLowBattery, count($State[Category::LowBattery]) > 0);
        foreach (array_keys($Zones) as $Number) {
            $Triggered = false;
            foreach ([Category::Alarm, Category::Tamper, Category::Trouble] as $Group) {
                foreach (array_keys($State[$Group]) as $Key) {
                    if ((int) explode(':', (string) $Key)[1] === $Number) {
                        $Triggered = true;
                    }
                }
            }
            $this->SetValue(self::VarZonePrefix . $Number, $Triggered);
        }
        $Time = (int) ($Data[Field::Timestamp] ?? 0);
        $this->SetValue(self::VarLastTime, ($Time > 0) ? $Time : (int) ($Data[Field::Received] ?? time()));
        $this->SetValue(self::VarRaw, (string) $Data[Field::Data]);
        $this->RunScript($ScriptRuns, $Data, $Verification);
        return '';
    }

    //################# PRIVATE

    /**
     * Startet das Skript für die eigene Auswertung, einmal je Ereignis der Meldung.
     *
     * Das Skript läuft in einem eigenen Thread, der Empfang wartet nicht darauf. Es erhält die Felder in $_IPS.
     *
     * @param array  $Runs         je Ereignis die Felder CODE, QUALIFIER, AREA, ZONE, TEXT, PANEL_TEXT
     * @param array  $Data         Meldung des Receivers
     * @param string $Verification Zusatzdaten V der Meldung
     */
    private function RunScript(array $Runs, array $Data, string $Verification): void
    {
        $ScriptID = $this->ReadPropertyInteger(self::PropertyScript);
        if (!IPS_ScriptExists($ScriptID)) {
            return;
        }
        $ExtendedData = [];
        foreach ($Data[Field::ExtendedData] ?? [] as $Item) {
            $Id = (string) ($Item['Id'] ?? '');
            if (($Id !== '') && !isset($ExtendedData[$Id])) {
                $ExtendedData[$Id] = (string) ($Item['Value'] ?? '');
            }
        }
        $Time = (int) ($Data[Field::Timestamp] ?? 0);
        $Common = [
            'SENDER'        => self::ScriptSender,
            'INSTANCE'      => $this->InstanceID,
            'ACCOUNT'       => (string) ($Data[Field::Account] ?? ''),
            'FORMAT'        => (string) ($Data[Field::Type] ?? ''),
            'DATA'          => (string) ($Data[Field::Data] ?? ''),
            'TIMESTAMP'     => ($Time > 0) ? $Time : (int) ($Data[Field::Received] ?? time()),
            'ENCRYPTED'     => (bool) ($Data[Field::Encrypted] ?? false),
            'CLIENT_IP'     => (string) ($Data[Field::ClientIP] ?? ''),
            'VERIFICATION'  => $Verification,
            'EXTENDED_DATA' => (string) json_encode((object) $ExtendedData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        ];
        foreach ($Runs as $Run) {
            IPS_RunScriptEx($ScriptID, $Common + $Run);
        }
    }

    /**
     * Wendet ein Ereignis auf die anstehenden Ereignisse und die Zustände der Bereiche an.
     *
     * @param array          $State          anstehende Ereignisse je Gruppe (Bereich:Zone => Art), wird verändert
     * @param Classification $Classification Wirkung des Ereignisses
     * @param int            $Area           Bereich, -1 wenn nicht gemeldet
     * @param int            $Zone           Zone, -1 wenn nicht gemeldet
     * @param array          $Zones          Zonen aus der Konfiguration
     * @param array          $Areas          Bereiche aus der Konfiguration
     */
    private function ApplyEvent(array &$State, Classification $Classification, int $Area, int $Zone, array $Zones, array $Areas): void
    {
        $Key = $Area . ':' . $Zone;
        switch ($Classification->Category) {
            case Category::Arm:
                if (isset($Areas[$Area])) {
                    $this->SetValue(self::VarAreaPrefix . $Area, $Classification->ArmState);
                } else {
                    // Ohne Bereich oder mit einem Bereich, der nicht in der Liste steht: Gesamtzustand.
                    if (!@$this->GetIDForIdent(self::VarState)) {
                        $this->MaintainArmState(self::VarState, $this->Translate('State'), 1);
                    }
                    $this->SetValue(self::VarState, $Classification->ArmState);
                    $Area = -1;
                }
                if ($Classification->ArmState === ArmState::Disarmed) {
                    // Unscharf beendet die Alarme des Bereichs, der Gesamtzustand alle.
                    foreach (array_keys($State[Category::Alarm]) as $AlarmKey) {
                        $AlarmArea = (int) explode(':', (string) $AlarmKey)[0];
                        if (($Area === -1) || ($AlarmArea === $Area) || ($AlarmArea === -1)) {
                            unset($State[Category::Alarm][$AlarmKey]);
                        }
                    }
                }
                break;
            case Category::Cancel:
                foreach ($State[Category::Alarm] as $AlarmKey => $Type) {
                    if (($Classification->AlarmType === AlarmType::None) || ($Type === $Classification->AlarmType)) {
                        unset($State[Category::Alarm][$AlarmKey]);
                    }
                }
                break;
            case Category::Alarm:
                if ($Classification->Restore) {
                    unset($State[Category::Alarm][$Key]);
                    break;
                }
                $Type = $Classification->AlarmType;
                if ($Type === AlarmType::None) {
                    // Art aus dem Code nicht erkennbar: Art der Zone, sonst Technik.
                    $Type = $Zones[$Zone][self::ColumnType] ?? AlarmType::Technical;
                }
                $State[Category::Alarm][$Key] = $Type;
                $this->SetValue(self::VarAlarmType, $Type);
                break;
            case Category::Tamper:
            case Category::Trouble:
            case Category::AcLoss:
            case Category::LowBattery:
                if ($Classification->Restore) {
                    unset($State[$Classification->Category][$Key]);
                } else {
                    $State[$Classification->Category][$Key] = 1;
                }
                break;
        }
    }

    /**
     * Liest die anstehenden Ereignisse aus dem Attribut.
     */
    private function ReadState(): array
    {
        $State = json_decode($this->ReadAttributeString(self::AttributeState), true);
        if (!is_array($State)) {
            $State = [];
        }
        foreach (self::Groups as $Group) {
            if (!isset($State[$Group]) || !is_array($State[$Group])) {
                $State[$Group] = [];
            }
        }
        return $State;
    }

    /**
     * Wandelt eine gemeldete Nummer (Bereich oder Zone) in eine Zahl, -1 wenn keine gemeldet wurde.
     */
    private function ToNumber(string $Value): int
    {
        return (($Value !== '') && ctype_digit($Value)) ? (int) $Value : -1;
    }

    /**
     * Liefert die Kontonummer oder null, wenn sie fehlt oder ungültig ist.
     */
    private function GetAccount(): ?string
    {
        try {
            return Account::normalizeId($this->ReadPropertyString(self::PropertyAccount));
        } catch (AccountException $Exception) {
            return null;
        }
    }

    /**
     * Liefert die Bereiche der Konfiguration (Nummer => Name) oder null, wenn die Liste nicht lesbar ist.
     */
    private function GetAreas(): ?array
    {
        $Rows = json_decode($this->ReadPropertyString(self::PropertyAreas), true);
        if (!is_array($Rows)) {
            return null;
        }
        $Areas = [];
        foreach ($Rows as $Row) {
            if (!isset($Row[self::ColumnNumber])) {
                return null;
            }
            $Number = (int) $Row[self::ColumnNumber];
            if (($Number >= 0) && !isset($Areas[$Number])) {
                $Areas[$Number] = trim((string) ($Row[self::ColumnName] ?? ''));
            }
        }
        ksort($Areas);
        return $Areas;
    }

    /**
     * Liefert die Zonen der Konfiguration (Nummer => [Name, Type]) oder null, wenn die Liste nicht lesbar ist.
     */
    private function GetZones(): ?array
    {
        $Rows = json_decode($this->ReadPropertyString(self::PropertyZones), true);
        if (!is_array($Rows)) {
            return null;
        }
        $Zones = [];
        foreach ($Rows as $Row) {
            if (!isset($Row[self::ColumnNumber])) {
                return null;
            }
            $Number = (int) $Row[self::ColumnNumber];
            if (($Number >= 0) && !isset($Zones[$Number])) {
                $Type = (int) ($Row[self::ColumnType] ?? AlarmType::Burglary);
                $Zones[$Number] = [
                    self::ColumnName => trim((string) ($Row[self::ColumnName] ?? '')),
                    self::ColumnType => (isset(AlarmType::Names[$Type]) && ($Type !== AlarmType::None)) ? $Type : AlarmType::Burglary
                ];
            }
        }
        ksort($Zones);
        return $Zones;
    }

    /**
     * Legt die Variable für den Zustand eines Bereichs an.
     */
    private function MaintainArmState(string $Ident, string $Name, int $Position): void
    {
        $Colors = [
            ArmState::Unknown  => self::ColorGrey,
            ArmState::Disarmed => self::ColorGreen,
            ArmState::Armed    => self::ColorRed,
            ArmState::Partial  => self::ColorOrange
        ];
        $Intervals = [];
        foreach (ArmState::Names as $Value => $Caption) {
            $Intervals[] = $this->Interval($Value, $Caption, $Colors[$Value]);
        }
        $this->MaintainVariable($Ident, $Name, VARIABLETYPE_INTEGER, [
            'PRESENTATION'     => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'ICON'             => 'shield',
            'DIGITS'           => 0,
            'INTERVALS_ACTIVE' => true,
            'INTERVALS'        => json_encode($Intervals)
        ], $Position, true);
    }

    /**
     * Legt eine Boolean-Variable mit zwei beschrifteten Zuständen an.
     *
     * @param bool $Translate   Name übersetzen (bei Namen aus der Konfiguration nicht)
     * @param bool $TrueIsGood  true ist der gute Zustand (grün), sonst ist true der Alarmzustand (rot)
     * @param string $IconTrue  eigenes Symbol für den Zustand true, leer für das Symbol der Variable
     */
    private function MaintainBoolean(string $Ident, string $Name, int $Position, string $CaptionFalse, string $CaptionTrue, string $Icon, bool $Translate = true, bool $TrueIsGood = false, string $IconTrue = ''): void
    {
        $this->MaintainVariable($Ident, $Translate ? $this->Translate($Name) : $Name, VARIABLETYPE_BOOLEAN, [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'ICON'         => $Icon,
            'OPTIONS'      => json_encode([
                ['Value' => false, 'Caption' => $this->Translate($CaptionFalse), 'IconValue' => '', 'IconActive' => false, 'ColorActive' => true, 'ColorValue' => $TrueIsGood ? self::ColorRed : self::ColorGreen, 'ContentColorActive' => false, 'ContentColorValue' => -1],
                ['Value' => true, 'Caption' => $this->Translate($CaptionTrue), 'IconValue' => $IconTrue, 'IconActive' => $IconTrue !== '', 'ColorActive' => true, 'ColorValue' => $TrueIsGood ? self::ColorGreen : self::ColorRed, 'ContentColorActive' => false, 'ContentColorValue' => -1]
            ])
        ], $Position, true);
    }

    /**
     * Legt eine Text-Variable an.
     */
    private function MaintainText(string $Ident, string $Name, int $Position): void
    {
        $this->MaintainVariable($Ident, $this->Translate($Name), VARIABLETYPE_STRING, [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION
        ], $Position, true);
    }

    /**
     * Legt eine Integer-Variable für eine Nummer an.
     */
    private function MaintainNumber(string $Ident, string $Name, int $Position): void
    {
        $this->MaintainVariable($Ident, $this->Translate($Name), VARIABLETYPE_INTEGER, [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'DIGITS'       => 0
        ], $Position, true);
    }

    /**
     * Liefert ein Intervall der Wertanzeige für genau einen Wert.
     */
    private function Interval(int $Value, string $Caption, int $Color): array
    {
        return [
            'IntervalMinValue'   => $Value,
            'IntervalMaxValue'   => $Value,
            'ConstantActive'     => true,
            'ConstantValue'      => $this->Translate($Caption),
            'ColorActive'        => true,
            'ColorValue'         => $Color,
            'ContentColorActive' => false,
            'ContentColorValue'  => -1,
            'ConversionFactor'   => 1,
            'DigitsActive'       => false,
            'DigitsValue'        => 0,
            'IconActive'         => false,
            'IconValue'          => '',
            'PrefixActive'       => false,
            'PrefixValue'        => '',
            'SuffixActive'       => false,
            'SuffixValue'        => ''
        ];
    }
}
