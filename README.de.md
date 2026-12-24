# ZeroMOUSE für IP-Symcon

Modul für die KI-Beuteerkennung **ZeroMOUSE** (Aufsatz für Mikrochip-Katzenklappen wie SureFlap sowie die ZeroMOUSE-Katzenklappe) über die Hersteller-Cloud.

> **Inoffiziell.** ZeroMOUSE veröffentlicht keine API. Das Modul nutzt die Cloud-Schnittstelle der App, wie sie die
> Home-Assistant-Integration [JoergWall/zeromouse-homeassistant](https://github.com/JoergWall/zeromouse-homeassistant) (MIT) nachgebaut hat.
> Nach Updates des Herstellers kann es ausfallen. Keine Verbindung zu ZeroMOUSE.

## Funktionen
- Online-Status, letztes Ereignis (Beute, ohne Beute, unklar, rausgegangen …) mit Bild, letzte Beute mit Bild
- Beute heute / diesen Monat, Durchgänge rein/raus heute, Liste der letzten Ereignisse in der Kachel
- Einstellungen (Kachel und Variablen): Beute-Sperre ein/aus, Verhalten bei unklarer Erkennung, Sperrzeit nach Beute; bei der ZeroMOUSE-Klappe auch Eingang/Ausgang
- Name der Katze: Katzenprofile der ZeroMOUSE-App, sonst aus **SureFlap Connect** (Katzen, die länger als 24 h draußen sind, werden nicht zugeordnet)
- **Meldungszentrale**: Beute (orange), offline (rot), wieder online (grün)
- **Infodurchsagen-Zentrale**: Durchsage bei Beute (in der Kachel schaltbar), optional bei offline
- Durchsage-Schnittstelle `ZMOUSE_GetAnnouncement` für die geplanten **Infodurchsagen**
- **Statistik** in der Kachel: Beute je Monat, nach Uhrzeit und je Katze
- **Push-Benachrichtigung** bei Beute (in der Kachel schaltbar) und optional bei offline; Tippen öffnet die Kachel mit dem Foto. Wahlweise über ein eigenes Push-Skript
- **Nachtmodus**: keine Durchsagen im eingestellten Zeitraum
- **SureFlap Connect**: optional nach Beute die Klappe für X Minuten auf „nur raus“, danach zurück auf den vorherigen Modus
- **Stromwächter**: schaltet die Stromversorgung der ZeroMOUSE sofort wieder ein (höchstens 5-mal pro Stunde), rote Meldung
- **Anmeldefehler** (z. B. Passwort in der App geändert): einmalig rote Meldung und Push, grüne Meldung sobald die Anmeldung wieder klappt (ab 1.3, abschaltbar)
- **Fotostreifen** in der Kachel: Fotos der letzten 5 Ereignisse, Antippen zeigt das Foto groß; auch Einträge der Ereignisliste mit Foto sind antippbar (ab 1.4)
- **Zeitraffer** in der Kachel: alle Fotos eines Ereignisses laufen nacheinander ab, das letzte bleibt länger stehen; Tippen hält an, über die Leiste lässt sich jedes Foto einzeln wählen (ab 1.5)
- Optional Skript bei Ereignissen (`EVENT` prey/offline/online/login_failed/login_ok, `TEXT`, `CAT`, `TIME`, `INSTANCE`)

## Voraussetzungen
- IP-Symcon ab 7.1, PHP-Erweiterung GMP (in Symcon enthalten)
- ZeroMOUSE-Konto ohne Zwei-Faktor-Anmeldung

## Einrichtung
1. Modul aus dem Module Store installieren, Instanz **ZeroMOUSE Beuteerkennung** anlegen.
2. E-Mail-Adresse und Passwort der ZeroMOUSE-App eintragen, optional SureFlap Connect, Meldungsliste und Durchsagen-Zentrale wählen.
3. Instanz in die Kachel-Visualisierung aufnehmen.

## Lizenz
CC BY-NC-SA 4.0 (siehe LICENSE). Das Cloud-Protokoll folgt JoergWall/zeromouse-homeassistant (MIT, Copyright (c) 2026 JoergWall).
