<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/DC09Protocol.php';
require_once dirname(__DIR__) . '/libs/VdsProtocol.php';

eval('declare(strict_types=1);namespace VdS2465Sender {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/BufferHelper.php') . '}');
eval('declare(strict_types=1);namespace VdS2465Sender {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/DebugHelper.php') . '}');
eval('declare(strict_types=1);namespace VdS2465Sender {?>' . file_get_contents(dirname(__DIR__) . '/libs/helper/SemaphoreHelper.php') . '}');

use SIADC09\EventClassifier;
use SIADC09\EventCodes;
use SIADC09\ProtocolException;
use SIADC09\SenderTools;
use SIADC09\VdsCipher;
use SIADC09\VdsDevice;
use SIADC09\VdsMessage;
use SIADC09\VdsRecord;
use SIADC09\VdsRecordType;

/**
 * VdS 2465 Sender: sendet Meldungen nach VdS 2465 über TCP/IP an eine Empfangsstelle (bedarfsgesteuerte Verbindung).
 * Je Meldung wird eine eigene Verbindung aufgebaut, auf die Abfrage der Empfangsstelle geantwortet, auf die Quittung
 * gewartet und die Verbindung wieder geschlossen. Bleibt die Quittung aus, wird die Meldung wiederholt.
 * Auf Wunsch sendet die Instanz eine zyklische Testmeldung.
 * Keine zertifizierte Alarmübertragung nach EN 50136 und kein anerkanntes Übertragungsgerät.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.90
 *
 * @property array $Queue Warteschlange der Meldungen
 * @property int $Worker Zeitpunkt der letzten Aktivität der laufenden Übertragung, 0 = es läuft keine
 * @method bool SendDebug(string $Message, mixed $Data, int $Format)
 */
class VdS2465Sender extends IPSModuleStrict
{
    use \VdS2465Sender\BufferHelper;
    use \VdS2465Sender\DebugHelper;
    use \VdS2465Sender\Semaphore;

    /** Größte Anzahl wartender Meldungen */
    public const MaxQueue = 100;
    /** Pause in Sekunden nach der letzten erfolglosen Wiederholung */
    public const RetryPause = 60;
    /** Transportdienstkennung „TCP/IP“ (Satz 61H) */
    public const TransportServiceIp = 0x90;

    /** Eigenschaften */
    private const PropertyHost = 'Host';
    private const PropertyPort = 'Port';
    private const PropertyAccount = 'Account';
    private const PropertyKeyNumber = 'KeyNumber';
    private const PropertyKey = 'Key';
    private const PropertyTimeout = 'Timeout';
    private const PropertyRetries = 'Retries';
    private const PropertyTriggers = 'Triggers';
    private const PropertySupervisionInterval = 'SupervisionInterval';
    private const PropertyTestInterval = 'TestInterval';
    private const PropertyTestStart = 'TestStart';
    /** Spalten der Liste der Auslöser */
    private const ColumnVariable = 'VariableID';
    private const ColumnValue = 'Value';
    private const ColumnCode = 'Code';
    private const ColumnRestore = 'Restore';
    private const ColumnArea = 'Area';
    private const ColumnAddress = 'Address';
    private const ColumnText = 'Text';
    private const ColumnCondition = 'Condition';
    /** Aktion des Formulars: Im Dialog eines Auslösers wurde eine andere Variable gewählt */
    private const ActionTriggerVariable = 'TriggerVariable';
    /** Statusvariablen */
    private const VarTransmission = 'TRANSMISSION';
    private const VarQueue = 'QUEUE';
    private const VarLastAck = 'LAST_ACK';
    /** Timer */
    private const TimerTransmit = 'Transmit';
    private const TimerTest = 'Test';
    private const TimerSupervision = 'Supervision';
    /** Status */
    private const StatusInvalidConfig = IS_EBASE + 1;
    private const StatusInvalidTrigger = IS_EBASE + 2;
    /** Semaphore */
    private const LockQueue = 'Queue';
    /** Felder eines Eintrags der Warteschlange */
    private const EntryTest = 'Test';
    private const EntryAlive = 'Alive';
    private const EntryType = 'Type';
    private const EntryArea = 'Area';
    private const EntryAddress = 'Address';
    private const EntryText = 'Text';
    private const EntryTime = 'Time';
    /** Ergebnis einer Übertragung */
    private const ResultAck = 'Ack';
    private const ResultRejected = 'Rejected';
    private const ResultNone = '';
    /** Farben der Darstellungen */
    private const ColorGreen = 0x4CAF50;
    private const ColorRed = 0xF44336;
    /** Größter Abstand der zyklischen Testmeldung in Minuten (24 Stunden) */
    private const MaxTestInterval = 1440;
    /** Größte Länge des Textes einer Meldung in Bytes */
    private const MaxTextLength = 64;

    /**
     * Nur für Unit-Tests: ersetzt die Netzwerkverbindung.
     * Erhält das Gerät (mit der wartenden Meldung), Adresse und Port und führt den Dialog mit der Empfangsstelle.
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
        $this->RegisterPropertyString(self::PropertyAccount, '');
        $this->RegisterPropertyInteger(self::PropertyKeyNumber, 0);
        $this->RegisterPropertyString(self::PropertyKey, '');
        $this->RegisterPropertyInteger(self::PropertyTimeout, 20);
        $this->RegisterPropertyInteger(self::PropertyRetries, 3);
        $this->RegisterPropertyString(self::PropertyTriggers, '[]');
        $this->RegisterPropertyInteger(self::PropertySupervisionInterval, 0);
        $this->RegisterPropertyInteger(self::PropertyTestInterval, 0);
        $this->RegisterPropertyString(self::PropertyTestStart, '{"hour":0,"minute":0,"second":0}');
        $this->RegisterTimer(self::TimerTransmit, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . self::TimerTransmit . '", true);');
        $this->RegisterTimer(self::TimerTest, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . self::TimerTest . '", true);');
        $this->RegisterTimer(self::TimerSupervision, 0, 'IPS_RequestAction($_IPS["TARGET"], "' . self::TimerSupervision . '", true);');
        $this->Queue = [];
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
        $this->SetTimerInterval(self::TimerTest, 0);
        $this->SetTimerInterval(self::TimerSupervision, 0);
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        // Wartende Meldungen gehören zur alten Konfiguration und werden verworfen.
        $this->Queue = [];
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
        $this->SetSummary($Settings[self::PropertyHost] . ':' . $Settings[self::PropertyPort]);
        $Valid = true;
        $this->GetTriggers($Valid);
        $this->SetStatus($Valid ? IS_ACTIVE : self::StatusInvalidTrigger);
        $this->SetTimerInterval(self::TimerSupervision, $Settings[self::PropertySupervisionInterval] * 1000);
        if ($this->StartTestTimer() && (IPS_GetKernelRunlevel() == KR_READY)) {
            // Wie ein Übertragungsgerät: Nach dem Ändern der Einstellungen meldet sich der Sender mit einer Testmeldung.
            // Beim Start von Symcon folgt sie mit IPS_KERNELSTARTED (siehe MessageSink), vorher kann nicht gesendet werden.
            $this->EnqueueTest();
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
            if (($this->GetSettings() !== null) && $this->StartTestTimer()) {
                $this->EnqueueTest();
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
                // Der Dialog einer Zeile hängt von ihrer Variable ab.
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
            case self::ActionTriggerVariable:
                // Die Wertauswahl im Dialog eines Auslösers richtet sich nach der gewählten Variable.
                $this->UpdateFormField(self::ColumnValue, 'variableID', (int) $Value);
                return;
            case self::TimerTest:
                if (($this->GetSettings() !== null) && $this->StartTestTimer()) {
                    $this->EnqueueTest();
                }
                return;
            case self::TimerSupervision:
                // Solange eine Meldung wartet, zeigt schon sie der Empfangsstelle, dass der Sender arbeitet.
                if (($this->GetSettings() !== null) && (count($this->Queue) === 0)) {
                    $this->Enqueue([
                        self::EntryTest    => false,
                        self::EntryAlive   => true,
                        self::EntryType    => 0,
                        self::EntryArea    => 0,
                        self::EntryAddress => 0,
                        self::EntryText    => '',
                        self::EntryTime    => time()
                    ]);
                }
                return;
        }
        echo sprintf($this->Translate('Invalid Ident: %s'), $Ident) . PHP_EOL;
    }

    /**
     * Stellt eine Meldung in die Warteschlange. Gesendet wird im Hintergrund, eine Meldung nach der anderen.
     *
     * @param string $Code    Meldungsart als zwei Hex-Zeichen, z. B. `22` (Einbruch ausgelöst). Die Rückstellung
     *                        trägt zusätzlich das Bit 7, z. B. `A2` (Einbruch zurückgesetzt)
     * @param int    $Area    Bereich, 0 bis 15
     * @param int    $Address Adresse, z. B. Meldelinie oder Meldergruppe, 0 bis 255
     * @param string $Text    Freier Text zur Meldung, leer = ohne
     *
     * @return bool true, wenn die Meldung in der Warteschlange steht
     */
    public function SendEvent(string $Code, int $Area, int $Address, string $Text): bool
    {
        return $this->QueueEvent($Code, $Area, $Address, $Text, false);
    }

    /**
     * Sendet die Rückstellung einer Meldung. Entspricht SendEvent mit gesetztem Bit 7 der Meldungsart.
     *
     * @param string $Code    Meldungsart als zwei Hex-Zeichen, wie sie ausgelöst wurde, z. B. `22` (Einbruch)
     * @param int    $Area    Bereich, 0 bis 15
     * @param int    $Address Adresse, z. B. Meldelinie oder Meldergruppe, 0 bis 255
     * @param string $Text    Freier Text zur Meldung, leer = ohne
     *
     * @return bool true, wenn die Meldung in der Warteschlange steht
     */
    public function SendResetEvent(string $Code, int $Area, int $Address, string $Text): bool
    {
        return $this->QueueEvent($Code, $Area, $Address, $Text, true);
    }

    /**
     * Sendet eine Testmeldung (Satz 40H).
     *
     * @return bool true, wenn die Meldung in der Warteschlange steht
     */
    public function SendTestMessage(): bool
    {
        if ($this->GetSettings() === null) {
            echo $this->Translate('The instance is not configured correctly.') . PHP_EOL;
            return false;
        }
        $this->EnqueueTest();
        return true;
    }

    /**
     * Liefert die bekannten Meldungsarten mit ihrer Bedeutung in der Sprache des Systems.
     * Das Formular der Auslöser und die Aktion bauen daraus ihre Auswahl.
     *
     * @return array Liste mit `Code` (Meldungsart ohne Bit 7, zwei Hex-Zeichen) und `Text` je Eintrag, alphabetisch nach der
     *               übersetzten Bedeutung sortiert. Eine Liste, weil Symcon ein Array mit Schlüsseln nach Schlüssel umsortiert.
     */
    public function GetEventCodes(): array
    {
        $Codes = [];
        foreach (EventCodes::Vds as $Code => $Text) {
            $Codes[(string) $Code] = $this->Translate($Text);
        }
        foreach (EventClassifier::VdsCodes as $Code => $Entry) {
            $Codes[(string) $Code] = $this->Translate($Entry[1]);
        }
        return SenderTools::sortCodes($Codes);
    }

    /**
     * Prüft die Angaben einer Meldung und stellt sie in die Warteschlange.
     *
     * @param bool $Reset true setzt das Bit 7 der Meldungsart (Rückstellung)
     */
    private function QueueEvent(string $Code, int $Area, int $Address, string $Text, bool $Reset): bool
    {
        if ($this->GetSettings() === null) {
            echo $this->Translate('The instance is not configured correctly.') . PHP_EOL;
            return false;
        }
        $Code = trim($Code);
        $Error = self::CheckMessage($Code, $Area, $Address, $Text);
        if ($Error !== '') {
            echo $this->Translate($Error) . PHP_EOL;
            return false;
        }
        $this->Enqueue([
            self::EntryTest    => false,
            self::EntryType    => (int) hexdec($Code) | ($Reset ? VdsMessage::RestoreFlag : 0),
            self::EntryArea    => $Area,
            self::EntryAddress => $Address,
            self::EntryText    => trim($Text),
            self::EntryTime    => time()
        ]);
        return true;
    }

    //################# PRIVATE

    /**
     * Liefert den PHP-Code, der den Dialog einer Zeile der Auslöser baut (Parameter `form` der Liste).
     * Er läuft als eigenes Skript: `$id` ist die Instanz, `$Triggers` die Zeile.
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
                'caption' => $this->Translate('When the variable takes this value, the message type is sent as triggered. When it leaves the value, it is sent as restored, if selected.')
            ],
            [
                'type'  => 'RowLayout',
                'items' => [
                    ['type' => 'Select', 'name' => self::ColumnCode, 'caption' => $this->Translate('Message type'), 'width' => '400px', 'options' => []],
                    ['type' => 'CheckBox', 'name' => self::ColumnRestore, 'caption' => $this->Translate('Send restore')]
                ]
            ],
            [
                'type'  => 'RowLayout',
                'items' => [
                    ['type' => 'NumberSpinner', 'name' => self::ColumnArea, 'caption' => $this->Translate('Area'), 'minimum' => 0, 'maximum' => 15],
                    ['type' => 'NumberSpinner', 'name' => self::ColumnAddress, 'caption' => $this->Translate('Address'), 'minimum' => 0, 'maximum' => 255],
                    ['type' => 'ValidationTextBox', 'name' => self::ColumnText, 'caption' => $this->Translate('Text')]
                ]
            ],
            [
                'type'    => 'Label',
                'caption' => $this->Translate('Additional condition (optional): the message is only sent while the condition is fulfilled.')
            ],
            [
                'type'  => 'SelectCondition',
                'name'  => self::ColumnCondition,
                'multi' => true
            ]
        ];
        return implode("\n", [
            '$Form = ' . var_export($Elements, true) . ';',
            '$Options = [[\'caption\' => ' . var_export($this->Translate('Please select'), true) . ', \'value\' => \'\']];',
            'foreach (VDS_GetEventCodes($id) as $Entry) {',
            '    $Options[] = [\'caption\' => $Entry[\'Code\'] . \'H - \' . $Entry[\'Text\'], \'value\' => (string) $Entry[\'Code\']];',
            '}',
            '$Form[1][\'variableID\'] = (int) ($' . self::PropertyTriggers . '[\'' . self::ColumnVariable . '\'] ?? 1);',
            '$Form[3][\'items\'][0][\'options\'] = $Options;',
            'return $Form;'
        ]);
    }

    /**
     * Prüft die Angaben einer Meldung.
     *
     * @return string Fehlertext als Schlüssel der Übersetzung, leer wenn alles passt
     */
    private static function CheckMessage(string $Code, int $Area, int $Address, string $Text): string
    {
        $Error = '';
        if (!preg_match('/^[0-9A-Fa-f]{2}$/', $Code)) {
            $Error = 'A message type has two hexadecimal characters.';
        } elseif (($Area < 0) || ($Area > 15) || ($Address < 0) || ($Address > 255)) {
            $Error = 'VdS 2465 allows areas from 0 to 15 and addresses from 0 to 255.';
        } elseif (preg_match('/[\x00-\x1F]/', $Text)) {
            $Error = 'The text must not contain control characters.';
        } elseif (strlen(mb_convert_encoding(trim($Text), 'ISO-8859-1', 'UTF-8')) > self::MaxTextLength) {
            // Auf der Leitung ISO-8859-1.
            $Error = 'The text is longer than 64 characters.';
        }
        return $Error;
    }

    /**
     * Stellt eine Testmeldung in die Warteschlange.
     */
    private function EnqueueTest(): void
    {
        $this->Enqueue([
            self::EntryTest    => true,
            self::EntryType    => 0,
            self::EntryArea    => 0,
            self::EntryAddress => 0,
            self::EntryText    => '',
            self::EntryTime    => time()
        ]);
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
        $StartSeconds = SenderTools::startSeconds($this->ReadPropertyString(self::PropertyTestStart));
        $this->SetTimerInterval(self::TimerTest, SenderTools::nextTestDelay($Interval * 60, $StartSeconds, time()) * 1000);
        return true;
    }

    /**
     * Stellt eine Meldung in die Warteschlange und stößt die Übertragung im Hintergrund an.
     */
    private function Enqueue(array $Entry): void
    {
        $Locked = $this->lock(self::LockQueue);
        $Queue = $this->Queue;
        $Dropped = 0;
        while (count($Queue) >= self::MaxQueue) {
            array_shift($Queue);
            $Dropped++;
        }
        $Queue[] = $Entry;
        $this->Queue = $Queue;
        if ($Locked) {
            $this->unlock(self::LockQueue);
        }
        if ($Dropped > 0) {
            $this->LogMessage($this->Translate('The queue is full, the oldest message was discarded.'), KL_WARNING);
        }
        $this->SendDebug('Queued', self::Describe($Entry), 0);
        $this->SetValue(self::VarQueue, count($Queue));
        // Entkoppelt: Der Aufrufer (Skript, Variablenänderung) wartet nicht auf die Empfangsstelle.
        IPS_RunScriptText('IPS_RequestAction(' . $this->InstanceID . ', "' . self::TimerTransmit . '", true);');
    }

    /**
     * Kurzbeschreibung einer Meldung für Debug und Log.
     */
    private static function Describe(array $Entry): string
    {
        if ($Entry[self::EntryTest]) {
            return 'Test message';
        }
        if ($Entry[self::EntryAlive] ?? false) {
            return 'Supervision message';
        }
        return trim(sprintf('%02XH area %d address %d %s', $Entry[self::EntryType], $Entry[self::EntryArea], $Entry[self::EntryAddress], $Entry[self::EntryText]));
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
        while (($Entry = $this->NextEntry()) !== null) {
            $Attempts++;
            switch ($this->Exchange($Entry, $Settings)) {
                case self::ResultAck:
                    $this->RemoveFirst();
                    $this->SetValue(self::VarTransmission, true);
                    $this->SetValue(self::VarLastAck, time());
                    $Attempts = 0;
                    continue 2;
                case self::ResultRejected:
                    // Die Empfangsstelle kann mit der Meldung nichts anfangen, eine Wiederholung ändert daran nichts.
                    $this->RemoveFirst();
                    $this->LogMessage(sprintf($this->Translate('The receiver rejected the message: %s'), self::Describe($Entry)), KL_ERROR);
                    $Attempts = 0;
                    continue 2;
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
     * Überträgt eine Meldung über eine eigene Verbindung: Die Empfangsstelle beginnt, die Meldung geht als Antwort
     * auf ihre Abfrage raus, danach wird auf die Quittung gewartet.
     *
     * @return string ResultAck, ResultRejected oder ResultNone ohne Quittung
     */
    private function Exchange(array $Entry, array $Settings): string
    {
        $Host = $Settings[self::PropertyHost];
        $Port = $Settings[self::PropertyPort];
        $Device = new VdsDevice($Settings[self::PropertyAccount], $Settings[self::PropertyKeyNumber], $Settings[self::PropertyKey]);
        $Sent = null;
        $Alive = $Entry[self::EntryAlive] ?? false;
        try {
            if ($Entry[self::EntryTest]) {
                $Records = [VdsRecord::testMessage()];
            } elseif ($Alive) {
                // Lebenszeichen: ein Telegramm ohne Meldung, nur mit Uhrzeit, Identnummer und dem Satz FFH.
                $Records = [];
            } else {
                $Sent = VdsRecord::message(new VdsMessage($Entry[self::EntryType], $Entry[self::EntryAddress], $Entry[self::EntryArea]));
                $Records = [$Sent];
                if ($Entry[self::EntryText] !== '') {
                    $Records[] = VdsRecord::text($Entry[self::EntryText]);
                }
            }
            $Records[] = VdsRecord::dateTime($Entry[self::EntryTime]);
            $Records[] = VdsRecord::identNumber($Settings[self::PropertyAccount]);
            $Records[] = VdsRecord::transportService(self::TransportServiceIp);
            // Bedarfsgesteuerte Verbindung: Mit der Meldung mitteilen, dass die Verbindung danach nicht mehr gebraucht wird.
            $Records[] = VdsRecord::disconnect();
            $Device->queue($Records);
        } catch (ProtocolException $Exception) {
            $this->SendDebug('Invalid message', $Exception->getMessage(), 0);
            return self::ResultRejected;
        }
        $this->SendDebug('Send', self::Describe($Entry), 0);
        if (self::$Transport !== null) {
            (self::$Transport)($Device, $Host, $Port);
            return $this->Evaluate($Device, $Sent, $Alive);
        }
        $Deadline = microtime(true) + $Settings[self::PropertyTimeout];
        $Address = 'tcp://' . (str_contains($Host, ':') ? '[' . $Host . ']' : $Host) . ':' . $Port;
        $ErrorCode = 0;
        $ErrorText = '';
        $Socket = @stream_socket_client($Address, $ErrorCode, $ErrorText, (float) $Settings[self::PropertyTimeout]);
        if ($Socket === false) {
            $this->SendDebug('Connect failed', $ErrorText, 0);
            return self::ResultNone;
        }
        try {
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
                    // Verbindung von der Empfangsstelle geschlossen
                    $this->SendDebug('Closed by receiver', $Address, 0);
                    break;
                }
                $Answer = $Device->receive($Chunk);
                if (($Answer !== '') && (@fwrite($Socket, $Answer) === false)) {
                    $this->SendDebug('Send failed', $Address, 0);
                    break;
                }
                $Result = $this->Evaluate($Device, $Sent, $Alive);
                if ($Result !== self::ResultNone) {
                    return $Result;
                }
            }
        } finally {
            fclose($Socket);
        }
        $this->SendDebug('No acknowledgement', $Address . ', polls: ' . $Device->Polls . ', errors: ' . $Device->Errors, 0);
        return self::ResultNone;
    }

    /**
     * Wertet aus, was die Empfangsstelle bisher gesendet hat.
     *
     * @param null|VdsRecord $Sent  gesendeter Meldungssatz, null bei Testmeldung und Lebenszeichen
     * @param bool           $Alive Lebenszeichen: Als Quittung gilt der Satz FFH der Empfangsstelle
     */
    private function Evaluate(VdsDevice $Device, ?VdsRecord $Sent, bool $Alive = false): string
    {
        if ($Alive) {
            return (count($Device->received(VdsRecordType::Disconnect)) > 0) ? self::ResultAck : self::ResultNone;
        }
        if ($Sent === null) {
            return (count($Device->received(VdsRecordType::TestAcknowledge)) > 0) ? self::ResultAck : self::ResultNone;
        }
        foreach ($Device->received(VdsRecordType::Acknowledge) as $Record) {
            // Die Quittung spiegelt den Inhalt des Meldungssatzes.
            if ($Record->Data === $Sent->Data) {
                return self::ResultAck;
            }
        }
        foreach ($Device->received(VdsRecordType::Error) as $Record) {
            $this->SendDebug('Error record', bin2hex($Record->Data), 0);
            return self::ResultRejected;
        }
        return self::ResultNone;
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
     * Nimmt die Variable den Vergleichswert an, geht die Meldungsart als ausgelöst raus (wenn die zusätzliche Bedingung
     * erfüllt ist), verlässt sie ihn, als zurückgesetzt (wenn in der Zeile gewählt).
     */
    private function HandleTrigger(int $VariableID, mixed $Value, mixed $OldValue): void
    {
        if (($this->GetSettings() === null) || !IPS_VariableExists($VariableID)) {
            return;
        }
        $VariableType = IPS_GetVariable($VariableID)['VariableType'];
        foreach ($this->GetTriggers() as $Trigger) {
            if ($Trigger[self::ColumnVariable] !== $VariableID) {
                continue;
            }
            $Active = SenderTools::matches($Value, $Trigger[self::ColumnValue], $VariableType);
            if ($Active === SenderTools::matches($OldValue, $Trigger[self::ColumnValue], $VariableType)) {
                // Die Variable hat den Vergleichswert weder angenommen noch verlassen.
                continue;
            }
            if (!$Active && !$Trigger[self::ColumnRestore]) {
                continue;
            }
            if ($Active && ($Trigger[self::ColumnCondition] !== '') && !IPS_IsConditionPassing($Trigger[self::ColumnCondition])) {
                $this->SendDebug('Trigger skipped', 'Condition not fulfilled: ' . $VariableID . ' ' . $Trigger[self::ColumnCode], 0);
                continue;
            }
            $this->Enqueue([
                self::EntryTest    => false,
                self::EntryType    => (int) hexdec($Trigger[self::ColumnCode]) | ($Active ? 0 : VdsMessage::RestoreFlag),
                self::EntryArea    => $Trigger[self::ColumnArea],
                self::EntryAddress => $Trigger[self::ColumnAddress],
                self::EntryText    => $Trigger[self::ColumnText],
                self::EntryTime    => time()
            ]);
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
        foreach ($this->GetTriggers() as $Trigger) {
            $Variables[$Trigger[self::ColumnVariable]] = true;
            $References[$Trigger[self::ColumnVariable]] = true;
            foreach (SenderTools::conditionVariables($Trigger[self::ColumnCondition]) as $ConditionVariableID) {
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
     * @param bool $Valid false, wenn eine Zeile keinen Vergleichswert, eine ungültige Meldungsart oder ungültige Angaben hat (Ausgabe)
     */
    private function GetTriggers(?bool &$Valid = null): array
    {
        $Valid = true;
        $Rows = json_decode($this->ReadPropertyString(self::PropertyTriggers), true);
        if (!is_array($Rows)) {
            $Valid = false;
            return [];
        }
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
            if (($Target === null) || is_array($Target)) {
                $Valid = false;
                continue;
            }
            $Trigger = [
                self::ColumnVariable  => $VariableID,
                self::ColumnValue     => $Target,
                self::ColumnCode      => strtoupper(trim((string) ($Row[self::ColumnCode] ?? ''))),
                self::ColumnRestore   => (bool) ($Row[self::ColumnRestore] ?? true),
                self::ColumnArea      => (int) ($Row[self::ColumnArea] ?? 0),
                self::ColumnAddress   => (int) ($Row[self::ColumnAddress] ?? 0),
                self::ColumnText      => trim((string) ($Row[self::ColumnText] ?? '')),
                self::ColumnCondition => SenderTools::normalizeCondition($Row[self::ColumnCondition] ?? '')
            ];
            // In der Zeile steht die Meldungsart ohne Bit 7 (00 bis 7F), die Rückstellung setzt das Bit selbst.
            $Ok = (preg_match('/^[0-7][0-9A-F]$/', $Trigger[self::ColumnCode]) === 1);
            $Ok = $Ok && (self::CheckMessage($Trigger[self::ColumnCode], $Trigger[self::ColumnArea], $Trigger[self::ColumnAddress], $Trigger[self::ColumnText]) === '');
            if (!$Ok) {
                $Valid = false;
                continue;
            }
            $Triggers[] = $Trigger;
        }
        return $Triggers;
    }

    /**
     * Gibt an, ob Adresse oder Identnummer noch fehlen (Instanz ist dann inaktiv, nicht fehlerhaft).
     */
    private function IsUnconfigured(): bool
    {
        return (trim($this->ReadPropertyString(self::PropertyHost)) === '') || (trim($this->ReadPropertyString(self::PropertyAccount)) === '');
    }

    /**
     * Liefert die geprüften Einstellungen oder null, wenn Adresse, Port, Identnummer, Schlüsselnummer oder Schlüssel
     * fehlen oder ungültig sind. Der Schlüssel liegt darin als Bytes vor und wird nie ausgegeben.
     */
    private function GetSettings(): ?array
    {
        $Host = trim($this->ReadPropertyString(self::PropertyHost));
        $Port = $this->ReadPropertyInteger(self::PropertyPort);
        if (($Host === '') || preg_match('/[\s\/\[\]]/', $Host) || ($Port < 1) || ($Port > 65535)) {
            return null;
        }
        $IdentNumber = trim($this->ReadPropertyString(self::PropertyAccount));
        if (($IdentNumber === '') || !ctype_digit($IdentNumber) || (strlen($IdentNumber) > VdsRecord::MaxIdentDigits)) {
            return null;
        }
        $KeyNumber = $this->ReadPropertyInteger(self::PropertyKeyNumber);
        $KeyHex = trim($this->ReadPropertyString(self::PropertyKey));
        $Key = '';
        if (($KeyNumber < 0) || ($KeyNumber > 65535)) {
            return null;
        }
        if ($KeyNumber > 0) {
            // Verschlüsselt: Zur Schlüsselnummer gehört ein Schlüssel mit 32 Hex-Zeichen (AES-128).
            $Key = (preg_match('/^[0-9A-Fa-f]+$/', $KeyHex) && (strlen($KeyHex) % 2 === 0)) ? (string) hex2bin($KeyHex) : '';
            if (!VdsCipher::isValidLegacyKey($Key)) {
                return null;
            }
        } elseif ($KeyHex !== '') {
            // Ein Schlüssel ohne Schlüsselnummer würde unbemerkt unverschlüsselt senden.
            return null;
        }
        return [
            self::PropertyHost                => $Host,
            self::PropertyPort                => $Port,
            self::PropertyAccount             => $IdentNumber,
            self::PropertyKeyNumber           => $KeyNumber,
            self::PropertyKey                 => $Key,
            self::PropertyTimeout             => max(1, $this->ReadPropertyInteger(self::PropertyTimeout)),
            self::PropertyRetries             => max(0, $this->ReadPropertyInteger(self::PropertyRetries)),
            self::PropertySupervisionInterval => max(0, $this->ReadPropertyInteger(self::PropertySupervisionInterval))
        ];
    }
}
