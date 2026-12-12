<?php

declare(strict_types=1);

/**
 * Kleiner Empfänger für die Tests des Senders mit echter Netzwerkverbindung.
 * Aufruf: php EchoReceiver.php <tcp|udp> <Port> <Anzahl Meldungen>
 * Quittiert jede Meldung unverschlüsselt und beendet sich nach der angegebenen Anzahl oder nach 20 Sekunden.
 */
require_once __DIR__ . '/../libs/DC09Protocol.php';

use SIADC09\Frame;
use SIADC09\FrameBuilder;

$Protocol = $argv[1];
$Port = (int) $argv[2];
$Count = (int) $argv[3];
$End = microtime(true) + 20;

$Reply = function (string $Raw): string
{
    return FrameBuilder::ack(Frame::parse(trim($Raw)), '', time());
};

if ($Protocol === 'udp') {
    $Server = stream_socket_server('udp://127.0.0.1:' . $Port, $ErrorCode, $ErrorText, STREAM_SERVER_BIND);
    echo "ready\n";
    while (($Count > 0) && (microtime(true) < $End)) {
        $Read = [$Server];
        $Write = null;
        $Except = null;
        if (stream_select($Read, $Write, $Except, 1) < 1) {
            continue;
        }
        $Raw = stream_socket_recvfrom($Server, 4096, 0, $Peer);
        stream_socket_sendto($Server, $Reply($Raw), 0, $Peer);
        $Count--;
    }
    exit(0);
}

$Server = stream_socket_server('tcp://127.0.0.1:' . $Port, $ErrorCode, $ErrorText);
echo "ready\n";
while (($Count > 0) && (microtime(true) < $End)) {
    $Client = @stream_socket_accept($Server, 1);
    if ($Client === false) {
        continue;
    }
    stream_set_timeout($Client, 5);
    $Raw = '';
    while (!str_contains($Raw, "\r") && !feof($Client)) {
        $Chunk = fread($Client, 4096);
        if (($Chunk === false) || ($Chunk === '')) {
            break;
        }
        $Raw .= $Chunk;
    }
    fwrite($Client, $Reply($Raw));
    // Der Sender schließt die Verbindung nach der Quittung selbst.
    fread($Client, 1);
    fclose($Client);
    $Count--;
}
