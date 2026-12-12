@.claude-rules/symcon-module-rules.md
@STATUS.md

# Diese Library: SIA DC-09

- Diese Library empfängt Meldungen von Alarmzentralen (Einbruchmeldeanlagen) nach ANSI/SIA DC-09 über IP in Symcon. Die Nutzlast ist SIA-DCS (2-Buchstaben-Codes) oder ADM-CID (Contact ID). Optional sendet sie selbst Meldungen nach DC-09 an einen Empfänger.
- Priorität hat der Empfänger (Splitter am Server Socket oder UDP Socket, ein Gerät je Konto). Der Sender ist optional und ausdrücklich keine zertifizierte Alarmübertragung nach EN 50136.
- Präfix der Instanz-Funktionen: `DC09`.
- Machbarkeitsbewertung, Protokolldetails und Quellen: @docs/Machbarkeit.md
- Quellen:
  - pysiaalarm (MIT, Python, Referenz zum Portieren und als Gegenstelle für Tests): `https://github.com/eavanvalkenburg/pysiaalarm`
  - Home Assistant Integration „SIA Alarm Systems“: `https://www.home-assistant.io/integrations/sia`
  - Offene Java-Bibliothek des SIA Intrusion Subcommittee (Senden und Empfangen): `https://www.securityindustry.org/2025/08/26/sia-releases-open-source-library-for-ansi-sia-dc-09-implementation/`
  - dc09-spt (Python, Sender, als Gegenstelle für Tests): `https://pypi.org/project/dc09-spt/`
