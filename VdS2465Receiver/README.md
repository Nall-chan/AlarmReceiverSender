[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-sia-dc-09/145211)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#10-lizenz)
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#2-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#2-spenden)  

# VdS 2465 Empfänger <!-- omit in toc -->

Empfangsstelle für Übertragungsgeräte nach VdS 2465 über TCP/IP: nimmt die Verbindungen der Geräte an, fragt sie zyklisch ab, quittiert ihre Meldungen und verteilt sie an die Instanzen der Alarmzentralen.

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

- Nimmt stehende Verbindungen von Übertragungsgeräten am übergeordneten Server Socket (TCP) an, von beliebig vielen Geräten an einem Port.
- Zwei Protokollstände, je Empfänger einer:
  - VdS 2465 im bisherigen Stand (z. B. VdS 2465-S2), unverschlüsselt oder mit AES-128 und festem Schlüssel.
  - VdS-SecurIP (VdS 2465-2), immer verschlüsselt, mit Inbetriebnahme über einen INIT_KEY und selbstständigem Wechsel der Schlüssel.
- Fragt die Geräte zyklisch ab, quittiert ihre Meldungen und stellt die Uhr der Geräte.
- Verteilt die Meldungen an die Instanzen [Alarmzentrale](../AlarmPanel/README.md) mit der passenden Identnummer bzw. dem passenden Identifikator.
- Fernschalten: sendet die Schaltbefehle der Alarmzentrale an das Gerät und fragt den Zustand der Schaltausgänge ab.
- Wertet einen angehängten Blockstatus aus (Zustand der Meldelinien, der Schaltausgänge sowie von Akku und Netz), wenn das Gerät ihn mitsendet.

> [!IMPORTANT]
> Dieses Modul ist keine zertifizierte Alarmempfangsstelle und ersetzt keine Aufschaltung auf eine Notruf- und Serviceleitstelle.

> [!NOTE]
> Getestet ist das Modul mit einem Übertragungsgerät: im bisherigen Stand unverschlüsselt und mit AES-128, mit VdS-SecurIP, jeweils mit Fernschalten. Eine Anforderung des Geräts außerhalb der Abfragen (Service Request) kam im Test nicht vor.

## 2. Voraussetzungen

- Symcon ab Version 9.0
- Übertragungsgerät oder Alarmzentrale, die eine stehende Verbindung nach VdS 2465 über TCP/IP zur IP-Adresse und zum Port von Symcon aufbaut.

## 3. Software-Installation

Dieses Modul ist Bestandteil der [Library Alarm Receiver & Sender (SIA DC-09 / VdS 2465)](../README.md#3-software-installation).

## 4. Einrichten der Instanzen in IP-Symcon

Unter „Instanz hinzufügen“ ist das Modul „VdS 2465 Receiver“ unter dem Hersteller „VdS“ oder über den Schnellfilter zu finden. Weitere Informationen zum Hinzufügen von Instanzen in der [Dokumentation der Instanzen](https://www.symcon.de/service/dokumentation/konzepte/instanzen/#Instanz_hinzufügen).

![Instanz hinzufügen](../imgs/create_vds.png)

Als übergeordnete Instanz wird ein Server Socket (TCP) gewählt. Dort wird der Port eingetragen, zu dem das Gerät seine Verbindung aufbaut. Die Einstellungen für SSL und das Protokollieren der Verbindungen legt der Empfänger im Server Socket fest, sie lassen sich dort nicht ändern.

![Konfiguration](imgs/config.png)

__Konfigurationsseite__:

| Eigenschaft          | Name         | Typ     | Standardwert | Beschreibung |
| :------------------- | :----------- | :------ | :----------- | :----------- |
| Protokoll            | Protocol     | integer | 0            | `0` = VdS 2465 (bisheriger Stand, z. B. VdS 2465-S2), `1` = VdS-SecurIP (VdS 2465-2). Gilt für alle Geräte dieses Empfängers. |
| Abstand der Abfragen | PollInterval | integer | 3            | Sekunden zwischen zwei Abfragen eines Geräts. Ein Gerät meldet erst mit der nächsten Abfrage, der Abstand ist also die längste Verzögerung einer Meldung. |
| Geräte               | Devices      | string  | []           | Liste der Geräte als JSON, je Eintrag die Felder der folgenden Tabelle. |

Felder der Geräteliste:

| Spalte                         | Name      | Typ     | Standardwert | Beschreibung |
| :----------------------------- | :-------- | :------ | :----------- | :----------- |
| Identnummer bzw. Identifikator | Account   | string  |              | Bisheriger Stand: Identnummer des Geräts, 1 bis 12 Ziffern. VdS-SecurIP: Identifikator des Geräts, bis zu 12 Hex-Zeichen. Der Wert ist zugleich das Konto der Alarmzentrale. |
| Schlüsselnummer                | KeyNumber | integer | 0            | Nur bisheriger Stand: `0` für Geräte ohne Verschlüsselung, sonst eine eindeutige Nummer von 1 bis 65535, wie im Gerät eingestellt. |
| AES-Schlüssel (hexadezimal)    | Key       | string  |              | Nur bisheriger Stand: 32 Hex-Zeichen (AES-128), leer für Geräte ohne Verschlüsselung. |

> [!IMPORTANT]
> Die Empfangsstelle sendet das erste Telegramm und muss den Protokollstand deshalb vorher kennen. Für Geräte beider Protokollstände werden zwei Empfänger mit je eigenem Server Socket (eigener Port) eingerichtet. Nach dem Wechsel des Protokolls erst übernehmen, dann die Geräteliste bearbeiten.

Verhalten:

- Verbindungen von Geräten, die nicht in der Liste stehen, werden getrennt. Ihre Meldungen werden nicht quittiert, im Meldungsfenster steht eine Warnung.
- Lässt sich ein Telegramm mit dem Schlüssel des Geräts nicht entschlüsseln, wird es nicht quittiert, im Meldungsfenster steht eine Warnung.
- Antwortet ein Gerät nicht mehr, trennt der Empfänger die Verbindung. Das Gerät baut sie selbst wieder auf.
- Die Uhrzeit des Geräts wird nur übernommen, wenn sie höchstens 90 Sekunden von der Uhr von Symcon abweicht, sonst gilt die Zeit des Empfangs.
- Enthält die Geräteliste ungültige oder doppelte Einträge, zeigt die Instanz einen Fehler. Die gültigen Einträge arbeiten weiter.
- Die Alarmzentrale mit der Identnummer bzw. dem Identifikator als Konto lässt sich über den [Alarmzentralen Konfigurator](../AlarmPanelConfigurator/README.md) anlegen. Bei VdS-SecurIP wird der Identifikator dort mit führenden Nullen auf 12 Zeichen aufgefüllt.

Beispiel für das Setzen der Geräte per Skript (bisheriger Stand, ein Gerät ohne und eines mit Verschlüsselung):

```php
$Devices = [
    ['Account' => '123456', 'KeyNumber' => 0, 'Key' => ''],
    ['Account' => '654321', 'KeyNumber' => 1, 'Key' => '000102030405060708090A0B0C0D0E0F']
];
IPS_SetProperty(12345, 'Devices', json_encode($Devices));
IPS_ApplyChanges(12345);
```

### VdS-SecurIP: Inbetriebnahme <!-- omit in toc -->

Bei VdS-SecurIP wird in der Geräteliste nur der Identifikator eingetragen. Die Schlüssel verwaltet der Empfänger selbst:

1. Identifikator des Geräts in die Geräteliste eintragen und übernehmen.
2. Im unteren Bereich des Formulars im Abschnitt „VdS-SecurIP: Inbetriebnahme“ das Gerät in der Liste wählen und „INIT_KEY erzeugen“ drücken.
3. Den angezeigten INIT_KEY im Gerät eintragen. Die Leerzeichen dienen nur der Lesbarkeit. Geräte, die die Prüfsumme selbst errechnen, zeigen sie zum Vergleich an, sonst wird sie hinter dem Schlüssel eingegeben.
4. Bei der ersten Verbindung erhält das Gerät seinen eigenen Schlüssel und trennt die Verbindung. Danach meldet es sich mit diesem Schlüssel an, die Liste zeigt den Stand je Gerät.

> [!IMPORTANT]
> Der INIT_KEY wird nur einmal angezeigt. Geht er verloren oder wurde das Gerät zurückgesetzt, hilft nur „Inbetriebnahme neu starten“: Der bisherige Schlüssel wird verworfen, die Verbindung getrennt und ein neuer INIT_KEY angezeigt, der wieder im Gerät eingetragen werden muss.

- Wird ein Gerät aus der Geräteliste entfernt, verwirft der Empfänger beim Übernehmen auch dessen Schlüssel.
- Der Wechsel des Protokolls verwirft die Schlüssel nicht.

### Fernschalten und Blockstatus <!-- omit in toc -->

Die Schaltausgänge werden in der [Alarmzentrale](../AlarmPanel/README.md) eingetragen, der Empfänger braucht dafür keine Einstellung. Im Gerät müssen die Ausgänge für das Fernschalten durch diese Empfangsstelle freigegeben sein.

Kann das Gerät an seine Meldungen einen Blockstatus anhängen, lohnt es sich, das einzuschalten: Mit jeder Meldung kommt dann der Zustand aller Meldelinien, mit der erweiterten Form auch der Zustand der Schaltausgänge sowie von Akku und Netz. Im Test sendete das Gerät den Blockstatus nur im bisherigen Protokollstand.

### Diagnosedaten <!-- omit in toc -->

Im unteren Bereich des Formulars lädt der Button „Diagnosedaten herunterladen“ eine JSON-Datei herunter. Sie hilft bei der Fehlersuche, zum Beispiel wenn ein Gerät keine Verbindung bekommt.  

Die Datei enthält:  

* die letzten 50 Schritte der Verbindungen: empfangene und gesendete Telegramme mit ihren Sätzen, Verbindungsaufbau und Trennung mit Grund  
* die IP-Adressen der Geräte, die Geräteliste ohne Schlüssel, die offenen Verbindungen und die Zähler  

Schlüssel sind nie enthalten. Die Daten liegen nur im Arbeitsspeicher und beginnen nach einem Neustart von Symcon neu.  

> [!NOTE]
> Die Datei enthält Identnummern, IP-Adressen, Meldetexte und Gerätemerkmale (z. B. Hersteller, Typ, MAC-Adresse, IMEI). Vor dem Weitergeben prüfen, ob das gewünscht ist.

## 5. Statusvariablen

Dieses Modul legt keine Statusvariablen an.

## 6. Visualisierung

### Kachel Visualisierung

Dieses Modul ist nicht für die Visualisierung gedacht.

### WebFront Visualisierung

Dieses Modul ist nicht für die Visualisierung gedacht.

## 7. PHP-Befehlsreferenz

```php
string VDS_GetDiagnostics(int $InstanzID);
```

Liefert die Diagnosedaten der Instanz (siehe [Diagnosedaten](#diagnosedaten)) als Data-URL (`data:application/json;base64,…`).  
Die Funktion ist für den Button „Diagnosedaten herunterladen“ im Formular gedacht.  

```php
string VDS_CreateInitKey(int $InstanzID, string $Identifier);
```

Erzeugt für ein Gerät der Geräteliste den INIT_KEY (nur VdS-SecurIP) und liefert ihn als Text.  
`$Identifier` ist der Identifikator aus der Geräteliste. Hat das Gerät schon einen Schlüssel, bleibt er unverändert und die Funktion meldet einen Fehler.  
Die Funktion ist für den Button „INIT_KEY erzeugen“ im Formular gedacht.  

```php
string VDS_RestartCommissioning(int $InstanzID, string $Identifier);
```

Verwirft den Schlüssel eines Geräts, trennt dessen Verbindung und liefert einen neuen INIT_KEY als Text (nur VdS-SecurIP).  
Das Gerät muss danach mit dem neuen INIT_KEY in Betrieb genommen werden.  
Die Funktion ist für den Button „Inbetriebnahme neu starten“ im Formular gedacht.  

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
