<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/DC09Protocol.php';

eval('declare(strict_types=1);namespace DC09Sender {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace DC09Sender {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace DC09Sender {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/SemaphoreHelper.php') . '}');

use SIADC09\Account;
use SIADC09\ArmState;
use SIADC09\Category;
use SIADC09\EventClassifier;
use SIADC09\EventCodes;
use SIADC09\Frame;
use SIADC09\FrameBuilder;
use SIADC09\FrameSplitter;
use SIADC09\KeyFormat;
use SIADC09\MessageType;
use SIADC09\ProtocolException;

/**
 * DC09 Sender: sendet Meldungen nach ANSI/SIA DC-09 (SIA-DCS oder Contact ID) per TCP oder UDP an einen Empfänger.
 * Je Meldung wird eine eigene Verbindung aufgebaut, auf die Quittung gewartet und die Verbindung wieder geschlossen.
 * Bleibt die Quittung aus, wird die Meldung wiederholt.
 * Auf Wunsch sendet die Instanz Lebenszeichen und eine zyklische Testmeldung.
 * Keine zertifizierte Alarmübertragung nach EN 50136.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.02
 *
 * @property array $Queue Warteschlange der Meldungen
 * @property int $Sequence Zuletzt vergebene Sequenznummer
 * @property int $TimeOffset Abweichung der Uhr des Empfängers in Sekunden (aus einer NAK-Antwort)
 * @property int $Worker Zeitpunkt der letzten Aktivität der laufenden Übertragung, 0 = es läuft keine
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 */
class DC09Sender extends IPSModuleStrict
{
    use \DC09Sender\BufferHelper;
    use \DC09Sender\DebugHelper;
    use \DC09Sender\Semaphore;

    /** Format der Meldungen */
    public const FormatSiaDcs = 0;
    public const FormatAdmCid = 1;
    /** Protokoll der Verbindung */
    public const ProtocolTcp = 0;
    public const ProtocolUdp = 1;
    /** Größte Anzahl wartender Meldungen */
    public const MaxQueue = 100;
    /** Pause in Sekunden nach der letzten erfolglosen Wiederholung */
    public const RetryPause = 60;

    /** Eigenschaften */
    private const PropertyHost = 'Host';
    private const PropertyPort = 'Port';
    private const PropertyProtocol = 'Protocol';
    private const PropertyAccount = 'Account';
    private const PropertyKey = 'Key';
    private const PropertyFormat = 'Format';
    private const PropertyReceiverNumber = 'ReceiverNumber';
    private const PropertyLinePrefix = 'LinePrefix';
    private const PropertyTimeout = 'Timeout';
    private const PropertyRetries = 'Retries';
    private const PropertySupervisionInterval = 'SupervisionInterval';
    private const PropertyTriggers = 'Triggers';
    private const PropertyTestInterval = 'TestInterval';
    private const PropertyTestStart = 'TestStart';
    /** Spalten der Liste der Auslöser */
    private const ColumnVariable = 'VariableID';
    private const ColumnValue = 'Value';
    private const ColumnCode = 'Code';
    private const ColumnRestoreCode = 'RestoreCode';
    private const ColumnArea = 'Area';
    private const ColumnZone = 'Zone';
    private const ColumnText = 'Text';
    private const ColumnCondition = 'Condition';
    /** Aktion des Formulars: Im Dialog eines Auslösers wurde eine andere Variable gewählt */
    private const ActionTriggerVariable = 'TriggerVariable';
    /** Aktion des Formulars: Das Format wurde umgestellt */
    private const ActionFormatChanged = 'FormatChanged';
    /** Hinweis im Formular, dass die Codes der Auslöser zum bisherigen Format gehören */
    private const FormFormatHint = 'FormatHint';
    /** Derselbe Hinweis als Meldung, die beim Umstellen des Formats aufgeht */
    private const FormFormatAlert = 'FormatAlert';
    /** Aktion des Formulars: Im Dialog eines Auslösers wurde ein anderer Code gewählt */
    private const ActionTriggerCode = 'TriggerCode';
    /** Statusvariablen */
    private const VarTransmission = 'TRANSMISSION';
    private const VarQueue = 'QUEUE';
    private const VarLastAck = 'LAST_ACK';
    /** Timer */
    private const TimerTransmit = 'Transmit';
    private const TimerSupervision = 'Supervision';
    private const TimerTest = 'Test';
    /** Status */
    private const StatusInvalidConfig = IS_EBASE + 1;
    private const StatusInvalidTrigger = IS_EBASE + 2;
    /** Semaphore */
    private const LockQueue = 'Queue';
    /** Felder eines Eintrags der Warteschlange */
    private const EntryType = 'Type';
    private const EntryData = 'Data';
    private const EntryExtendedData = 'ExtendedData';
    /** Farben der Darstellungen */
    private const ColorGreen = 0x4CAF50;
    private const ColorRed = 0xF44336;
    /** Codes der Testmeldung (manuell ausgelöst) */
    private const TestCodeSia = 'RX';
    private const TestCodeCid = '1601';
    /** Codes der zyklischen Testmeldung (selbsttätig gesendet) */
    private const CyclicTestCodeSia = 'RP';
    private const CyclicTestCodeCid = '1602';
    /** Größter Abstand der zyklischen Testmeldung in Minuten (24 Stunden) */
    private const MaxTestInterval = 1440;

    /**
     * Nur für Unit-Tests: ersetzt die Netzwerkverbindung.
     * Erhält den Rahmen, Adresse, Port und Protokoll und liefert die Bytes der Antwort.
     *
     * @var null|\Closure
     */
    public static ?\Closure $Transport = null;

    /**
     * Create
     *
     * @return void
     */
    public function Create(): void
    {
        parent::Create();
        $this->RegisterPropertyString(self::PropertyHost, '');
        $this->RegisterPropertyInteger(self::PropertyPort, 0);
        $this->RegisterPropertyInteger(self::PropertyProtocol, self::ProtocolTcp);
        $this->RegisterPropertyString(self::PropertyAccount, '');
        $this->RegisterPropertyString(self::PropertyKey, '');
        $this->RegisterPropertyInteger(self::PropertyFormat, self::FormatSiaDcs);
        $this->RegisterPropertyString(self::PropertyReceiverNumber, '');
        $this->RegisterPropertyString(self::PropertyLinePrefix, '0');
        $this->RegisterPropertyInteger(self::PropertyTimeout, 20);
        $this->RegisterPropertyInteger(self::PropertyRetries, 3);
        $this->RegisterPropertyInteger(self::PropertySupervisionInterval, 0);
        $this->RegisterPropertyString(self::PropertyTriggers, '[]');
        $this->RegisterPropertyInteger(self::PropertyTestInterval, 0);
        $this->RegisterPropertyString(self::PropertyTestStart, '{"hour":0,"minute":0,"second":0}');
        $this->RegisterTimer(self::TimerTransmit, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . self::TimerTransmit . '", true);');
        $this->RegisterTimer(self::TimerSupervision, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . self::TimerSupervision . '", true);');
        $this->RegisterTimer(self::TimerTest, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . self::TimerTest . '", true);');
        $this->Queue = [];
        $this->Sequence = 0;
        $this->TimeOffset = 0;
        $this->Worker = 0;
    }

    /**
     * ApplyChanges
     *
     * @return void
     */
    public function ApplyChanges(): void
    {
        $this->SetTimerInterval(self::TimerTransmit, 0);
        $this->SetTimerInterval(self::TimerSupervision, 0);
        $this->SetTimerInterval(self::TimerTest, 0);
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        // Wartende Meldungen gehören zur alten Konfiguration und werden verworfen.
        $this->Queue = [];
        $this->Sequence = 0;
        $this->TimeOffset = 0;
        $this->Worker = 0;

        parent::ApplyChanges();

        $this->MaintainVariable(self::VarTransmission, $this->Translate('Transmission'), VARIABLETYPE_BOOLEAN, [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'ICON'         => 'link',
            'OPTIONS'      => json_encode([
                ['Value' => false, 'Caption' => $this->Translate('Failed'), 'IconValue' => '', 'IconActive' => false, 'ColorActive' => true, 'ColorValue' => self::ColorRed, 'ContentColorActive' => false, 'ContentColorValue' => -1],
                ['Value' => true, 'Caption' => $this->Translate('OK'), 'IconValue' => '', 'IconActive' => false, 'ColorActive' => true, 'ColorValue' => self::ColorGreen, 'ContentColorActive' => false, 'ContentColorValue' => -1]
            ])
        ], 1, true);
        $this->MaintainVariable(self::VarQueue, $this->Translate('Waiting messages'), VARIABLETYPE_INTEGER, [
            'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
            'DIGITS'       => 0
        ], 2, true);
        $this->MaintainVariable(self::VarLastAck, $this->Translate('Last acknowledgement'), VARIABLETYPE_INTEGER, [
            'PRESENTATION'    => VARIABLE_PRESENTATION_DATE_TIME,
            'DATE'            => 1,
            'MONTH_TEXT'      => false,
            'DAY_OF_THE_WEEK' => false,
            'TIME'            => 2
        ], 3, true);
        $this->SetValue(self::VarQueue, 0);
        $this->RegisterTriggers();

        $Settings = $this->GetSettings();
        if ($Settings === null) {
            $this->SetSummary('');
            $this->SetStatus($this->IsUnconfigured() ? IS_INACTIVE : self::StatusInvalidConfig);
            return;
        }
        $this->SetSummary((($Settings[self::PropertyProtocol] === self::ProtocolUdp) ? 'UDP ' : 'TCP ') . $Settings[self::PropertyHost] . ':' . $Settings[self::PropertyPort]);
        $Valid = true;
        $this->GetTriggers($Settings[self::PropertyFormat], $Valid);
        $this->SetStatus($Valid ? IS_ACTIVE : self::StatusInvalidTrigger);
        $this->SetTimerInterval(self::TimerSupervision, $Settings[self::PropertySupervisionInterval] * 1000);
        if ($this->StartTestTimer() && (IPS_GetKernelRunlevel() == KR_READY)) {
            // Wie ein Übertragungsgerät: Nach dem Ändern der Einstellungen meldet sich der Sender mit einer Testmeldung.
            // Beim Start von Symcon folgt sie mit IPS_KERNELSTARTED (siehe MessageSink), vorher kann nicht gesendet werden.
            $this->SendCyclicTest($Settings[self::PropertyFormat]);
        }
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
            // Symcon ist gestartet, die Instanz ist betriebsbereit: mit einer Testmeldung melden.
            $Settings = $this->GetSettings();
            if (($Settings !== null) && $this->StartTestTimer()) {
                $this->SendCyclicTest($Settings[self::PropertyFormat]);
            }
            return;
        }
        // $Data: [0] neuer Wert, [1] Wert hat sich geändert, [2] alter Wert
        if (($Message == VM_UPDATE) && ($Data[1] ?? false)) {
            $this->HandleTrigger($SenderID, $Data[0], $Data[2] ?? null);
        }
    }

    /**
     * GetConfigurationForm
     *
     * @return string
     */
    public function GetConfigurationForm(): string
    {
        $Form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        foreach ($Form['elements'] as &$Element) {
            if (($Element['name'] ?? '') === self::PropertyTriggers) {
                // Der Dialog einer Zeile hängt von ihrer Variable und vom gewählten Format ab.
                $Element['form'] = $this->TriggerFormCode();
            }
        }
        return json_encode($Form);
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
        switch ($Ident) {
            case self::TimerTransmit:
                $this->Process();
                return;
            case self::TimerSupervision:
                // Ein Lebenszeichen ist nur nötig, wenn gerade keine Meldung wartet.
                if (count($this->Queue) === 0) {
                    $this->Enqueue(MessageType::Supervision, '', []);
                }
                return;
            case self::ActionTriggerVariable:
                // Die Wertauswahl im Dialog eines Auslösers richtet sich nach der gewählten Variable.
                $this->UpdateFormField(self::ColumnValue, 'variableID', (int) $Value);
                return;
            case self::TimerTest:
                $Settings = $this->GetSettings();
                if (($Settings !== null) && $this->StartTestTimer()) {
                    $this->SendCyclicTest($Settings[self::PropertyFormat]);
                }
                return;
            case self::ActionFormatChanged:
                // Die gespeicherten Auslöser tragen Codes des gespeicherten Formats.
                $Rows = json_decode($this->ReadPropertyString(self::PropertyTriggers), true);
                $HasTriggers = is_array($Rows) && (count($Rows) > 0);
                $Show = $HasTriggers && ((int) $Value !== $this->ReadPropertyInteger(self::PropertyFormat));
                // Der Text bleibt stehen, solange das abweichende Format gewählt ist; die Meldung geht einmal auf.
                $this->UpdateFormField(self::FormFormatHint, 'visible', $Show);
                if ($Show) {
                    $this->UpdateFormField(self::FormFormatAlert, 'visible', true);
                }
                return;
            case self::ActionTriggerCode:
                // Zum gewählten Code die passende Rückstellung vorwählen; der Nutzer kann sie danach ändern.
                $this->UpdateFormField(self::ColumnRestoreCode, 'value', self::DefaultRestoreCode((string) $Value));
                return;
        }
        echo sprintf($this->Translate('Invalid Ident: %s'), $Ident) . PHP_EOL;
    }

    /**
     * Stellt eine Meldung in die Warteschlange. Gesendet wird im Hintergrund, eine Meldung nach der anderen.
     *
     * @param string $Code SIA-DCS: zwei Buchstaben (z. B. `BA`). Contact ID: drei Zeichen (z. B. `130`, neues Ereignis)
     *                     oder vier Zeichen mit vorangestelltem Kennzeichen (`1130` neu, `3130` Rückstellung, `6130` Status)
     * @param int    $Area Bereich (SIA-DCS 0 bis 9999, Contact ID 0 bis 99), 0 = ohne
     * @param int    $Zone Zone oder Benutzer (SIA-DCS 0 bis 9999, Contact ID 0 bis 999), 0 = ohne
     * @param string $Text Freier Text zur Meldung, leer = ohne
     *
     * @return bool true, wenn die Meldung in der Warteschlange steht
     */
    public function SendEvent(string $Code, int $Area, int $Zone, string $Text): bool
    {
        $Settings = $this->GetSettings();
        if ($Settings === null) {
            echo $this->Translate('The instance is not configured correctly.') . PHP_EOL;
            return false;
        }
        $ExtendedData = [];
        $Error = '';
        $Data = self::BuildData($Settings[self::PropertyFormat], $Code, $Area, $Zone, $Text, $ExtendedData, $Error);
        if ($Data === null) {
            echo $this->Translate($Error) . PHP_EOL;
            return false;
        }
        $this->Enqueue(($Settings[self::PropertyFormat] === self::FormatAdmCid) ? MessageType::AdmCid : MessageType::SiaDcs, $Data, $ExtendedData);
        return true;
    }

    /**
     * Sendet eine Testmeldung (SIA-DCS `RX`, Contact ID `601`).
     *
     * @return bool true, wenn die Meldung in der Warteschlange steht
     */
    public function SendTestMessage(): bool
    {
        $Format = $this->ReadPropertyInteger(self::PropertyFormat);
        return $this->SendEvent(($Format === self::FormatAdmCid) ? self::TestCodeCid : self::TestCodeSia, 0, 0, '');
    }

    /**
     * Liefert die bekannten Ereigniscodes eines Formats mit ihrer Bedeutung in der Sprache des Systems.
     * Die Formulare der Auslöser und der Aktionen bauen daraus ihre Auswahl.
     *
     * @param int $Format 0 = SIA-DCS, 1 = Contact ID
     *
     * @return array Liste mit `Code` und `Text` je Eintrag, alphabetisch nach der übersetzten Bedeutung sortiert
     *               (bei gleicher Bedeutung nach Code). Eine Liste, weil Symcon ein Array mit Schlüsseln nach Schlüssel umsortiert.
     */
    public function GetEventCodes(int $Format): array
    {
        $Codes = [];
        // Codes, deren Text einen Zusatz bekommt: Code => Text mit Platzhalter
        $Suffixes = [];
        if ($Format === self::FormatAdmCid) {
            foreach (EventCodes::Cid as $Code => $Text) {
                $Codes[(string) $Code] = $Text;
            }
            foreach (EventClassifier::CidCodes as $Code => $Entry) {
                if (($Entry[0] === Category::Arm) && ($Entry[1] !== '') && ($Entry[2] !== '')) {
                    // Scharf und Unscharf sind bei Contact ID derselbe Code mit anderem Kennzeichen (3 = scharf, 1 = unscharf).
                    // Beide stehen einzeln in der Liste, mit dem Kennzeichen vor dem Code.
                    unset($Codes[(string) $Code]);
                    $Codes['3' . $Code] = $Entry[2];
                    $Codes['1' . $Code] = $Entry[1];
                    if (($Entry[3] ?? ArmState::Armed) === ArmState::Partial) {
                        // Das Unscharf der Codes für „intern scharf“ wäre sonst nicht vom normalen Unscharf zu unterscheiden.
                        $Suffixes['1' . $Code] = '%s (after partially armed)';
                    }
                    continue;
                }
                if ($Entry[1] !== '') {
                    $Codes[(string) $Code] = $Entry[1];
                }
            }
        } else {
            $Codes = EventCodes::Sia;
            foreach (EventClassifier::SiaCodes as $Code => $Entry) {
                $Codes[$Code] = $Entry[1];
            }
        }
        $Rows = [];
        foreach ($Codes as $Code => $Text) {
            $Text = $this->Translate($Text);
            if (isset($Suffixes[$Code])) {
                $Text = sprintf($this->Translate($Suffixes[$Code]), $Text);
            }
            // Umlaute wie ihre Grundbuchstaben einsortieren, Groß- und Kleinschreibung ohne Bedeutung
            $Rows[] = [(string) $Code, $Text, mb_strtolower(strtr($Text, ['Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']))];
        }
        usort($Rows, fn (array $A, array $B): int => (($A[2] <=> $B[2]) !== 0) ? ($A[2] <=> $B[2]) : strcmp($A[0], $B[0]));
        return array_map(fn (array $Row): array => ['Code' => $Row[0], 'Text' => $Row[1]], $Rows);
    }

    //################# PRIVATE

    /**
     * Liefert den PHP-Code, der den Dialog einer Zeile der Auslöser baut (Parameter `form` der Liste).
     * Er läuft als eigenes Skript: `$id` ist die Instanz, `$Triggers` die Zeile, `$Format` das im Formular gewählte Format.
     */
    private function TriggerFormCode(): string
    {
        $Elements = [
            [
                'type'     => 'SelectVariable',
                'name'     => self::ColumnVariable,
                'caption'  => $this->Translate('Variable'),
                'width'    => '600px',
                'onChange' => 'IPS_RequestAction($id, "' . self::ActionTriggerVariable . '", $' . self::ColumnVariable . ');'
            ],
            [
                'type'       => 'SelectValue',
                'name'       => self::ColumnValue,
                'caption'    => $this->Translate('Value'),
                'variableID' => 1,
                'width'      => '600px'
            ],
            [
                'type'    => 'Label',
                'caption' => $this->Translate('When the variable takes this value, the code is sent. When it leaves the value, the restore code is sent.')
            ],
            [
                'type'  => 'RowLayout',
                'items' => [
                    [
                        'type'     => 'Select',
                        'name'     => self::ColumnCode,
                        'caption'  => $this->Translate('Code'),
                        'width'    => '400px',
                        'options'  => [],
                        'onChange' => 'IPS_RequestAction($id, "' . self::ActionTriggerCode . '", $' . self::ColumnCode . ');'
                    ],
                    ['type' => 'Select', 'name' => self::ColumnRestoreCode, 'caption' => $this->Translate('Restore code'), 'width' => '400px', 'options' => []]
                ]
            ],
            [
                'type'  => 'RowLayout',
                'items' => [
                    ['type' => 'NumberSpinner', 'name' => self::ColumnArea, 'caption' => $this->Translate('Area'), 'minimum' => 0, 'maximum' => 9999],
                    ['type' => 'NumberSpinner', 'name' => self::ColumnZone, 'caption' => $this->Translate('Zone'), 'minimum' => 0, 'maximum' => 9999],
                    ['type' => 'ValidationTextBox', 'name' => self::ColumnText, 'caption' => $this->Translate('Text')]
                ]
            ],
            [
                'type'    => 'Label',
                'caption' => $this->Translate('Additional condition (optional): the code is only sent while the condition is fulfilled.')
            ],
            [
                'type'  => 'SelectCondition',
                'name'  => self::ColumnCondition,
                'multi' => true
            ]
        ];
        return implode("\n", [
            '$Form = ' . var_export($Elements, true) . ';',
            '$Options = [];',
            'foreach (DC09_GetEventCodes($id, $Format) as $Entry) {',
            '    $Options[] = [\'caption\' => $Entry[\'Code\'] . \' - \' . $Entry[\'Text\'], \'value\' => (string) $Entry[\'Code\']];',
            '}',
            '$Form[1][\'variableID\'] = (int) ($' . self::PropertyTriggers . '[\'' . self::ColumnVariable . '\'] ?? 1);',
            '$Form[3][\'items\'][0][\'options\'] = array_merge([[\'caption\' => ' . var_export($this->Translate('Please select'), true) . ', \'value\' => \'\']], $Options);',
            '$Form[3][\'items\'][1][\'options\'] = array_merge([[\'caption\' => ' . var_export($this->Translate('None'), true) . ', \'value\' => \'\']], $Options);',
            'return $Form;'
        ]);
    }

    /**
     * Stellt die zyklische Testmeldung in die Warteschlange (SIA-DCS `RP`, Contact ID `602`).
     */
    private function SendCyclicTest(int $Format): void
    {
        $ExtendedData = [];
        $Error = '';
        $Cid = $Format === self::FormatAdmCid;
        $Data = self::BuildData($Format, $Cid ? self::CyclicTestCodeCid : self::CyclicTestCodeSia, 0, 0, '', $ExtendedData, $Error);
        if ($Data !== null) {
            $this->Enqueue($Cid ? MessageType::AdmCid : MessageType::SiaDcs, $Data, $ExtendedData);
        }
    }

    /**
     * Stellt den Timer auf die nächste zyklische Testmeldung.
     *
     * @return bool false, wenn die zyklische Testmeldung abgeschaltet ist
     */
    private function StartTestTimer(): bool
    {
        $Interval = min(self::MaxTestInterval, max(0, $this->ReadPropertyInteger(self::PropertyTestInterval)));
        if ($Interval === 0) {
            $this->SetTimerInterval(self::TimerTest, 0);
            return false;
        }
        $Start = json_decode($this->ReadPropertyString(self::PropertyTestStart), true);
        $StartSeconds = is_array($Start) ? ((int) ($Start['hour'] ?? 0) * 3600 + (int) ($Start['minute'] ?? 0) * 60 + (int) ($Start['second'] ?? 0)) : 0;
        $this->SetTimerInterval(self::TimerTest, self::NextTestDelay($Interval * 60, $StartSeconds, time()) * 1000);
        return true;
    }

    /**
     * Liefert die Sekunden bis zur nächsten zyklischen Testmeldung.
     * Das Raster beginnt jeden Tag zur Startzeit neu: Startzeit, Startzeit + Abstand, Startzeit + 2 × Abstand …
     *
     * @param int $Interval     Abstand in Sekunden (größer 0)
     * @param int $StartSeconds Startzeit als Sekunden seit Mitternacht (Ortszeit)
     * @param int $Now          aktueller Zeitpunkt (Unix-Zeit)
     */
    private static function NextTestDelay(int $Interval, int $StartSeconds, int $Now): int
    {
        $StartSeconds = max(0, min(86399, $StartSeconds));
        $Hour = intdiv($StartSeconds, 3600);
        $Minute = intdiv($StartSeconds % 3600, 60);
        $Second = $StartSeconds % 60;
        // Letzte Startzeit, die nicht in der Zukunft liegt (heute oder gestern), und die darauf folgende.
        // mktime rechnet in Ortszeit, die Umstellung der Sommerzeit ist damit berücksichtigt.
        $Anchor = mktime($Hour, $Minute, $Second, (int) date('n', $Now), (int) date('j', $Now), (int) date('Y', $Now));
        $Offset = 0;
        if ($Anchor > $Now) {
            $Offset = -1;
            $Anchor = mktime($Hour, $Minute, $Second, (int) date('n', $Now), (int) date('j', $Now) - 1, (int) date('Y', $Now));
        }
        $NextAnchor = mktime($Hour, $Minute, $Second, (int) date('n', $Now), (int) date('j', $Now) + $Offset + 1, (int) date('Y', $Now));
        $Next = $Anchor + (intdiv($Now - $Anchor, $Interval) + 1) * $Interval;
        return max(1, min($Next, $NextAnchor) - $Now);
    }

    /**
     * Liefert den Code der Rückstellung, der zu einem Code üblicherweise gehört.
     * Contact ID (drei Zeichen): derselbe Code, er wird mit dem Kennzeichen 3 gesendet.
     * Contact ID mit Kennzeichen (z. B. `3400` scharf): derselbe Code mit dem anderen Kennzeichen (`1400` unscharf).
     * SIA-DCS (zwei Buchstaben): der Code der Rückstellung aus der Codetabelle, leer, wenn es keinen gibt.
     */
    private static function DefaultRestoreCode(string $Code): string
    {
        $Code = strtoupper(trim($Code));
        if (preg_match('/^[0-9A-F]{3}$/', $Code)) {
            return $Code;
        }
        if (preg_match('/^([13])([0-9A-F]{3})$/', $Code, $Parts)) {
            return (($Parts[1] === '1') ? '3' : '1') . $Parts[2];
        }
        return EventClassifier::restoreCode($Code);
    }

    /**
     * Vergleicht den Wert einer Variable mit dem Vergleichswert eines Auslösers.
     */
    private static function Matches(mixed $Value, mixed $Target, int $VariableType): bool
    {
        if (($Value === null) || is_array($Value) || is_array($Target)) {
            return false;
        }
        switch ($VariableType) {
            case VARIABLETYPE_BOOLEAN:
                return (bool) $Value === (bool) $Target;
            case VARIABLETYPE_INTEGER:
                return is_numeric($Value) && is_numeric($Target) && ((int) $Value === (int) $Target);
            case VARIABLETYPE_FLOAT:
                return is_numeric($Value) && is_numeric($Target) && (abs((float) $Value - (float) $Target) < 0.000001);
        }
        return (string) $Value === (string) $Target;
    }

    /**
     * Liefert die Variablen, die eine Bedingung (Format von SelectCondition) verwendet.
     *
     * @return int[]
     */
    private static function ConditionVariables(string $Condition): array
    {
        $Variables = [];
        $List = json_decode($Condition, true);
        foreach (is_array($List) ? $List : [] as $Entry) {
            foreach ($Entry['rules']['variable'] ?? [] as $Rule) {
                $Variables[] = (int) ($Rule['variableID'] ?? 0);
                if ((int) ($Rule['type'] ?? 0) === 1) {
                    // Vergleich mit dem Wert einer anderen Variable
                    $Variables[] = (int) ($Rule['value'] ?? 0);
                }
            }
        }
        return array_values(array_unique(array_filter($Variables, fn (int $VariableID): bool => $VariableID >= 10000)));
    }

    /**
     * Baut die Nutzlast einer Meldung.
     *
     * @param array  $ExtendedData Zusatzdaten der Meldung (Ausgabe)
     * @param string $Error        Fehlertext als Schlüssel der Übersetzung (Ausgabe)
     *
     * @return null|string Nutzlast ohne Kontonummer oder null bei ungültigen Angaben
     */
    private static function BuildData(int $Format, string $Code, int $Area, int $Zone, string $Text, array &$ExtendedData, string &$Error): ?string
    {
        $ExtendedData = [];
        $Text = trim($Text);
        if (preg_match('/[\[\]|^\/\x00-\x1F]/', $Text)) {
            $Error = 'The text must not contain the characters [ ] | ^ / or control characters.';
            return null;
        }
        // Auf der Leitung ISO-8859-1, wie es Alarmzentralen senden. Zeichen außerhalb davon werden zu „?“.
        $Text = mb_convert_encoding($Text, 'ISO-8859-1', 'UTF-8');
        $Code = strtoupper(trim($Code));
        if ($Format === self::FormatAdmCid) {
            if (!preg_match('/^([136]?)([0-9A-F]{3})$/', $Code, $Parts)) {
                $Error = 'A Contact ID code has three characters, optionally preceded by the qualifier 1, 3 or 6.';
                return null;
            }
            if (($Area < 0) || ($Area > 99) || ($Zone < 0) || ($Zone > 999)) {
                $Error = 'Contact ID allows areas from 0 to 99 and zones from 0 to 999.';
                return null;
            }
            if ($Text !== '') {
                $ExtendedData[] = ['Id' => 'I', 'Value' => $Text];
            }
            return sprintf('%s%s %02d %03d', ($Parts[1] !== '') ? $Parts[1] : '1', $Parts[2], $Area, $Zone);
        }
        if (!preg_match('/^[A-Z]{2}$/', $Code)) {
            $Error = 'A SIA-DCS code has two letters.';
            return null;
        }
        if (($Area < 0) || ($Area > 9999) || ($Zone < 0) || ($Zone > 9999)) {
            $Error = 'SIA-DCS allows areas and zones from 0 to 9999.';
            return null;
        }
        return 'N' . (($Area > 0) ? 'ri' . $Area : '') . '/' . $Code . (($Zone > 0) ? (string) $Zone : '') . (($Text !== '') ? '^' . $Text . '^' : '');
    }

    /**
     * Stellt eine Meldung in die Warteschlange und stößt die Übertragung im Hintergrund an.
     */
    private function Enqueue(string $Type, string $Data, array $ExtendedData): void
    {
        $Locked = $this->lock(self::LockQueue);
        $Queue = $this->Queue;
        $Dropped = 0;
        while (count($Queue) >= self::MaxQueue) {
            array_shift($Queue);
            $Dropped++;
        }
        $Queue[] = [
            self::EntryType         => $Type,
            self::EntryData         => $Data,
            self::EntryExtendedData => $ExtendedData
        ];
        $this->Queue = $Queue;
        if ($Locked) {
            $this->unlock(self::LockQueue);
        }
        if ($Dropped > 0) {
            $this->LogMessage($this->Translate('The queue is full, the oldest message was discarded.'), KL_WARNING);
        }
        $this->SendDebug('Queued', $Type . ' ' . $Data, 0);
        $this->SetValue(self::VarQueue, count($Queue));
        // Entkoppelt: Der Aufrufer (Skript, Variablenänderung) wartet nicht auf den Empfänger.
        IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', "' . self::TimerTransmit . '", true);');
    }

    /**
     * Überträgt die wartenden Meldungen nacheinander. Es läuft immer nur eine Übertragung je Instanz.
     */
    private function Process(): void
    {
        $Settings = $this->GetSettings();
        if ($Settings === null) {
            $this->SetTimerInterval(self::TimerTransmit, 0);
            return;
        }
        if (!$this->StartWorker($Settings[self::PropertyTimeout])) {
            return;
        }
        $this->SetTimerInterval(self::TimerTransmit, 0);
        $Attempts = 0;
        $Raw = '';
        $Sequence = '';
        while (($Entry = $this->NextEntry()) !== null) {
            if ($Raw === '') {
                $Number = ($this->Sequence % 9999) + 1;
                $this->Sequence = $Number;
                $Sequence = sprintf('%04d', $Number);
                try {
                    $Raw = FrameBuilder::event(
                        $Entry[self::EntryType],
                        $Number,
                        $Settings[self::PropertyAccount],
                        $Entry[self::EntryData],
                        $Settings[self::PropertyKey],
                        $Settings[self::PropertyReceiverNumber],
                        $Settings[self::PropertyLinePrefix],
                        time() + $this->TimeOffset,
                        $Entry[self::EntryExtendedData]
                    );
                } catch (ProtocolException $Exception) {
                    $this->RemoveFirst();
                    $this->LogMessage(sprintf($this->Translate('Message discarded: %s'), $Exception->getMessage()), KL_ERROR);
                    continue;
                }
            }
            $Attempts++;
            switch ($this->Exchange($Raw, $Sequence, $Settings)) {
                case MessageType::Ack:
                    $this->RemoveFirst();
                    $this->SetValue(self::VarTransmission, true);
                    $this->SetValue(self::VarLastAck, time());
                    $Attempts = 0;
                    $Raw = '';
                    continue 2;
                case MessageType::Duh:
                    // Der Empfänger kann mit der Meldung nichts anfangen, eine Wiederholung ändert daran nichts.
                    $this->RemoveFirst();
                    $this->LogMessage(sprintf($this->Translate('The receiver rejected the message (DUH): %s'), $Entry[self::EntryType] . ' ' . $Entry[self::EntryData]), KL_ERROR);
                    $Attempts = 0;
                    $Raw = '';
                    continue 2;
                case MessageType::Nak:
                    // Der Zeitversatz ist übernommen, die Wiederholung bekommt einen neuen Zeitstempel.
                    $Raw = '';
                    break;
            }
            if ($Attempts > $Settings[self::PropertyRetries]) {
                // Alle Wiederholungen ohne Quittung: nach einer Pause von vorn beginnen.
                $this->StopWorker();
                $this->SetValue(self::VarTransmission, false);
                $this->LogMessage($this->Translate('The receiver does not acknowledge the message. Next attempt after a pause.'), KL_ERROR);
                $this->SetTimerInterval(self::TimerTransmit, self::RetryPause * 1000);
                return;
            }
        }
    }

    /**
     * Sendet einen Rahmen über eine eigene Verbindung und wartet auf die Antwort des Empfängers.
     *
     * @return string MessageType::Ack, MessageType::Duh, MessageType::Nak oder leer ohne gültige Antwort
     */
    private function Exchange(string $Raw, string $Sequence, array $Settings): string
    {
        $Host = $Settings[self::PropertyHost];
        $Port = $Settings[self::PropertyPort];
        $Udp = $Settings[self::PropertyProtocol] === self::ProtocolUdp;
        $this->SendDebug('Send', trim($Raw), 0);
        if (self::$Transport !== null) {
            $Buffer = (string) (self::$Transport)($Raw, $Host, $Port, $Settings[self::PropertyProtocol]);
            foreach ($this->SplitResponse($Buffer, true) as $Line) {
                $Result = $this->Evaluate($Line, $Sequence, $Settings);
                if ($Result !== '') {
                    return $Result;
                }
            }
            return '';
        }
        $Deadline = microtime(true) + $Settings[self::PropertyTimeout];
        $Address = ($Udp ? 'udp://' : 'tcp://') . (str_contains($Host, ':') ? '[' . $Host . ']' : $Host) . ':' . $Port;
        $ErrorCode = 0;
        $ErrorText = '';
        $Socket = @stream_socket_client($Address, $ErrorCode, $ErrorText, (float) $Settings[self::PropertyTimeout]);
        if ($Socket === false) {
            $this->SendDebug('Connect failed', $ErrorText, 0);
            return '';
        }
        try {
            if (@fwrite($Socket, $Raw) === false) {
                $this->SendDebug('Send failed', $Address, 0);
                return '';
            }
            $Buffer = '';
            while (($Remaining = $Deadline - microtime(true)) > 0) {
                $Read = [$Socket];
                $Write = null;
                $Except = null;
                $Seconds = (int) $Remaining;
                if (@stream_select($Read, $Write, $Except, $Seconds, (int) (($Remaining - $Seconds) * 1000000)) < 1) {
                    break;
                }
                $Chunk = @fread($Socket, 4096);
                if (($Chunk === false) || ($Chunk === '')) {
                    // Verbindung vom Empfänger geschlossen oder (UDP) Ziel nicht erreichbar
                    break;
                }
                $Buffer .= $Chunk;
                foreach ($this->SplitResponse($Buffer, $Udp) as $Line) {
                    $Result = $this->Evaluate($Line, $Sequence, $Settings);
                    if ($Result !== '') {
                        return $Result;
                    }
                }
            }
        } finally {
            fclose($Socket);
        }
        $this->SendDebug('No response', $Address, 0);
        return '';
    }

    /**
     * Entnimmt dem Puffer die vollständigen Rahmen.
     *
     * @param bool $Complete true: Der Rest des Puffers ist ein ganzer Rahmen (UDP-Paket ohne abschließendes CR)
     *
     * @return string[]
     */
    private function SplitResponse(string &$Buffer, bool $Complete): array
    {
        $Lines = FrameSplitter::extract($Buffer);
        if ($Complete && (trim($Buffer) !== '')) {
            $Lines[] = trim($Buffer);
            $Buffer = '';
        }
        return $Lines;
    }

    /**
     * Wertet eine Antwort des Empfängers zur gesendeten Meldung aus.
     *
     * @return string MessageType::Ack, MessageType::Duh, MessageType::Nak oder leer, wenn die Antwort nicht zählt
     */
    private function Evaluate(string $Line, string $Sequence, array $Settings): string
    {
        $this->SendDebug('Receive', $Line, 0);
        try {
            $Frame = Frame::parse($Line);
        } catch (ProtocolException $Exception) {
            $this->SendDebug('Ignored', $Exception->getMessage(), 0);
            return '';
        }
        if (!$Frame->isCrcValid() || !$Frame->isResponse()) {
            $this->SendDebug('Ignored', 'Wrong checksum or not a response', 0);
            return '';
        }
        $Key = $Settings[self::PropertyKey];
        $Decoded = true;
        try {
            $Frame->decode($Frame->Encrypted ? $Key : '');
        } catch (ProtocolException $Exception) {
            $Decoded = false;
        }
        if ($Frame->Type === MessageType::Nak) {
            // Der Empfänger lehnt den Zeitstempel ab und nennt seine Uhrzeit.
            if ($Decoded && ($Frame->Timestamp !== null)) {
                $this->TimeOffset = $Frame->Timestamp - time();
                $this->SendDebug('Time offset', $this->TimeOffset, 0);
            }
            return MessageType::Nak;
        }
        if ($Frame->Encrypted && !$Decoded) {
            $this->SendDebug('Ignored', 'Response could not be decrypted', 0);
            return '';
        }
        if (($Frame->Type !== MessageType::Duh) && ($Key !== '') && !$Frame->Encrypted) {
            // Eine unverschlüsselte Quittung zu einer verschlüsselten Meldung könnte gefälscht sein.
            $this->SendDebug('Ignored', 'Unencrypted acknowledgement for an encrypted message', 0);
            return '';
        }
        if (($Frame->Account !== '') && ($Frame->Account !== $Settings[self::PropertyAccount])) {
            $this->SendDebug('Ignored', 'Response for another account', 0);
            return '';
        }
        if ($Frame->Sequence !== $Sequence) {
            $this->SendDebug('Ignored', 'Response does not belong to the sent message', 0);
            return '';
        }
        return ($Frame->Type === MessageType::Duh) ? MessageType::Duh : MessageType::Ack;
    }

    /**
     * Meldet die Übertragung als laufend an.
     *
     * @return bool false, wenn bereits eine Übertragung läuft
     */
    private function StartWorker(int $Timeout): bool
    {
        $Locked = $this->lock(self::LockQueue);
        $Worker = $this->Worker;
        // Eine Übertragung, die sich länger nicht gemeldet hat, gilt als abgebrochen.
        $Running = ($Worker !== 0) && ((time() - $Worker) < ($Timeout * 2 + 10));
        if (!$Running) {
            $this->Worker = time();
        }
        if ($Locked) {
            $this->unlock(self::LockQueue);
        }
        return !$Running;
    }

    /**
     * Meldet die laufende Übertragung ab.
     */
    private function StopWorker(): void
    {
        $Locked = $this->lock(self::LockQueue);
        $this->Worker = 0;
        if ($Locked) {
            $this->unlock(self::LockQueue);
        }
    }

    /**
     * Liefert die erste wartende Meldung. Ist die Warteschlange leer, wird die Übertragung abgemeldet.
     */
    private function NextEntry(): ?array
    {
        $Locked = $this->lock(self::LockQueue);
        $Entry = $this->Queue[0] ?? null;
        $this->Worker = ($Entry === null) ? 0 : time();
        if ($Locked) {
            $this->unlock(self::LockQueue);
        }
        return $Entry;
    }

    /**
     * Entfernt die erste Meldung aus der Warteschlange.
     */
    private function RemoveFirst(): void
    {
        $Locked = $this->lock(self::LockQueue);
        $Queue = $this->Queue;
        array_shift($Queue);
        $this->Queue = $Queue;
        if ($Locked) {
            $this->unlock(self::LockQueue);
        }
        $this->SetValue(self::VarQueue, count($Queue));
    }

    /**
     * Sendet die Meldung zu einer geänderten Variable aus der Liste der Auslöser.
     * Nimmt die Variable den Vergleichswert an, geht der Code raus (wenn die zusätzliche Bedingung erfüllt ist),
     * verlässt sie ihn, der Code der Rückstellung.
     */
    private function HandleTrigger(int $VariableID, mixed $Value, mixed $OldValue): void
    {
        $Settings = $this->GetSettings();
        if (($Settings === null) || !IPS_VariableExists($VariableID)) {
            return;
        }
        $Format = $Settings[self::PropertyFormat];
        $VariableType = IPS_GetVariable($VariableID)['VariableType'];
        foreach ($this->GetTriggers($Format) as $Trigger) {
            if ($Trigger[self::ColumnVariable] !== $VariableID) {
                continue;
            }
            $Active = self::Matches($Value, $Trigger[self::ColumnValue], $VariableType);
            if ($Active === self::Matches($OldValue, $Trigger[self::ColumnValue], $VariableType)) {
                // Die Variable hat den Vergleichswert weder angenommen noch verlassen.
                continue;
            }
            $Code = $Active ? $Trigger[self::ColumnCode] : $Trigger[self::ColumnRestoreCode];
            if ($Code === '') {
                continue;
            }
            if ($Active && ($Trigger[self::ColumnCondition] !== '') && !IPS_IsConditionPassing($Trigger[self::ColumnCondition])) {
                $this->SendDebug('Trigger skipped', 'Condition not fulfilled: ' . $VariableID . ' ' . $Code, 0);
                continue;
            }
            // Contact ID: Ein Code ohne eigenes Kennzeichen geht als Rückstellung mit dem Kennzeichen 3 raus.
            if (($Format === self::FormatAdmCid) && !$Active && (strlen($Code) === 3)) {
                $Code = '3' . $Code;
            }
            $ExtendedData = [];
            $Error = '';
            $Data = self::BuildData($Format, $Code, $Trigger[self::ColumnArea], $Trigger[self::ColumnZone], $Trigger[self::ColumnText], $ExtendedData, $Error);
            if ($Data === null) {
                continue;
            }
            $this->Enqueue(($Format === self::FormatAdmCid) ? MessageType::AdmCid : MessageType::SiaDcs, $Data, $ExtendedData);
        }
    }

    /**
     * Beobachtet die Variablen der Auslöser und löst nicht mehr benötigte Beobachtungen.
     * Variablen aus den zusätzlichen Bedingungen werden nur als Referenz eingetragen, nicht beobachtet.
     */
    private function RegisterTriggers(): void
    {
        $Variables = [];
        $References = [];
        foreach ($this->GetTriggers($this->ReadPropertyInteger(self::PropertyFormat)) as $Trigger) {
            $Variables[$Trigger[self::ColumnVariable]] = true;
            $References[$Trigger[self::ColumnVariable]] = true;
            foreach (self::ConditionVariables($Trigger[self::ColumnCondition]) as $ConditionVariableID) {
                $References[$ConditionVariableID] = true;
            }
        }
        foreach ($this->GetMessageList() as $SenderID => $Messages) {
            if (in_array(VM_UPDATE, $Messages) && !isset($Variables[$SenderID])) {
                $this->UnregisterMessage($SenderID, VM_UPDATE);
            }
        }
        foreach ($this->GetReferenceList() as $ReferenceID) {
            if (!isset($References[$ReferenceID])) {
                $this->UnregisterReference($ReferenceID);
            }
        }
        foreach (array_keys($References) as $ReferenceID) {
            $this->RegisterReference($ReferenceID);
        }
        foreach (array_keys($Variables) as $VariableID) {
            $this->RegisterMessage($VariableID, VM_UPDATE);
        }
    }

    /**
     * Liefert die gültigen Zeilen der Liste der Auslöser.
     *
     * @param bool $Valid false, wenn eine Zeile keinen Vergleichswert, einen ungültigen Code oder eine ungültige Nummer hat (Ausgabe)
     */
    private function GetTriggers(int $Format, ?bool &$Valid = null): array
    {
        $Valid = true;
        $Rows = json_decode($this->ReadPropertyString(self::PropertyTriggers), true);
        if (!is_array($Rows)) {
            $Valid = false;
            return [];
        }
        // Contact ID: drei Zeichen, wahlweise mit vorangestelltem Kennzeichen 1 oder 3 (z. B. `3400` scharf, `1400` unscharf)
        $Pattern = ($Format === self::FormatAdmCid) ? '/^[13]?[0-9A-F]{3}$/' : '/^[A-Z]{2}$/';
        $Triggers = [];
        foreach ($Rows as $Row) {
            $VariableID = (int) ($Row[self::ColumnVariable] ?? 1);
            if (!IPS_VariableExists($VariableID)) {
                // Zeile ohne Auswahl oder gelöschte Variable
                continue;
            }
            // SelectValue speichert den Vergleichswert als JSON-Text.
            $Target = $Row[self::ColumnValue] ?? null;
            if (is_string($Target)) {
                $Target = json_decode($Target, true);
            }
            // SelectCondition liefert die Bedingung als JSON-Text; eine leere Liste bedeutet „keine Bedingung“.
            $Condition = $Row[self::ColumnCondition] ?? '';
            if (is_array($Condition)) {
                $Condition = json_encode($Condition);
            }
            $Condition = is_array(json_decode((string) $Condition, true)) ? (string) $Condition : '';
            if (count(json_decode($Condition === '' ? '[]' : $Condition, true)) === 0) {
                $Condition = '';
            }
            if (($Target === null) || is_array($Target)) {
                $Valid = false;
                continue;
            }
            $Trigger = [
                self::ColumnVariable    => $VariableID,
                self::ColumnValue       => $Target,
                self::ColumnCode        => strtoupper(trim((string) ($Row[self::ColumnCode] ?? ''))),
                self::ColumnRestoreCode => strtoupper(trim((string) ($Row[self::ColumnRestoreCode] ?? ''))),
                self::ColumnArea        => (int) ($Row[self::ColumnArea] ?? 0),
                self::ColumnZone        => (int) ($Row[self::ColumnZone] ?? 0),
                self::ColumnText        => (string) ($Row[self::ColumnText] ?? ''),
                self::ColumnCondition   => $Condition
            ];
            $ExtendedData = [];
            $Error = '';
            $Ok = preg_match($Pattern, $Trigger[self::ColumnCode]) === 1;
            $Ok = $Ok && (($Trigger[self::ColumnRestoreCode] === '') || (preg_match($Pattern, $Trigger[self::ColumnRestoreCode]) === 1));
            $Ok = $Ok && (self::BuildData($Format, $Trigger[self::ColumnCode], $Trigger[self::ColumnArea], $Trigger[self::ColumnZone], $Trigger[self::ColumnText], $ExtendedData, $Error) !== null);
            if (!$Ok) {
                $Valid = false;
                continue;
            }
            $Triggers[] = $Trigger;
        }
        return $Triggers;
    }

    /**
     * Gibt an, ob Adresse oder Konto noch fehlen (Instanz ist dann inaktiv, nicht fehlerhaft).
     */
    private function IsUnconfigured(): bool
    {
        return (trim($this->ReadPropertyString(self::PropertyHost)) === '') || (trim($this->ReadPropertyString(self::PropertyAccount)) === '');
    }

    /**
     * Liefert die geprüften Einstellungen oder null, wenn Adresse, Port, Konto, Schlüssel, Empfänger oder Linie
     * fehlen oder ungültig sind. Der Schlüssel liegt darin als Bytes vor und wird nie ausgegeben.
     */
    private function GetSettings(): ?array
    {
        $Host = trim($this->ReadPropertyString(self::PropertyHost));
        $Port = $this->ReadPropertyInteger(self::PropertyPort);
        if (($Host === '') || preg_match('/[\s\/\[\]]/', $Host) || ($Port < 1) || ($Port > 65535)) {
            return null;
        }
        try {
            $Account = new Account($this->ReadPropertyString(self::PropertyAccount), trim($this->ReadPropertyString(self::PropertyKey)), KeyFormat::Hex);
        } catch (ProtocolException $Exception) {
            return null;
        }
        $Receiver = strtoupper(trim($this->ReadPropertyString(self::PropertyReceiverNumber)));
        $Line = strtoupper(trim($this->ReadPropertyString(self::PropertyLinePrefix)));
        if (!preg_match('/^[0-9A-F]{0,6}$/', $Receiver) || !preg_match('/^[0-9A-F]{1,6}$/', $Line)) {
            return null;
        }
        return [
            self::PropertyHost                => $Host,
            self::PropertyPort                => $Port,
            self::PropertyProtocol            => ($this->ReadPropertyInteger(self::PropertyProtocol) === self::ProtocolUdp) ? self::ProtocolUdp : self::ProtocolTcp,
            self::PropertyAccount             => $Account->Id,
            self::PropertyKey                 => $Account->Key,
            self::PropertyFormat              => ($this->ReadPropertyInteger(self::PropertyFormat) === self::FormatAdmCid) ? self::FormatAdmCid : self::FormatSiaDcs,
            self::PropertyReceiverNumber      => $Receiver,
            self::PropertyLinePrefix          => $Line,
            self::PropertyTimeout             => max(1, $this->ReadPropertyInteger(self::PropertyTimeout)),
            self::PropertyRetries             => max(0, $this->ReadPropertyInteger(self::PropertyRetries)),
            self::PropertySupervisionInterval => max(0, $this->ReadPropertyInteger(self::PropertySupervisionInterval))
        ];
    }
}
