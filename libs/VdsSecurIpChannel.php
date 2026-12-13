<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Zähler und IV-Register einer Verbindung nach VdS-SecurIP, für beide Seiten gleich.
 *
 * Jede Richtung ist eine eigene CBC-Kette: Der IV eines Telegramms ist der letzte Chiffreblock des vorigen
 * verschlüsselten Telegramms derselben Richtung. Beide Ketten beginnen mit dem IV aus dem Prä-IV.
 * Jede Seite führt deshalb zwei Register: IvOwn für die eigenen Telegramme, IvPeer für die der Gegenseite.
 * So kann das Gerät mit einem Service Request zweimal hintereinander senden.
 * Mit einem Gerät bestätigt (2026-12-13): Das Gerät verschlüsselt die Bestätigung des MASTER_KEY mit dem letzten
 * Chiffreblock seiner Sync Response und nimmt das erste verschlüsselte Telegramm der Empfangsstelle mit dem ersten IV an.
 */
class VdsSecurIpChannel
{
    private const CounterMask = 0xFFFFFFFF;

    /** Sendezähler des zuletzt gesendeten Telegramms */
    public int $Tc;
    /** Sendezähler des zuletzt empfangenen Telegramms, null vor dem ersten Empfang */
    public ?int $PeerTc = null;
    /** Identifikator des Geräts (6 Bytes), vor der Sync Response Nullen */
    public string $Identifier = VdsFrameSecurIp::NoIdentifier;
    public string $IvOwn = '';
    public string $IvPeer = '';
    /** Wahr, solange noch kein Telegramm gesendet wurde. */
    private bool $First = true;

    /**
     * @param int|null $Tc Startwert des Sendezählers, ohne Angabe zufällig
     */
    public function __construct(?int $Tc = null)
    {
        $this->Tc = ($Tc ?? random_int(0, self::CounterMask)) & self::CounterMask;
    }

    /**
     * Setzt beide Register auf den ersten IV.
     */
    public function start(string $Iv): void
    {
        $this->IvOwn = $Iv;
        $this->IvPeer = $Iv;
    }

    /**
     * Baut das nächste Telegramm und schreibt Zähler und Register fort.
     *
     * @param string   $Key       Schlüssel, leer für den unverschlüsselten Sync Request
     * @param int      $MinLength Mindestlänge hinter dem Kopf (Abfragen so lang wie Meldungen)
     * @param bool     $Repeat    Zähler des letzten Telegramms wiederholen (Service Request)
     * @param int|null $Rc        Empfangszähler vorgeben, sonst letzter empfangener Sendezähler + 1 (0 vor dem ersten Empfang)
     */
    public function build(int $Ik, string $Payload, string $Key = '', int $MinLength = 0, bool $Repeat = false, ?int $Rc = null): string
    {
        if (!$this->First && !$Repeat) {
            $this->Tc = ($this->Tc + 1) & self::CounterMask;
        }
        $this->First = false;
        $Frame = new VdsFrameSecurIp($Ik, $this->Tc, $Rc ?? (($this->PeerTc === null) ? 0 : $this->PeerTc + 1), $Payload, $this->Identifier);
        if ($Key === '') {
            return $Frame->build();
        }
        $Frame->Encryption = (strlen($Key) === 16) ? VdsEncryption::Aes128 : VdsEncryption::Aes256;
        $Raw = $Frame->build($Key, $this->IvOwn, $MinLength);
        $this->IvOwn = VdsFrameSecurIp::lastBlock($Raw);
        return $Raw;
    }

    /**
     * Liest ein empfangenes Telegramm, ohne den Zustand zu ändern. Ob Schlüssel und Register passen, zeigt ChecksumValid.
     *
     * @throws ProtocolException bei falschem Aufbau
     */
    public function parse(string $Raw, string $Key = ''): VdsFrameSecurIp
    {
        return VdsFrameSecurIp::parse($Raw, $Key, $this->IvPeer);
    }

    /**
     * Prüft die Zähler eines gelesenen Telegramms.
     *
     * @param bool $Sync erste Antwort der Verbindung: Der Empfangszähler darf dem eigenen Sendezähler oder Sendezähler + 1 entsprechen
     *
     * @return string leer, wenn die Zähler passen, sonst ein Hinweis
     */
    public function checkCounters(VdsFrameSecurIp $Frame, bool $Sync = false): string
    {
        $Expected = ($this->Tc + 1) & self::CounterMask;
        if (($Frame->Rc !== $Expected) && !($Sync && ($Frame->Rc === $this->Tc))) {
            return sprintf('Receive counter %08X does not match (expected %08X)', $Frame->Rc, $Expected);
        }
        if ($this->PeerTc !== null) {
            // Ein Service Request wiederholt die Zähler des letzten Telegramms.
            $ExpectedTc = ($Frame->Ik === VdsIk::ServiceRequest) ? $this->PeerTc : (($this->PeerTc + 1) & self::CounterMask);
            if ($Frame->Tc !== $ExpectedTc) {
                return sprintf('Transmission counter %08X does not match (expected %08X)', $Frame->Tc, $ExpectedTc);
            }
        }
        return '';
    }

    /**
     * Übernimmt ein geprüftes Telegramm: Zähler der Gegenseite und deren Register.
     */
    public function accept(VdsFrameSecurIp $Frame, string $Raw): void
    {
        $this->PeerTc = $Frame->Tc;
        if ($Frame->Encryption !== VdsEncryption::None) {
            $this->IvPeer = VdsFrameSecurIp::lastBlock($Raw);
        }
    }
}
