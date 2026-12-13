<?php

declare(strict_types=1);

/**
 * Kleine Empfangsstelle nach VdS 2465 für die Tests des VdS 2465 Senders mit echter Netzwerkverbindung.
 * Aufruf: php VdsEchoReceiver.php <Port> <Anzahl Verbindungen>
 * Beginnt je Verbindung den Dialog, fragt sofort ab, quittiert die Meldung und beendet sich nach der angegebenen
 * Anzahl Verbindungen oder nach 20 Sekunden.
 */
require_once __DIR__ . '/../libs/DC09Protocol.php';
require_once __DIR__ . '/../libs/VdsProtocol.php';

use SIADC09\VdsSession;

$Port = (int) $argv[1];
$Count = (int) $argv[2];
$End = microtime(true) + 20;

$Server = stream_socket_server('tcp://127.0.0.1:' . $Port, $ErrorCode, $ErrorText);
echo "ready\n";
while (($Count > 0) && (microtime(true) < $End)) {
    $Client = @stream_socket_accept($Server, 1);
    if ($Client === false) {
        continue;
    }
    // Abfragen ohne Pause, damit der Test nicht auf den Abstand der Abfragen wartet.
    $Session = new VdsSession(0.05, 2.0, 1);
    $Result = $Session->connect(microtime(true));
    $Until = microtime(true) + 5;
    while (microtime(true) < $Until) {
        foreach ($Result->Send as $Frame) {
            fwrite($Client, $Frame);
        }
        if ($Result->Disconnect) {
            break;
        }
        $Read = [$Client];
        $Write = null;
        $Except = null;
        if (stream_select($Read, $Write, $Except, 0, 50000) > 0) {
            $Chunk = fread($Client, 4096);
            if (($Chunk === false) || ($Chunk === '')) {
                // Der Sender schließt die Verbindung nach der Quittung selbst.
                break;
            }
            $Result = $Session->receive($Chunk, microtime(true));
        } else {
            $Result = $Session->tick(microtime(true));
        }
    }
    fclose($Client);
    $Count--;
}
