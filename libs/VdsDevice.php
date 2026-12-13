<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Simuliertes Übertragungsgerät nach VdS 2465-S2 als Gegenstelle für Tests ohne Hardware.
 * Es antwortet auf den Verbindungsaufbau und auf Abfragen und sendet wartende Meldungen.
 */
class VdsDevice
{
    public string $IdentNumber;
    public int $KeyNumber;
    /** Der Verbindungsaufbau der Empfangsstelle ist beantwortet. */
    public bool $Connected = false;
    /** Anzahl der empfangenen Abfragen (IK 3). */
    public int $Polls = 0;
    /** Telegramme mit falscher Prüfsumme oder falschem Zähler; sie bleiben unbeantwortet. */
    public int $Errors = 0;
    /** @var VdsRecord[][] Sätze aller empfangenen Datentelegramme */
    public array $Received = [];
    /** @var array<int, bool> Zustand der Schaltausgänge (Nummer => ein); nur diese Ausgänge gibt es */
    public array $Outputs = [];
    /** @var int[] Ausgänge, die sich nicht fernschalten lassen */
    public array $LockedOutputs = [];

    private string $Key;
    private int $Tc;
    private int $TcReceived = 0;
    private string $Buffer = '';
    /** @var string[] Wartende Nutzdaten */
    private array $Queue = [];

    /**
     * @param string   $Key Schlüssel (16 Bytes), nur bei Schlüsselnummer größer 0
     * @param int|null $Tc  Startwert des Sendezählers, ohne Angabe zufällig
     */
    public function __construct(string $IdentNumber, int $KeyNumber = 0, string $Key = '', ?int $Tc = null)
    {
        $this->IdentNumber = $IdentNumber;
        $this->KeyNumber = $KeyNumber;
        $this->Key = $Key;
        $this->Tc = ($Tc ?? random_int(0, 0xFFFFFFFF)) & 0xFFFFFFFF;
    }

    /**
     * Stellt eine Meldung in die Warteschlange (Sätze 02H, optional 54H, dazu 56H).
     */
    public function queueMessage(VdsMessage $Message, string $Text = ''): void
    {
        $Records = [VdsRecord::message($Message), VdsRecord::identNumber($this->IdentNumber)];
        if ($Text !== '') {
            $Records[] = VdsRecord::text($Text);
        }
        $this->queue($Records);
    }

    /**
     * Stellt eine Testmeldung in die Warteschlange (Sätze 40H und 56H).
     */
    public function queueTestMessage(): void
    {
        $this->queue([VdsRecord::testMessage(), VdsRecord::identNumber($this->IdentNumber)]);
    }

    /**
     * @param VdsRecord[] $Records
     */
    public function queue(array $Records): void
    {
        $this->Queue[] = VdsRecordParser::build($Records);
    }

    /**
     * Anzahl der Meldungen, die noch nicht gesendet sind.
     */
    public function pending(): int
    {
        return count($this->Queue);
    }

    /**
     * Liefert alle empfangenen Sätze eines Typs, z. B. die Quittungen (03H).
     *
     * @return VdsRecord[]
     */
    public function received(int $Type): array
    {
        $Records = [];
        foreach ($this->Received as $Telegram) {
            foreach ($Telegram as $Record) {
                if ($Record->Type === $Type) {
                    $Records[] = $Record;
                }
            }
        }
        return $Records;
    }

    /**
     * Verarbeitet Bytes der Empfangsstelle und liefert die Antwort (leer, wenn nichts zu senden ist).
     */
    public function receive(string $Bytes): string
    {
        $this->Buffer .= $Bytes;
        $Answer = '';
        foreach (VdsFrameS2::extract($this->Buffer) as $Raw) {
            $Frame = VdsFrameS2::parse($Raw, $this->Key);
            if (!$Frame->ChecksumValid) {
                $this->Errors++;
                continue;
            }
            if ($Frame->Ik === VdsIk::Connect) {
                $this->TcReceived = $Frame->Tc;
                $this->Connected = true;
                $Answer .= $this->frame(VdsIk::ConnectResponse, "\x01");
                continue;
            }
            if ($Frame->Rc !== $this->Tc) {
                $this->Errors++;
                continue;
            }
            $this->TcReceived = $Frame->Tc;
            if ($Frame->Ik === VdsIk::Poll) {
                $this->Polls++;
            } elseif ($Frame->Ik === VdsIk::Data) {
                $Records = VdsRecordParser::parse($Frame->Payload);
                $this->Received[] = $Records;
                $this->handleOutputs($Records);
            }
            $Answer .= (count($this->Queue) > 0) ? $this->frame(VdsIk::Data, array_shift($this->Queue)) : $this->frame(VdsIk::Poll);
        }
        return $Answer;
    }

    /**
     * Baut einen Service Request (IK 7): Das Gerät möchte sofort abgefragt werden.
     * Die Zähler des letzten eigenen Telegramms werden wiederholt.
     */
    public function serviceRequest(): string
    {
        $Frame = new VdsFrameS2(VdsIk::ServiceRequest, $this->Tc - 1, $this->TcReceived + 1, '', $this->KeyNumber);
        return $Frame->build($this->Key);
    }

    /**
     * Schaltbefehle (Satz 02H mit Adresserweiterung 02H) und Zustandsabfragen (Satz 10H): Die Antwort geht mit dem nächsten Telegramm raus.
     *
     * @param VdsRecord[] $Records
     */
    private function handleOutputs(array $Records): void
    {
        foreach ($Records as $Record) {
            if ($Record->Type === VdsRecordType::Message) {
                $Message = $Record->toMessage();
                if (!$Message->isOutput()) {
                    continue;
                }
                if (!isset($this->Outputs[$Message->Address])) {
                    $Answer = VdsRecord::error(VdsAckCode::UnknownAddress);
                } elseif (in_array($Message->Address, $this->LockedOutputs, true)) {
                    $Answer = VdsRecord::error(VdsAckCode::FunctionNotPossible);
                } else {
                    $this->Outputs[$Message->Address] = !$Message->isRestore();
                    $Answer = VdsRecord::acknowledge($Record);
                }
                array_unshift($this->Queue, VdsRecordParser::build([$Answer, VdsRecord::identNumber($this->IdentNumber)]));
            } elseif ($Record->Type === VdsRecordType::Query) {
                $Target = $Record->toStatusQuery();
                if (($Target === null) || !$Target->isOutput()) {
                    continue;
                }
                $Answer = isset($this->Outputs[$Target->Address])
                    ? VdsRecord::message(VdsMessage::output($Target->Address, $this->Outputs[$Target->Address]), VdsRecordType::Status)
                    : VdsRecord::error(VdsAckCode::UnknownAddress);
                array_unshift($this->Queue, VdsRecordParser::build([$Answer, VdsRecord::identNumber($this->IdentNumber)]));
            }
        }
    }

    private function frame(int $Ik, string $Payload = ''): string
    {
        $Frame = new VdsFrameS2($Ik, $this->Tc, $this->TcReceived + 1, $Payload, $this->KeyNumber);
        $this->Tc = ($this->Tc + 1) & 0xFFFFFFFF;
        return $Frame->build($this->Key);
    }
}
