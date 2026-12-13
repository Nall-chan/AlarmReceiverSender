<?php

declare(strict_types=1);

/**
 * Lädt die Protokoll-Bibliothek für VdS 2465 über TCP/IP (ohne Abhängigkeit zu Symcon).
 */
require_once __DIR__ . '/Exceptions.php';
require_once __DIR__ . '/VdsConstants.php';
require_once __DIR__ . '/VdsChecksum.php';
require_once __DIR__ . '/VdsCipher.php';
require_once __DIR__ . '/VdsFrameS2.php';
require_once __DIR__ . '/VdsRecord.php';
require_once __DIR__ . '/VdsRecordParser.php';
require_once __DIR__ . '/VdsSession.php';
require_once __DIR__ . '/VdsDevice.php';
require_once __DIR__ . '/VdsFrameSecurIp.php';
require_once __DIR__ . '/VdsSecurIpChannel.php';
require_once __DIR__ . '/VdsSecurIpSession.php';
require_once __DIR__ . '/VdsSecurIpDevice.php';
