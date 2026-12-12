<?php

declare(strict_types=1);

namespace SIADC09;

/**
 * Trennt einen Datenstrom (TCP) in einzelne Rahmen. Ein Rahmen beginnt mit LF und endet mit CR.
 */
class FrameSplitter
{
    /** Ohne CR wird ein Puffer ab dieser Größe verworfen, damit er nicht unbegrenzt wächst. */
    public const MaxBufferSize = 4096;

    /**
     * Entnimmt dem Puffer alle vollständigen Rahmen (ohne LF und CR). Ein unvollständiger Rest bleibt im Puffer.
     *
     * @param string $Buffer Empfangspuffer eines Clients, wird verändert
     *
     * @return string[]
     */
    public static function extract(string &$Buffer): array
    {
        $Frames = [];
        while (($End = strpos($Buffer, "\r")) !== false) {
            $Chunk = substr($Buffer, 0, $End);
            $Buffer = substr($Buffer, $End + 1);
            // Alles vor dem letzten LF ist Müll oder der Rest eines abgebrochenen Rahmens.
            $Start = strrpos($Chunk, "\n");
            if ($Start !== false) {
                $Chunk = substr($Chunk, $Start + 1);
            }
            $Chunk = trim($Chunk);
            if ($Chunk !== '') {
                $Frames[] = $Chunk;
            }
        }
        if (strlen($Buffer) > self::MaxBufferSize) {
            $Buffer = '';
        }
        return $Frames;
    }
}
