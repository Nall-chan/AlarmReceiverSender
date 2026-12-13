<?php

declare(strict_types=1);

/**
 * Lädt die Protokoll-Bibliothek für ANSI/SIA DC-09 (ohne Abhängigkeit zu Symcon).
 */
require_once __DIR__ . '/Exceptions.php';
require_once __DIR__ . '/Crc16.php';
require_once __DIR__ . '/Crypto.php';
require_once __DIR__ . '/Timestamp.php';
require_once __DIR__ . '/Account.php';
require_once __DIR__ . '/Event.php';
require_once __DIR__ . '/Frame.php';
require_once __DIR__ . '/FrameBuilder.php';
require_once __DIR__ . '/FrameSplitter.php';
require_once __DIR__ . '/DC09Constants.php';
require_once __DIR__ . '/EventClassifier.php';
require_once __DIR__ . '/EventCodes.php';
require_once __DIR__ . '/PanelText.php';
require_once __DIR__ . '/SenderTools.php';
