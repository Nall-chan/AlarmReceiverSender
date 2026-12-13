<?php

declare(strict_types=1);

/**
 * Zuordnung der Ereigniscodes (SIA-DCS und Contact ID) zu den Zuständen einer Alarmzentrale.
 * Enthält nur die Codes, die einen Zustand ändern. Texte zu allen anderen Codes stehen in EventCodes.
 *
 * @author        Michael Tröger <nall4chan@gmail.com>
 * @copyright     2026 Michael Tröger
 * @license       Custom Non-Commercial Share-Alike License (see LICENSE)
 *
 * @version       0.01
 */

namespace SIADC09;

/**
 * Wirkung eines Ereignisses auf den Zustand.
 */
class Category
{
    /** Scharf, intern scharf oder unscharf */
    public const Arm = 'Arm';
    public const Alarm = 'Alarm';
    /** Alarme abgebrochen */
    public const Cancel = 'Cancel';
    public const Tamper = 'Tamper';
    public const Trouble = 'Trouble';
    public const AcLoss = 'AcLoss';
    public const LowBattery = 'LowBattery';
    /** Testmeldung, ohne Wirkung auf den Zustand */
    public const Test = 'Test';
}

/**
 * Zustand eines Bereichs.
 */
class ArmState
{
    public const Unknown = 0;
    public const Disarmed = 1;
    public const Armed = 2;
    /** Intern scharf (nur Außenhaut) */
    public const Partial = 3;

    public const Names = [
        self::Unknown  => 'Unknown',
        self::Disarmed => 'Disarmed',
        self::Armed    => 'Armed',
        self::Partial  => 'Partially armed'
    ];
}

/**
 * Art eines Alarms und Art einer Zone.
 */
class AlarmType
{
    /** Kein Alarm bzw. Art aus dem Code nicht erkennbar */
    public const None = 0;
    public const Burglary = 1;
    public const Fire = 2;
    public const Water = 3;
    public const HoldUp = 4;
    public const Tamper = 5;
    public const Technical = 6;

    public const Names = [
        self::None      => 'None',
        self::Burglary  => 'Burglary',
        self::Fire      => 'Fire',
        self::Water     => 'Water',
        self::HoldUp    => 'Hold-up',
        self::Tamper    => 'Tamper',
        self::Technical => 'Technical'
    ];
}

/**
 * Ergebnis der Zuordnung eines Ereignisses.
 */
class Classification
{
    /** Wirkung, siehe Category */
    public string $Category = '';

    /** Rückstellung des Ereignisses */
    public bool $Restore = false;

    /** Neuer Zustand des Bereichs bei Category::Arm, siehe ArmState */
    public int $ArmState = ArmState::Unknown;

    /** Art des Alarms bei Category::Alarm und Category::Cancel, siehe AlarmType (None = nicht erkennbar bzw. alle) */
    public int $AlarmType = AlarmType::None;

    /** Kurzer englischer Text zum Ereignis (Schlüssel für die Übersetzung); leer, wenn der Text in EventCodes steht */
    public string $Text = '';

    public function __construct(string $Category, string $Text, bool $Restore = false, int $Parameter = 0)
    {
        $this->Category = $Category;
        $this->Text = $Text;
        $this->Restore = $Restore;
        if ($Category === Category::Arm) {
            $this->ArmState = $Parameter;
        } else {
            $this->AlarmType = $Parameter;
        }
    }
}

/**
 * Ordnet Ereignisse den Zuständen zu.
 */
class EventClassifier
{
    /**
     * SIA-DCS: Code => [Wirkung, Text, Rückstellung, Zustand des Bereichs bzw. Art des Alarms]
     */
    public const SiaCodes = [
        // Scharf und unscharf
        'CL' => [Category::Arm, 'Armed', false, ArmState::Armed],
        'CA' => [Category::Arm, 'Armed automatically', false, ArmState::Armed],
        'CF' => [Category::Arm, 'Armed (forced)', false, ArmState::Armed],
        'CG' => [Category::Arm, 'Area armed', false, ArmState::Armed],
        'CP' => [Category::Arm, 'Armed automatically', false, ArmState::Armed],
        'CQ' => [Category::Arm, 'Armed remotely', false, ArmState::Armed],
        'CS' => [Category::Arm, 'Armed by key switch', false, ArmState::Armed],
        'NL' => [Category::Arm, 'Partially armed', false, ArmState::Partial],
        'NF' => [Category::Arm, 'Partially armed (forced)', false, ArmState::Partial],
        'NM' => [Category::Arm, 'Partially armed', false, ArmState::Partial],
        'OP' => [Category::Arm, 'Disarmed', false, ArmState::Disarmed],
        'OA' => [Category::Arm, 'Disarmed automatically', false, ArmState::Disarmed],
        'OG' => [Category::Arm, 'Area disarmed', false, ArmState::Disarmed],
        'OQ' => [Category::Arm, 'Disarmed remotely', false, ArmState::Disarmed],
        'OR' => [Category::Arm, 'Disarmed after alarm', false, ArmState::Disarmed],
        'OS' => [Category::Arm, 'Disarmed by key switch', false, ArmState::Disarmed],
        // Alarme
        'BA' => [Category::Alarm, 'Burglary alarm', false, AlarmType::Burglary],
        'BV' => [Category::Alarm, 'Burglary alarm (verified)', false, AlarmType::Burglary],
        'BR' => [Category::Alarm, 'Burglary alarm restored', true, AlarmType::Burglary],
        'BH' => [Category::Alarm, 'Burglary alarm restored', true, AlarmType::Burglary],
        'FA' => [Category::Alarm, 'Fire alarm', false, AlarmType::Fire],
        'FR' => [Category::Alarm, 'Fire alarm restored', true, AlarmType::Fire],
        'FH' => [Category::Alarm, 'Fire alarm restored', true, AlarmType::Fire],
        'KA' => [Category::Alarm, 'Heat alarm', false, AlarmType::Fire],
        'KR' => [Category::Alarm, 'Heat alarm restored', true, AlarmType::Fire],
        'KH' => [Category::Alarm, 'Heat alarm restored', true, AlarmType::Fire],
        'WA' => [Category::Alarm, 'Water alarm', false, AlarmType::Water],
        'WR' => [Category::Alarm, 'Water alarm restored', true, AlarmType::Water],
        'WH' => [Category::Alarm, 'Water alarm restored', true, AlarmType::Water],
        'PA' => [Category::Alarm, 'Panic alarm', false, AlarmType::HoldUp],
        'PR' => [Category::Alarm, 'Panic alarm restored', true, AlarmType::HoldUp],
        'PH' => [Category::Alarm, 'Panic alarm restored', true, AlarmType::HoldUp],
        'HA' => [Category::Alarm, 'Hold-up alarm', false, AlarmType::HoldUp],
        'HR' => [Category::Alarm, 'Hold-up alarm restored', true, AlarmType::HoldUp],
        'HH' => [Category::Alarm, 'Hold-up alarm restored', true, AlarmType::HoldUp],
        'GA' => [Category::Alarm, 'Gas alarm', false, AlarmType::Technical],
        'GR' => [Category::Alarm, 'Gas alarm restored', true, AlarmType::Technical],
        'GH' => [Category::Alarm, 'Gas alarm restored', true, AlarmType::Technical],
        'MA' => [Category::Alarm, 'Medical alarm', false, AlarmType::Technical],
        'MR' => [Category::Alarm, 'Medical alarm restored', true, AlarmType::Technical],
        'MH' => [Category::Alarm, 'Medical alarm restored', true, AlarmType::Technical],
        'QA' => [Category::Alarm, 'Emergency alarm', false, AlarmType::Technical],
        'QR' => [Category::Alarm, 'Emergency alarm restored', true, AlarmType::Technical],
        'QH' => [Category::Alarm, 'Emergency alarm restored', true, AlarmType::Technical],
        'ZA' => [Category::Alarm, 'Freeze alarm', false, AlarmType::Technical],
        'ZR' => [Category::Alarm, 'Freeze alarm restored', true, AlarmType::Technical],
        'ZH' => [Category::Alarm, 'Freeze alarm restored', true, AlarmType::Technical],
        'UA' => [Category::Alarm, 'Alarm', false, AlarmType::None],
        'UR' => [Category::Alarm, 'Alarm restored', true, AlarmType::None],
        'UH' => [Category::Alarm, 'Alarm restored', true, AlarmType::None],
        'BM' => [Category::Alarm, 'Burglary alarm', false, AlarmType::Burglary],
        'EA' => [Category::Alarm, 'Exit alarm', false, AlarmType::Burglary],
        'FM' => [Category::Alarm, 'Fire alarm', false, AlarmType::Fire],
        'SA' => [Category::Alarm, 'Sprinkler alarm', false, AlarmType::Fire],
        'SR' => [Category::Alarm, 'Sprinkler alarm restored', true, AlarmType::Fire],
        'SH' => [Category::Alarm, 'Sprinkler alarm restored', true, AlarmType::Fire],
        'BC' => [Category::Cancel, 'Burglary alarm cancelled', false, AlarmType::Burglary],
        'FC' => [Category::Cancel, 'Fire alarm cancelled', false, AlarmType::Fire],
        'OC' => [Category::Cancel, 'Alarm cancelled', false, AlarmType::None],
        // Sabotage
        'TA' => [Category::Tamper, 'Tamper', false],
        'TR' => [Category::Tamper, 'Tamper restored', true],
        'TH' => [Category::Tamper, 'Tamper restored', true],
        'ES' => [Category::Tamper, 'Tamper of expansion device', false],
        'EJ' => [Category::Tamper, 'Tamper of expansion device restored', true],
        'XS' => [Category::Tamper, 'Tamper of radio receiver', false],
        'XJ' => [Category::Tamper, 'Tamper of radio receiver restored', true],
        // Störungen
        'BT' => [Category::Trouble, 'Burglary trouble', false],
        'BJ' => [Category::Trouble, 'Burglary trouble restored', true],
        'FT' => [Category::Trouble, 'Fire trouble', false],
        'FJ' => [Category::Trouble, 'Fire trouble restored', true],
        'UT' => [Category::Trouble, 'Trouble', false],
        'UJ' => [Category::Trouble, 'Trouble restored', true],
        'ET' => [Category::Trouble, 'Trouble of expansion device', false],
        'ER' => [Category::Trouble, 'Trouble of expansion device restored', true],
        'IA' => [Category::Trouble, 'Equipment failure', false],
        'IR' => [Category::Trouble, 'Equipment failure restored', true],
        'LT' => [Category::Trouble, 'Phone line trouble', false],
        'LR' => [Category::Trouble, 'Phone line restored', true],
        'NT' => [Category::Trouble, 'Network failure', false],
        'NR' => [Category::Trouble, 'Network restored', true],
        'YC' => [Category::Trouble, 'Communication failure', false],
        'YK' => [Category::Trouble, 'Communication restored', true],
        'YP' => [Category::Trouble, 'Power supply trouble', false],
        'YQ' => [Category::Trouble, 'Power supply restored', true],
        'YS' => [Category::Trouble, 'Communication trouble', false],
        'GT' => [Category::Trouble, 'Gas trouble', false],
        'GJ' => [Category::Trouble, 'Gas trouble restored', true],
        'HT' => [Category::Trouble, 'Hold-up trouble', false],
        'HJ' => [Category::Trouble, 'Hold-up trouble restored', true],
        'KT' => [Category::Trouble, 'Heat trouble', false],
        'KJ' => [Category::Trouble, 'Heat trouble restored', true],
        'MT' => [Category::Trouble, 'Medical trouble', false],
        'MJ' => [Category::Trouble, 'Medical trouble restored', true],
        'PT' => [Category::Trouble, 'Panic trouble', false],
        'PJ' => [Category::Trouble, 'Panic trouble restored', true],
        'QT' => [Category::Trouble, 'Emergency trouble', false],
        'QJ' => [Category::Trouble, 'Emergency trouble restored', true],
        'ST' => [Category::Trouble, 'Sprinkler trouble', false],
        'SJ' => [Category::Trouble, 'Sprinkler trouble restored', true],
        'WT' => [Category::Trouble, 'Water trouble', false],
        'WJ' => [Category::Trouble, 'Water trouble restored', true],
        'ZT' => [Category::Trouble, 'Freeze trouble', false],
        'ZJ' => [Category::Trouble, 'Freeze trouble restored', true],
        'TT' => [Category::Trouble, 'Tamper trouble', false],
        'TJ' => [Category::Trouble, 'Tamper trouble restored', true],
        'FW' => [Category::Trouble, 'Fire supervisory trouble', false],
        'FQ' => [Category::Trouble, 'Fire supervisory trouble restored', true],
        'BD' => [Category::Trouble, 'Swinger trouble', false],
        'BE' => [Category::Trouble, 'Swinger trouble restored', true],
        'XQ' => [Category::Trouble, 'Radio interference', false],
        'XH' => [Category::Trouble, 'Radio interference restored', true],
        'YA' => [Category::Trouble, 'Siren fault', false],
        'YH' => [Category::Trouble, 'Siren restored', true],
        'YI' => [Category::Trouble, 'Overcurrent', false],
        'YJ' => [Category::Trouble, 'Overcurrent restored', true],
        'EM' => [Category::Trouble, 'Expansion device missing', false],
        'EN' => [Category::Trouble, 'Expansion device found again', true],
        'YD' => [Category::Trouble, 'Receiver line card trouble', false],
        'YE' => [Category::Trouble, 'Receiver line card restored', true],
        'VT' => [Category::Trouble, 'Printer trouble', false],
        'VR' => [Category::Trouble, 'Printer restored', true],
        'OU' => [Category::Trouble, 'Output trouble', false],
        'OV' => [Category::Trouble, 'Output restored', true],
        'PF' => [Category::Trouble, 'Malfunction', false],
        'PO' => [Category::Trouble, 'Malfunction restored', true],
        'SM' => [Category::Trouble, 'Malfunction', false],
        'XC' => [Category::Trouble, 'Malfunction restored', true],
        'YX' => [Category::Trouble, 'Service required', false],
        'YZ' => [Category::Trouble, 'Service completed', true],
        // Netz und Akku
        'AT' => [Category::AcLoss, 'Mains failure', false],
        'AR' => [Category::AcLoss, 'Mains restored', true],
        'YT' => [Category::LowBattery, 'Battery low', false],
        'YM' => [Category::LowBattery, 'Battery missing', false],
        'YR' => [Category::LowBattery, 'Battery restored', true],
        'XT' => [Category::LowBattery, 'Transmitter battery low', false],
        'XR' => [Category::LowBattery, 'Transmitter battery restored', true],
        // Test
        'RP' => [Category::Test, 'Automatic test', false],
        'RX' => [Category::Test, 'Manual test', false],
        'TX' => [Category::Test, 'Test report', false]
    ];

    /**
     * Contact ID: Ereigniscode => [Wirkung, Text neu, Text Rückstellung, Art des Alarms]
     * Bei Category::Arm bedeutet „neu“ unscharf und „Rückstellung“ scharf.
     * Leere Texte: Der Text steht in EventCodes::Cid.
     * Codes und Bedeutung abgeglichen mit der Liste „Contact ID as of 10/1/2012“ (Honeywell/Ademco).
     */
    public const CidCodes = [
        '100' => [Category::Alarm, 'Medical alarm', 'Medical alarm restored', AlarmType::Technical],
        '110' => [Category::Alarm, 'Fire alarm', 'Fire alarm restored', AlarmType::Fire],
        '111' => [Category::Alarm, 'Fire alarm', 'Fire alarm restored', AlarmType::Fire],
        '114' => [Category::Alarm, 'Heat alarm', 'Heat alarm restored', AlarmType::Fire],
        '120' => [Category::Alarm, 'Panic alarm', 'Panic alarm restored', AlarmType::HoldUp],
        '121' => [Category::Alarm, 'Duress alarm', 'Duress alarm restored', AlarmType::HoldUp],
        '122' => [Category::Alarm, 'Panic alarm', 'Panic alarm restored', AlarmType::HoldUp],
        '123' => [Category::Alarm, 'Panic alarm', 'Panic alarm restored', AlarmType::HoldUp],
        '130' => [Category::Alarm, 'Burglary alarm', 'Burglary alarm restored', AlarmType::Burglary],
        '131' => [Category::Alarm, 'Burglary alarm', 'Burglary alarm restored', AlarmType::Burglary],
        '132' => [Category::Alarm, 'Burglary alarm', 'Burglary alarm restored', AlarmType::Burglary],
        '133' => [Category::Alarm, 'Burglary alarm', 'Burglary alarm restored', AlarmType::Burglary],
        '134' => [Category::Alarm, 'Burglary alarm', 'Burglary alarm restored', AlarmType::Burglary],
        '135' => [Category::Alarm, 'Burglary alarm', 'Burglary alarm restored', AlarmType::Burglary],
        '136' => [Category::Alarm, 'Burglary alarm', 'Burglary alarm restored', AlarmType::Burglary],
        '139' => [Category::Alarm, 'Burglary alarm (verified)', 'Burglary alarm restored', AlarmType::Burglary],
        '137' => [Category::Tamper, 'Tamper', 'Tamper restored'],
        '144' => [Category::Tamper, 'Tamper', 'Tamper restored'],
        '145' => [Category::Tamper, 'Tamper of expansion device', 'Tamper of expansion device restored'],
        '383' => [Category::Tamper, 'Tamper', 'Tamper restored'],
        '140' => [Category::Alarm, 'Alarm', 'Alarm restored', AlarmType::None],
        '150' => [Category::Alarm, 'Alarm', 'Alarm restored', AlarmType::Technical],
        '151' => [Category::Alarm, 'Gas alarm', 'Gas alarm restored', AlarmType::Technical],
        '154' => [Category::Alarm, 'Water alarm', 'Water alarm restored', AlarmType::Water],
        '159' => [Category::Alarm, 'Low temperature alarm', 'Low temperature alarm restored', AlarmType::Technical],
        '162' => [Category::Alarm, 'Carbon monoxide alarm', 'Carbon monoxide alarm restored', AlarmType::Technical],
        '300' => [Category::Trouble, 'Trouble', 'Trouble restored'],
        '301' => [Category::AcLoss, 'Mains failure', 'Mains restored'],
        '302' => [Category::LowBattery, 'Battery low', 'Battery restored'],
        '309' => [Category::LowBattery, 'Battery low', 'Battery restored'],
        '311' => [Category::LowBattery, 'Battery missing', 'Battery restored'],
        '330' => [Category::Trouble, 'Trouble of expansion device', 'Trouble of expansion device restored'],
        '333' => [Category::Trouble, 'Trouble of expansion device', 'Trouble of expansion device restored'],
        '337' => [Category::Trouble, 'Power supply trouble', 'Power supply restored'],
        '350' => [Category::Trouble, 'Communication failure', 'Communication restored'],
        '351' => [Category::Trouble, 'Phone line trouble', 'Phone line restored'],
        '354' => [Category::Trouble, 'Communication failure', 'Communication restored'],
        '373' => [Category::Trouble, 'Fire trouble', 'Fire trouble restored'],
        '380' => [Category::Trouble, 'Trouble', 'Trouble restored'],
        '381' => [Category::Trouble, 'Trouble', 'Trouble restored'],
        '384' => [Category::LowBattery, 'Transmitter battery low', 'Transmitter battery restored'],
        '101' => [Category::Alarm, '', '', AlarmType::Technical],
        '112' => [Category::Alarm, '', '', AlarmType::Fire],
        '113' => [Category::Alarm, '', '', AlarmType::Fire],
        '115' => [Category::Alarm, '', '', AlarmType::Fire],
        '116' => [Category::Alarm, '', '', AlarmType::Fire],
        '117' => [Category::Alarm, '', '', AlarmType::Fire],
        '124' => [Category::Alarm, '', '', AlarmType::HoldUp],
        '125' => [Category::Alarm, '', '', AlarmType::HoldUp],
        '146' => [Category::Alarm, '', '', AlarmType::Burglary],
        '152' => [Category::Alarm, '', '', AlarmType::Technical],
        '153' => [Category::Alarm, '', '', AlarmType::Technical],
        '155' => [Category::Alarm, '', '', AlarmType::Technical],
        '157' => [Category::Alarm, '', '', AlarmType::Technical],
        '158' => [Category::Alarm, '', '', AlarmType::Technical],
        '161' => [Category::Alarm, '', '', AlarmType::Technical],
        '163' => [Category::Alarm, '', '', AlarmType::Technical],
        '168' => [Category::Alarm, '', '', AlarmType::Technical],
        '169' => [Category::Alarm, '', '', AlarmType::Technical],
        '374' => [Category::Alarm, '', '', AlarmType::Burglary],
        '316' => [Category::Tamper, 'Tamper', 'Tamper restored'],
        '341' => [Category::Tamper, 'Tamper of expansion device', 'Tamper of expansion device restored'],
        '375' => [Category::Trouble, 'Panic trouble', 'Panic trouble restored'],
        '376' => [Category::Trouble, 'Hold-up trouble', 'Hold-up trouble restored'],
        '377' => [Category::Trouble, 'Swinger trouble', 'Swinger trouble restored'],
        '338' => [Category::LowBattery, '', ''],
        '342' => [Category::AcLoss, '', ''],
        '141' => [Category::Trouble, '', ''],
        '142' => [Category::Trouble, '', ''],
        '143' => [Category::Trouble, '', ''],
        '147' => [Category::Trouble, '', ''],
        '156' => [Category::Trouble, '', ''],
        '303' => [Category::Trouble, '', ''],
        '304' => [Category::Trouble, '', ''],
        '307' => [Category::Trouble, '', ''],
        '310' => [Category::Trouble, '', ''],
        '312' => [Category::Trouble, '', ''],
        '314' => [Category::Trouble, '', ''],
        '320' => [Category::Trouble, '', ''],
        '321' => [Category::Trouble, '', ''],
        '322' => [Category::Trouble, '', ''],
        '323' => [Category::Trouble, '', ''],
        '324' => [Category::Trouble, '', ''],
        '325' => [Category::Trouble, '', ''],
        '326' => [Category::Trouble, '', ''],
        '327' => [Category::Trouble, '', ''],
        '331' => [Category::Trouble, '', ''],
        '332' => [Category::Trouble, '', ''],
        '334' => [Category::Trouble, '', ''],
        '335' => [Category::Trouble, '', ''],
        '336' => [Category::Trouble, '', ''],
        '343' => [Category::Trouble, '', ''],
        '344' => [Category::Trouble, '', ''],
        '352' => [Category::Trouble, '', ''],
        '353' => [Category::Trouble, '', ''],
        '355' => [Category::Trouble, '', ''],
        '356' => [Category::Trouble, '', ''],
        '357' => [Category::Trouble, '', ''],
        '358' => [Category::Trouble, '', ''],
        '370' => [Category::Trouble, '', ''],
        '371' => [Category::Trouble, '', ''],
        '372' => [Category::Trouble, '', ''],
        '378' => [Category::Trouble, '', ''],
        '382' => [Category::Trouble, '', ''],
        '385' => [Category::Trouble, '', ''],
        '386' => [Category::Trouble, '', ''],
        '387' => [Category::Trouble, '', ''],
        '388' => [Category::Trouble, '', ''],
        '389' => [Category::Trouble, '', ''],
        '391' => [Category::Trouble, '', ''],
        '392' => [Category::Trouble, '', ''],
        '393' => [Category::Trouble, '', ''],
        '394' => [Category::Trouble, '', ''],
        '400' => [Category::Arm, 'Disarmed', 'Armed', ArmState::Armed],
        '401' => [Category::Arm, 'Disarmed', 'Armed', ArmState::Armed],
        '402' => [Category::Arm, 'Area disarmed', 'Area armed', ArmState::Armed],
        '403' => [Category::Arm, 'Disarmed automatically', 'Armed automatically', ArmState::Armed],
        '407' => [Category::Arm, 'Disarmed remotely', 'Armed remotely', ArmState::Armed],
        '408' => [Category::Arm, 'Disarmed', 'Armed', ArmState::Armed],
        '409' => [Category::Arm, 'Disarmed by key switch', 'Armed by key switch', ArmState::Armed],
        '441' => [Category::Arm, 'Disarmed', 'Partially armed', ArmState::Partial],
        '442' => [Category::Arm, 'Disarmed by key switch', 'Partially armed', ArmState::Partial],
        '456' => [Category::Arm, 'Disarmed', 'Partially armed', ArmState::Partial],
        '406' => [Category::Cancel, 'Alarm cancelled', 'Alarm cancelled', AlarmType::None],
        '601' => [Category::Test, 'Manual test', 'Manual test'],
        '602' => [Category::Test, 'Automatic test', 'Automatic test']
    ];

    /**
     * VdS 2465: Meldungsart ohne Bit 7 (zwei Hex-Zeichen) => [Wirkung, Text ausgelöst, Text zurückgesetzt, Art des Alarms bzw. Zustand]
     * Bei Category::Arm bedeutet „ausgelöst“ scharf und „zurückgesetzt“ unscharf.
     * Die Bedeutung der Meldungsarten folgt VdS 2465, die Texte sind eigene Formulierungen.
     * Annahme: Die allgemeine Meldung (00) gilt als Alarm, die Art kommt aus der Zone.
     */
    public const VdsCodes = [
        '00' => [Category::Alarm, 'Alarm', 'Alarm restored', AlarmType::None],
        '02' => [Category::Test, 'Test report', 'Test report'],
        '10' => [Category::Alarm, 'Fire alarm', 'Fire alarm restored', AlarmType::Fire],
        '11' => [Category::Alarm, 'Fire alarm (manual call point)', 'Fire alarm (manual call point) restored', AlarmType::Fire],
        '12' => [Category::Alarm, 'Fire alarm (automatic detector)', 'Fire alarm (automatic detector) restored', AlarmType::Fire],
        '13' => [Category::Alarm, 'Fire alarm (extinguishing system)', 'Fire alarm (extinguishing system) restored', AlarmType::Fire],
        '14' => [Category::Alarm, 'Disaster alarm', 'Disaster alarm restored', AlarmType::Technical],
        '15' => [Category::Alarm, 'Hazardous substance alarm', 'Hazardous substance alarm restored', AlarmType::Technical],
        '20' => [Category::Alarm, 'Hold-up or burglary alarm', 'Hold-up or burglary alarm restored', AlarmType::Burglary],
        '21' => [Category::Alarm, 'Panic alarm', 'Panic alarm restored', AlarmType::HoldUp],
        '22' => [Category::Alarm, 'Burglary alarm', 'Burglary alarm restored', AlarmType::Burglary],
        '23' => [Category::Tamper, 'Tamper', 'Tamper restored'],
        '24' => [Category::Alarm, 'Hostage alarm', 'Hostage alarm restored', AlarmType::HoldUp],
        '25' => [Category::Alarm, 'Rampage alarm', 'Rampage alarm restored', AlarmType::HoldUp],
        '26' => [Category::Alarm, 'Panic alarm (wireless detector)', 'Panic alarm (wireless detector) restored', AlarmType::HoldUp],
        '27' => [Category::Alarm, 'Threat alarm', 'Threat alarm restored', AlarmType::HoldUp],
        '28' => [Category::Alarm, 'Harassment alarm', 'Harassment alarm restored', AlarmType::HoldUp],
        '2F' => [Category::Alarm, 'Area message hold-up or burglary', 'Area message hold-up or burglary restored', AlarmType::Burglary],
        '30' => [Category::Trouble, 'Trouble', 'Trouble restored'],
        '31' => [Category::Trouble, 'Primary line trouble', 'Primary line restored'],
        '32' => [Category::AcLoss, 'Mains failure', 'Mains restored'],
        '33' => [Category::LowBattery, 'Battery trouble', 'Battery restored'],
        '34' => [Category::Trouble, 'Communication trouble', 'Communication restored'],
        '35' => [Category::Trouble, 'Ground fault', 'Ground fault restored'],
        '36' => [Category::Trouble, 'Test message not received', 'Test message received again'],
        '37' => [Category::Trouble, 'Power supply trouble', 'Power supply restored'],
        '38' => [Category::Trouble, 'Buffer overflow', 'Buffer overflow restored'],
        '39' => [Category::Trouble, 'Messages not transmitted', 'Messages transmitted again'],
        // 3AH und 3BH mit einem Gerät belegt (Störung Übertragungsweg 1 bzw. 2)
        '3A' => [Category::Trouble, 'Transmission path 1 trouble', 'Transmission path 1 restored'],
        '3B' => [Category::Trouble, 'Transmission path 2 trouble', 'Transmission path 2 restored'],
        '3C' => [Category::Trouble, 'IT security incident', 'IT security incident restored'],
        '3D' => [Category::Trouble, 'GPS trouble', 'GPS restored'],
        '3E' => [Category::Trouble, 'Test message path 1 trouble', 'Test message path 1 restored'],
        '3F' => [Category::Trouble, 'Test message path 2 trouble', 'Test message path 2 restored'],
        '40' => [Category::Alarm, 'Technical message', 'Technical message restored', AlarmType::Technical],
        '41' => [Category::Alarm, 'Technical alarm', 'Technical alarm restored', AlarmType::Technical],
        '48' => [Category::Alarm, 'Emergency alarm', 'Emergency alarm restored', AlarmType::Technical],
        '49' => [Category::Alarm, 'Emergency alarm 1', 'Emergency alarm 1 restored', AlarmType::Technical],
        '4A' => [Category::Alarm, 'Emergency alarm 2', 'Emergency alarm 2 restored', AlarmType::Technical],
        '4B' => [Category::Alarm, 'Emergency alarm 3', 'Emergency alarm 3 restored', AlarmType::Technical],
        '4C' => [Category::Alarm, 'Emergency alarm 4', 'Emergency alarm 4 restored', AlarmType::Technical],
        '4D' => [Category::Trouble, 'Technical trouble', 'Technical trouble restored'],
        '55' => [Category::Trouble, 'System trouble', 'System trouble restored'],
        '56' => [Category::Tamper, 'Cover opened', 'Cover closed'],
        '57' => [Category::LowBattery, 'Battery warning', 'Battery warning restored'],
        '61' => [Category::Arm, 'Armed', 'Disarmed', ArmState::Armed],
        '62' => [Category::Arm, 'Partially armed', 'Disarmed', ArmState::Partial]
    ];

    /**
     * VdS 2465: Meldungsblock (erstes Hex-Zeichen der Meldungsart) für Meldungsarten, die nicht einzeln in VdsCodes stehen.
     * So lässt sich auch eine unbekannte Kennung noch als Brand, Einbruch, Störung oder Technik einordnen.
     */
    public const VdsBlocks = [
        '1' => [Category::Alarm, 'Fire alarm', 'Fire alarm restored', AlarmType::Fire],
        '2' => [Category::Alarm, 'Hold-up or burglary alarm', 'Hold-up or burglary alarm restored', AlarmType::Burglary],
        '3' => [Category::Trouble, 'Trouble', 'Trouble restored'],
        '4' => [Category::Alarm, 'Technical message', 'Technical message restored', AlarmType::Technical]
    ];

    /**
     * SIA-DCS: Gegenstücke, die sich nicht aus dem Aufbau der Tabelle ergeben.
     * Scharf und Unscharf sind eigene Codes ohne Rückstellung; als Gegenstück gilt der Code der gleichen Art
     * (z. B. automatisch scharf => automatisch unscharf). `OR` (unscharf nach Alarm) hat kein Gegenstück.
     */
    public const SiaCounterparts = [
        'SM' => 'XC',
        // Scharf => Unscharf
        'CL' => 'OP',
        'CA' => 'OA',
        'CF' => 'OP',
        'CG' => 'OG',
        'CP' => 'OA',
        'CQ' => 'OQ',
        'CS' => 'OS',
        'NL' => 'OP',
        'NF' => 'OP',
        'NM' => 'OP',
        // Unscharf => Scharf
        'OP' => 'CL',
        'OA' => 'CA',
        'OG' => 'CG',
        'OQ' => 'CQ',
        'OS' => 'CS'
    ];

    /**
     * Liefert die Wirkung eines Ereignisses oder null, wenn der Code nicht in der Tabelle steht.
     */
    public static function classify(Event $Event): ?Classification
    {
        if ($Event->Format === MessageType::AdmCid) {
            return self::classifyCid($Event);
        }
        if ($Event->Format === MessageType::Vds) {
            return self::classifyVds($Event);
        }
        $Entry = self::SiaCodes[$Event->Code] ?? null;
        if ($Entry === null) {
            return null;
        }
        return new Classification($Entry[0], $Entry[1], $Entry[2], $Entry[3] ?? 0);
    }

    /**
     * Liefert zu einem SIA-DCS-Code den Code seiner Rückstellung (z. B. `BA` => `BR`, `BT` => `BJ`)
     * bzw. bei Scharf und Unscharf das Gegenstück (z. B. `CL` => `OP`, `CP` => `OA`).
     * In der Tabelle folgt die Rückstellung auf ihre Ereignisse: gleiche Wirkung und gleicher erster Buchstabe.
     *
     * @return string Code der Rückstellung oder leer, wenn der Code keine Rückstellung hat
     */
    public static function restoreCode(string $Code): string
    {
        if (isset(self::SiaCounterparts[$Code])) {
            return self::SiaCounterparts[$Code];
        }
        if (!isset(self::SiaCodes[$Code]) || self::SiaCodes[$Code][2]) {
            return '';
        }
        $Found = false;
        foreach (self::SiaCodes as $Candidate => $Entry) {
            $Candidate = (string) $Candidate;
            if (!$Found) {
                $Found = $Candidate === $Code;
                continue;
            }
            if (($Entry[0] !== self::SiaCodes[$Code][0]) || ($Candidate[0] !== $Code[0])) {
                return '';
            }
            if ($Entry[2]) {
                return $Candidate;
            }
        }
        return '';
    }

    /**
     * Liefert alle Texte der Tabellen (für die Prüfung der Übersetzungen).
     *
     * @return string[]
     */
    public static function texts(): array
    {
        $Texts = array_column(self::SiaCodes, 1);
        foreach (array_merge(self::CidCodes, self::VdsCodes, self::VdsBlocks) as $Entry) {
            $Texts[] = $Entry[1];
            $Texts[] = $Entry[2];
        }
        return array_values(array_filter(array_unique($Texts), fn (string $Text): bool => $Text !== ''));
    }

    private static function classifyVds(Event $Event): ?Classification
    {
        $Code = strtoupper($Event->Code);
        $Entry = self::VdsCodes[$Code] ?? null;
        // Meldungsarten ohne Wirkung, die EventCodes einzeln kennt, werden nicht über den Meldungsblock eingeordnet.
        if (($Entry === null) && !isset(EventCodes::Vds[$Code])) {
            $Entry = self::VdsBlocks[substr($Code, 0, 1)] ?? null;
        }
        if ($Entry === null) {
            return null;
        }
        $Restore = $Event->Qualifier === Event::VdsRestore;
        if ($Entry[0] === Category::Arm) {
            return new Classification(Category::Arm, $Restore ? $Entry[2] : $Entry[1], false, $Restore ? ArmState::Disarmed : $Entry[3]);
        }
        if ($Entry[0] === Category::Test) {
            $Restore = false;
        }
        return new Classification($Entry[0], $Restore ? $Entry[2] : $Entry[1], $Restore, $Entry[3] ?? 0);
    }

    private static function classifyCid(Event $Event): ?Classification
    {
        $Entry = self::CidCodes[$Event->Code] ?? null;
        if ($Entry === null) {
            return null;
        }
        $Restore = $Event->Qualifier === Event::CidRestore;
        if ($Entry[0] === Category::Arm) {
            // Contact ID: 1 = geöffnet (unscharf), 3 = geschlossen (scharf)
            return new Classification(Category::Arm, $Restore ? $Entry[2] : $Entry[1], false, $Restore ? $Entry[3] : ArmState::Disarmed);
        }
        if (in_array($Entry[0], [Category::Cancel, Category::Test], true)) {
            $Restore = false;
        }
        return new Classification($Entry[0], $Restore ? $Entry[2] : $Entry[1], $Restore, $Entry[3] ?? 0);
    }
}
