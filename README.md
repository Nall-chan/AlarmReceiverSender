[![SDK](https://img.shields.io/badge/Symcon-PHPModul-red.svg)](https://www.symcon.de/service/dokumentation/entwicklerbereich/sdk-tools/sdk-php/)
[![Module Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.version&label=Modul%20Version&color=blue)](https://community.symcon.de/t/modul-sia-dc-09/145211)
[![Symcon Version](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2FNall-chan%2FAlarmReceiverSender%2Frefs%2Fheads%2Fmaster%2Flibrary.json&query=%24.compatibility.version&suffix=%3E&label=Symcon%20Version&color=green)](https://www.symcon.de/de/service/dokumentation/installation/migrationen/)  
[![License](https://img.shields.io/badge/License-Custom--NC--SA-green.svg)](#6-lizenz)
[![Check Style](https://github.com/Nall-chan/AlarmReceiverSender/workflows/Check%20Style/badge.svg)](https://github.com/Nall-chan/AlarmReceiverSender/actions)
[![Run Tests](https://github.com/Nall-chan/AlarmReceiverSender/workflows/Run%20Tests/badge.svg)](https://github.com/Nall-chan/AlarmReceiverSender/actions)  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](#3-spenden)
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](#3-spenden)

# Symcon-Library: Alarm Receiver & Sender (SIA DC-09 / VdS 2465) <!-- omit in toc -->

Empfängt Meldungen von Alarmzentralen (Einbruchmeldeanlagen) und Übertragungsgeräten über IP, nach SIA DC-09 (SIA-DCS oder Contact ID) und nach VdS 2465 (auch VdS-SecurIP), schaltet über VdS 2465 die Schaltausgänge der Geräte und sendet eigene Meldungen nach SIA DC-09 an einen Empfänger.  

> [!WARNING]
> Diese Library ist in der Testphase. Getestet ist sie bisher mit einem Übertragungsgerät (SIA DC-09 mit Contact ID über TCP, unverschlüsselt und mit AES-128; VdS 2465 unverschlüsselt und mit AES-128; VdS-SecurIP) und mit Software-Gegenstellen.

## Inhaltsverzeichnis <!-- omit in toc -->

- [1. Funktionsumfang](#1-funktionsumfang)
  - [Vorbemerkungen](#vorbemerkungen)
    - [Zur Library](#zur-library)
    - [Zur Integration von Geräten](#zur-integration-von-geräten)
- [2. Voraussetzungen](#2-voraussetzungen)
- [3. Software-Installation](#3-software-installation)
- [4. Enthaltene Module](#4-enthaltene-module)
- [5. Anhang](#5-anhang)
  - [1. GUID der Module](#1-guid-der-module)
  - [2. Changelog](#2-changelog)
  - [3. Spenden](#3-spenden)
- [6. Lizenz](#6-lizenz)
- [7. Rechtliche Hinweise](#7-rechtliche-hinweise)

## 1. Funktionsumfang

* Empfang von Meldungen nach SIA DC-09 über einen Server Socket (TCP) oder UDP Socket, unverschlüsselt oder AES-verschlüsselt (128, 192 oder 256 Bit).  
* Quittieren der Meldungen (ACK), Abweisen unbekannter Konten (DUH) und Zeitabgleich bei falscher Uhrzeit der Alarmzentrale (NAK).  
* Auswertung der Nutzlast SIA-DCS und Contact ID (ADM-CID) mit Klartext zu jedem Code.  
* Empfangsstelle für Übertragungsgeräte nach VdS 2465 über TCP/IP: im bisherigen Stand (z. B. VdS 2465-S2, unverschlüsselt oder AES-128) und nach VdS-SecurIP (VdS 2465-2) mit Inbetriebnahme über einen INIT_KEY.  
* Über VdS 2465: Schalten der Schaltausgänge der Geräte (Fernschalten), Abfrage ihres Zustands und Auswertung eines angehängten Blockstatus (Meldelinien, Schaltausgänge, Akku und Netz).  
* Je Alarmzentrale (Konto) eine Instanz mit Zustand je Bereich, Alarm, Sabotage, Störung, Netzausfall, Akku, Zonen, letzter Meldung und Überwachung der Verbindung.  
* Konfigurator zum Anlegen der Instanzen für die Konten bzw. Geräte eines Empfängers.  
* Senden eigener Meldungen nach SIA DC-09 (SIA-DCS oder Contact ID) an einen Empfänger, per Aktion, per PHP-Befehl oder wenn eine Variable einen bestimmten Wert annimmt, mit Quittung, Wiederholungen, Lebenszeichen und zyklischer Testmeldung.  
* Senden eigener Meldungen nach VdS 2465 über TCP/IP an eine Empfangsstelle (bedarfsgesteuerte Verbindung, unverschlüsselt oder AES-128), auf dieselben Arten, mit Quittung, Wiederholungen, Lebenszeichen und zyklischer Testmeldung.  

### Vorbemerkungen

#### Zur Library

* Über SIA DC-09 kommen nur Meldungen, eine Steuerung ist nicht möglich. Über VdS 2465 lassen sich die Schaltausgänge schalten, die im Gerät dafür freigegeben sind. Scharf- und Unscharfschalten geht damit nur, wenn das Gerät dafür einen solchen Ausgang hat.  
* Der [DC09 Sender](DC09Sender/README.md) und der [VdS 2465 Sender](VdS2465Sender/README.md) sind keine zertifizierte Alarmübertragung nach EN 50136, der [VdS 2465 Empfänger](VdS2465Receiver/README.md) ist keine zertifizierte Alarmempfangsstelle.  
* Die Protokolle melden Ereignisse, keinen Zustand. Die Library leitet den Zustand aus den Ereignissen ab (z. B. Alarm und Rückstellung, Scharf und Unscharf). Bis die Alarmzentrale das erste passende Ereignis meldet, ist der Zustand unbekannt.  
* Zonen und Bereiche kommen als Nummern. Die Namen werden in der Instanz der Alarmzentrale gepflegt.  
* **Diese Library ersetzt keine Aufschaltung auf eine Notruf- und Serviceleitstelle.**  

#### Zur Integration von Geräten

* Die Alarmzentrale muss Meldungen nach SIA DC-09 über IP an einen frei einstellbaren Empfänger (IP-Adresse und Port von Symcon) senden können und dafür ein freies Empfängerziel haben.  
* In der Alarmzentrale werden eine Kontonummer (3 bis 16 Hex-Zeichen) und bei Bedarf ein AES-Schlüssel eingestellt. Beides wird im [DC09 Empfänger](DC09Receiver/README.md) eingetragen.  
* Für VdS 2465 baut das Gerät eine stehende Verbindung zu Symcon auf. Im [VdS 2465 Empfänger](VdS2465Receiver/README.md) werden die Identnummer und bei Bedarf Schlüsselnummer und AES-Schlüssel eingetragen, bei VdS-SecurIP der Identifikator; der Empfänger erzeugt dann den INIT_KEY für das Gerät.  
* Ohne Verschlüsselung lassen sich Meldungen fälschen. Verschlüsselung nutzen, wenn die Alarmzentrale sie anbietet, und den Port nur im lokalen Netz öffnen.  

## 2. Voraussetzungen

* Symcon ab Version 9.0  
* Alarmzentrale oder Übertragungsgerät mit SIA DC-09 oder VdS 2465 über IP  

## 3. Software-Installation

Über den Module Store in Symcon die Library „Alarmempfänger/Sender SIA, VdS“ (englisch „Alarm Receiver/Sender SIA, VdS“) hinzufügen.  

![Module Store](imgs/install.png)  

> [!NOTE]
> Solange die Library nur im Kanal Beta veröffentlicht ist, findet die Suche im Module Store sie nur mit dem vollständigen Namen „Alarmempfänger/Sender SIA, VdS“.

> [!TIP]
> Die Einrichtung mit dem Empfänger beginnen ([DC09 Empfänger](DC09Receiver/README.md) oder [VdS 2465 Empfänger](VdS2465Receiver/README.md)) und dort die Konten bzw. Geräte eintragen. Danach legt der [Alarmzentralen Konfigurator](AlarmPanelConfigurator/README.md) die Instanzen der Alarmzentralen an.  

## 4. Enthaltene Module

- __DC09 Empfänger__ ([Dokumentation](DC09Receiver/README.md))  
  Empfängt und quittiert die Meldungen aller Alarmzentralen nach SIA DC-09 an einem Port und verteilt sie an die Instanzen der Alarmzentralen.  

- __VdS 2465 Empfänger__ ([Dokumentation](VdS2465Receiver/README.md))  
  Empfangsstelle für Übertragungsgeräte nach VdS 2465 und VdS-SecurIP: fragt die Geräte ab, quittiert ihre Meldungen, verteilt sie an die Instanzen der Alarmzentralen und sendet Schaltbefehle.  

- __Alarmzentralen Konfigurator__ ([Dokumentation](AlarmPanelConfigurator/README.md))  
  Listet die Konten bzw. Geräte eines Empfängers und legt die Instanzen der Alarmzentralen an.  

- __Alarmzentrale__ ([Dokumentation](AlarmPanel/README.md))  
  Zustand einer Alarmzentrale (eines Kontos): Bereiche, Alarm, Sabotage, Störung, Zonen und letzte Meldung, über VdS 2465 auch schaltbare Ausgänge.  

- __DC09 Sender__ ([Dokumentation](DC09Sender/README.md))  
  Sendet Meldungen nach SIA DC-09 aus Symcon an einen Empfänger, per Aktion, per PHP-Befehl oder wenn eine Variable einen bestimmten Wert annimmt, auf Wunsch mit Lebenszeichen und zyklischer Testmeldung.  

- __VdS 2465 Sender__ ([Dokumentation](VdS2465Sender/README.md))  
  Sendet Meldungen nach VdS 2465 aus Symcon an eine Empfangsstelle, über eine eigene Verbindung je Meldung, per Aktion, per PHP-Befehl oder wenn eine Variable einen bestimmten Wert annimmt, auf Wunsch mit Lebenszeichen und zyklischer Testmeldung.  

## 5. Anhang

### 1. GUID der Module

| Modul | Typ | GUID |
| :---: | :---: | :---: |
| DC09 Receiver | Splitter | {73F91B7E-600E-42F5-9660-A164A93CFB85} |
| VdS 2465 Receiver | Splitter | {6C5F4FA6-7B7A-4553-AF25-50ED57D92D26} |
| Alarm Panel Configurator | Konfigurator | {5E0EA399-4F55-429F-811B-B85AD3A53F3F} |
| Alarm Panel | Gerät | {30C6F8B8-1772-478A-BCB6-D7345D30EA3D} |
| DC09 Sender | Gerät | {DC4672D7-CDF0-4579-AFED-A47F897A7831} |
| VdS 2465 Sender | Gerät | {529F64E9-80B5-481D-B71A-5DDB81A3A8E9} |

### 2. Changelog

**Version 0.90:**  

**Neue Module**  
- [VdS 2465 Sender](VdS2465Sender/README.md): sendet Meldungen nach VdS 2465 über TCP/IP an eine Empfangsstelle (bedarfsgesteuerte Verbindung, unverschlüsselt oder AES-128), per Aktion, per PHP-Befehl oder wenn eine Variable einen bestimmten Wert annimmt; auf Wunsch mit Lebenszeichen und zyklischer Testmeldung  

**Geändertes Verhalten**  
- VdS 2465: Die Meldungsart 55H (Systemstörung) setzt jetzt die Variable „Störung“ und wird mit der Rückstellung wieder aufgehoben.  
- VdS 2465: Weitere Meldungsarten haben einen eigenen Text statt des allgemeinen Textes ihres Blocks (14H, 15H, 25H bis 28H, 2FH, 3CH bis 3FH, Notruf 1 bis 4, 03H, 04H, 65H, 66H).  
- VdS 2465: Meldungsarten des firmenspezifischen Blocks 7xH erscheinen als „Herstellerspezifische Meldung“ zusammen mit dem Text des Geräts.  

**Version 0.04:**  

> [!IMPORTANT]
> Die Library heißt jetzt „Alarm Receiver & Sender (SIA DC-09 / VdS 2465)“.  
> Aus „DC09 Alarmzentrale“ wurde „Alarmzentrale“ (Modul „Alarm Panel“), aus „DC09 Konfigurator“ der „Alarmzentralen Konfigurator“ (Modul „Alarm Panel Configurator“). Vorhandene Instanzen bleiben mit Konfiguration und Variablen erhalten. Beide Module stehen unter „Instanz hinzufügen“ nicht mehr unter dem Hersteller „SIA“.  
> Die Empfänger legen im übergeordneten Server Socket die Einstellungen für SSL und das Protokollieren der Verbindungen fest.  

**Neue Module**  
- [VdS 2465 Empfänger](VdS2465Receiver/README.md): Empfangsstelle für Übertragungsgeräte nach VdS 2465 über TCP/IP, im bisherigen Stand (unverschlüsselt oder AES-128) und nach VdS-SecurIP mit Inbetriebnahme über einen INIT_KEY  

**Neue Funktionen und Aktionen**  
- [Alarmzentrale](AlarmPanel/README.md): wertet Meldungen nach VdS 2465 aus und arbeitet auch an einem VdS 2465 Empfänger  
- [Alarmzentrale](AlarmPanel/README.md): Schaltausgänge des Geräts schalten und abfragen (Fernschalten, nur VdS 2465) mit `ALARMPANEL_SwitchOutput`, `ALARMPANEL_RequestOutputState`, `ALARMPANEL_RequestOutputStates` und der Aktion „Zustand eines Ausgangs abfragen“; je Ausgang einstellbar als Impuls und mit eigenem Abstand der Abfrage  
- [Alarmzentrale](AlarmPanel/README.md): übernimmt aus einem angehängten Blockstatus (nur VdS 2465) den Zustand der Meldelinien, der Schaltausgänge sowie von Akku und Netz  
- [Alarmzentrale](AlarmPanel/README.md): Testcenter im Formular  
- [Alarmzentralen Konfigurator](AlarmPanelConfigurator/README.md): arbeitet auch an einem VdS 2465 Empfänger  

**Neue Statusvariablen**  
- [Alarmzentrale](AlarmPanel/README.md): je Schaltausgang der Liste eine schaltbare Variable  

**Geändertes Verhalten**  
- [Alarmzentrale](AlarmPanel/README.md): Lautet der Text der Alarmzentrale wie der eigene Klartext, wird er in „Letzte Meldung“ nicht mehr angehängt  

**Version 0.03:**  

**Neue Funktionen**  
- [Alarmzentrale](AlarmPanel/README.md): In den Experteneinstellungen lässt sich die Variable „Verifikationsdaten“ zuschalten. Sie zeigt die Zusatzdaten `V` der letzten Meldung, z. B. den Link zu einem Kamerabild  
- [Alarmzentrale](AlarmPanel/README.md): In den Experteneinstellungen lässt sich ein Skript für die eigene Auswertung eintragen. Es wird zu jedem Ereignis gestartet und erhält alle Felder der Meldung samt Zusatzdaten in `$_IPS`  

**Version 0.02:**  

**Neue Module**  
- [DC09 Sender](DC09Sender/README.md): sendet Meldungen nach SIA DC-09 (SIA-DCS oder Contact ID, TCP oder UDP, optional AES) an einen Empfänger, per Aktion, per PHP-Befehl oder wenn eine Variable einen bestimmten Wert annimmt; auf Wunsch mit Lebenszeichen und zyklischer Testmeldung  

**Geändertes Verhalten**  
- [Alarmzentrale](AlarmPanel/README.md): Die Texte der Contact-ID-Codes wurden mit einer Codeliste abgeglichen. Geänderte Texte: `121` „Bedrohungsalarm“, `159` „Temperatur zu niedrig“, `162` „Kohlenmonoxid-Alarm“  
- [Alarmzentrale](AlarmPanel/README.md): Weitere Contact-ID-Codes werden mit Klartext angezeigt (u. a. `168`, `169`, `314`, `316`, `358`, `394` und Codes ab `900`)  

**Version 0.01:**  

- Beta, erste Veröffentlichung  
- [DC09 Empfänger](DC09Receiver/README.md): empfängt Meldungen nach SIA DC-09 (SIA-DCS und Contact ID, TCP oder UDP, optional AES) und quittiert sie  
- [Alarmzentralen Konfigurator](AlarmPanelConfigurator/README.md): legt die Instanzen der Alarmzentralen an  
- [Alarmzentrale](AlarmPanel/README.md): Zustand, Alarme, Störungen und Zonen eines Kontos als Statusvariablen  

### 3. Spenden

Schenkungen als Unterstützung für den Autor werden hier akzeptiert:  

PayPal:  
[![PayPal.Me](https://img.shields.io/badge/PayPal-Me-lightblue.svg)](https://paypal.me/Nall4chan)  

Wunschliste:  
[![Wunschliste](https://img.shields.io/badge/Wunschliste-Amazon-ff69fb.svg)](https://www.amazon.de/hz/wishlist/ls/YU4AI9AQT9F?ref_=wl_share)  

## 6. Lizenz

[Custom NC-SA](LICENSE)

## 7. Rechtliche Hinweise

Diese Library steht in keiner Verbindung zur Security Industry Association (SIA), zur VdS Schadenverhütung GmbH oder zu Herstellern von Alarmzentralen und Übertragungsgeräten. Sie ist weder VdS-anerkannt noch zertifiziert. Marken gehören ihren jeweiligen Inhabern und werden nur zur Bezeichnung kompatibler Geräte und Protokolle verwendet.  

Die Kenntnisse über die Protokolle stammen aus frei verfügbaren Quellen, für VdS 2465 aus den frei erhältlichen Richtlinien und aus Tests mit einem Übertragungsgerät. Die Liste der SIA-DCS-Codes wurde mit dem Projekt [pysiaalarm](https://github.com/eavanvalkenburg/pysiaalarm) abgeglichen (MIT-Lizenz, Copyright (c) 2021 E.A. van Valkenburg), die Liste der Contact-ID-Codes mit einer frei verfügbaren Codeliste des Formats.  
