[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-sia-dc-09/145211)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# DC09 Empfänger <!-- omit in toc -->

Empfängt die Meldungen der Alarmzentralen nach SIA DC-09, quittiert sie und verteilt sie an die Instanzen der Alarmzentralen.

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Einrichten der Instanzen in IP-Symcon](#4-einrichten-der-instanzen-in-ip-symcon)
- [5. Statusvariablen](#5-statusvariablen)
- [6. Visualisierung](#6-visualisierung)
  - [Kachel Visualisierung](#kachel-visualisierung)
  - [WebFront Visualisierung](#webfront-visualisierung)
- [7. PHP-Befehlsreferenz](#7-php-befehlsreferenz)
- [8. Aktionen](#8-aktionen)
- [9. Anhang](#9-anhang)
  - [1. Changelog](#1-changelog)
  - [2. Spenden](#2-spenden)
- [10. Lizenz](#10-lizenz)

## 1. Funktionsumfang

- Empfängt Meldungen nach SIA DC-09 über den übergeordneten Server Socket (TCP) oder UDP Socket, von beliebig vielen Alarmzentralen an einem Port.
- Prüft Prüfsumme, Konto und bei Meldungen mit Zeitstempel die Uhrzeit.
- Entschlüsselt AES-verschlüsselte Meldungen mit dem Schlüssel des Kontos (AES-128, AES-192 oder AES-256) und verschlüsselt die Antwort.
- Quittiert angenommene Meldungen sofort (`ACK`), weist unbekannte Konten ab (`DUH`) und fordert bei falscher Uhrzeit eine Wiederholung an (`NAK` mit der aktuellen Zeit).
- Verteilt die Meldungen an die Instanzen [Alarmzentrale](../AlarmPanel/README.md) mit dem passenden Konto.

> [!NOTE]
> Der Empfang über einen UDP Socket ist noch nicht mit einer Alarmzentrale getestet.

## 2. Voraussetzungen

- Symcon ab Version 9.0
- Alarmzentrale oder Übertragungsgerät, das Meldungen nach SIA DC-09 an die IP-Adresse und den Port von Symcon sendet.

## 3. Software-Installation

Dieses Modul ist Bestandteil der [Library Alarm Receiver & Sender (SIA DC-09 / VdS 2465)](../README.md#3-software-installation).

## 4. Einrichten der Instanzen in IP-Symcon

Unter „Instanz hinzufügen“ ist das Modul „DC09 Receiver“ unter dem Hersteller „SIA“ oder über den Schnellfilter zu finden. Weitere Informationen zum Hinzufügen von Instanzen in der [Dokumentation der Instanzen](https://www.symcon.de/service/dokumentation/konzepte/instanzen/#Instanz_hinzufügen).

![Instanz hinzufügen](../imgs/create_sia.png)

Als übergeordnete Instanz wird ein Server Socket (TCP) oder ein UDP Socket gewählt, je nachdem, wie die Alarmzentrale sendet. Dort wird der Port eingetragen, an den die Alarmzentrale sendet.

![Konfiguration](imgs/config.png)

__Konfigurationsseite__:

| Eigenschaft                              | Name           | Typ     | Standardwert | Beschreibung |
| :--------------------------------------- | :------------- | :------ | :----------- | :----------- |
| Antwort auf Meldungen unbekannter Konten | UnknownAccount | integer | 0            | `0` = Abweisen (DUH), `1` = Nicht antworten. Gilt für Konten, die nicht in der Kontenliste stehen. |
| Konten                                   | Accounts       | string  | []           | Liste der Konten als JSON, je Eintrag die Felder der folgenden Tabelle. |

Felder der Kontenliste:

| Spalte                        | Name         | Typ     | Standardwert | Beschreibung |
| :---------------------------- | :----------- | :------ | :----------- | :----------- |
| Konto                         | Account      | string  |              | Kontonummer der Alarmzentrale, 3 bis 16 Hex-Zeichen (`0`–`9`, `A`–`F`). |
| AES-Schlüssel (hexadezimal)   | Key          | string  |              | 32, 48 oder 64 Hex-Zeichen (AES-128, AES-192 oder AES-256). Leer für Konten ohne Verschlüsselung. |
| Vergangenheit (s)             | WindowPast   | integer | 40           | Zeitfenster: So viele Sekunden darf der Zeitstempel einer Meldung in der Vergangenheit liegen. |
| Zukunft (s)                   | WindowFuture | integer | 20           | Zeitfenster: So viele Sekunden darf der Zeitstempel einer Meldung in der Zukunft liegen. |

> [!IMPORTANT]
> Der Schlüssel wird hexadezimal eingetragen. Fragt die Alarmzentrale den Schlüssel als Text mit 16, 24 oder 32 Zeichen ab, werden hier die Hex-Werte dieser Zeichen eingetragen. Beispiel: Aus dem Text `AAAAAAAAAAAAAAAA` wird `41414141414141414141414141414141`.

Verhalten:

- Meldungen mit einem Zeitstempel außerhalb des Zeitfensters werden mit `NAK` abgelehnt. Die Alarmzentrale stellt daraufhin ihre Uhr und wiederholt die Meldung. Die Zeitstempel sind in UTC, die Uhr von Symcon muss stimmen.
- Lässt sich eine verschlüsselte Meldung mit dem Schlüssel des Kontos nicht entschlüsseln, antwortet der Empfänger nicht und schreibt eine Warnung in das Meldungsfenster.
- Sendet ein Konto mit Schlüssel unverschlüsselt oder ein Konto ohne Schlüssel verschlüsselt, wird die Meldung abgewiesen (`DUH`).
- Wiederholt die Alarmzentrale eine bereits angenommene Meldung, wird sie quittiert, aber nicht noch einmal verteilt.
- Enthält die Kontenliste ungültige oder doppelte Einträge, zeigt die Instanz einen Fehler. Die gültigen Einträge arbeiten weiter.

Beispiel für das Setzen der Konten per Skript:

```php
$Accounts = [
    ['Account' => '1234', 'Key' => '', 'WindowPast' => 40, 'WindowFuture' => 20],
    ['Account' => 'ABCDEF', 'Key' => '41414141414141414141414141414141', 'WindowPast' => 40, 'WindowFuture' => 20]
];
IPS_SetProperty(12345, 'Accounts', json_encode($Accounts));
IPS_ApplyChanges(12345);
```

### Diagnosedaten <!-- omit in toc -->

Im unteren Bereich des Formulars lädt der Button „Diagnosedaten herunterladen“ eine JSON-Datei herunter. Sie hilft bei der Fehlersuche, zum Beispiel wenn Meldungen einer Alarmzentrale abgewiesen werden.  

Die Datei enthält:  

* die letzten 50 empfangenen Rahmen mit Zeit, Absender (IP-Adresse und Port), Ergebnis (angenommen oder abgewiesen mit Grund) und der gesendeten Antwort, bei verschlüsselten Meldungen auch den entschlüsselten Inhalt  
* die Kontenliste mit Schlüssellänge und Zeitfenster, die gesehenen Konten und die Zähler  

Die Schlüssel sind nie enthalten. Die Daten liegen nur im Arbeitsspeicher und beginnen nach einem Neustart von Symcon neu.  

> [!NOTE]
> Die Datei enthält Kontonummern, IP-Adressen und Meldetexte der Alarmzentralen. Vor dem Weitergeben prüfen, ob das gewünscht ist.

## 5. Statusvariablen

Dieses Modul legt keine Statusvariablen an.

## 6. Visualisierung

### Kachel Visualisierung

Dieses Modul ist nicht für die Visualisierung gedacht.

### WebFront Visualisierung

Dieses Modul ist nicht für die Visualisierung gedacht.

## 7. PHP-Befehlsreferenz

```php
string DC09_GetDiagnostics(int $InstanzID);
```

Liefert die Diagnosedaten der Instanz (siehe [Diagnosedaten](#diagnosedaten)) als Data-URL (`data:application/json;base64,…`).  
Die Funktion ist für den Button „Diagnosedaten herunterladen“ im Formular gedacht.  

## 8. Aktionen

**Grundsätzlich können alle bedienbaren Statusvariablen als Ziel einer [`Aktion`](https://www.symcon.de/service/dokumentation/konzepte/automationen/ablaufplaene/aktionen/) mit `Auf Wert schalten` angesteuert werden, so dass hier keine speziellen Aktionen benutzt werden müssen.**

Dieses Modul hat keine eigenen Aktionen.

## 9. Anhang

### 1. Changelog

[Changelog der Library](../README.md#2-changelog)

### 2. Spenden

Schenkungen als Unterstützung für den Autor werden hier akzeptiert:  

PayPal:  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://paypal.me/Nall4chan)  

Wunschliste:  
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](https://www.amazon.de/hz/wishlist/ls/YU4AI9AQT9F?ref_=wl_share)  

## 10. Lizenz

[Custom NC-SA](../LICENSE)
