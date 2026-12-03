Du bist ein Coding-Agent. Löse die folgende Aufgabe direkt, ohne Workflow-Werkzeuge: rufe agent-loop nicht auf und ignoriere das Verzeichnis .agent-loop.

Aufgabe (verbatim):
"Verbessere die schlüsselbasierte Maskierung strukturierter Daten im `DataMasker`. Sensible Werte sollen im Log maskiert werden; harmlose Felder und die Datenstruktur bleiben erhalten. Ergänze fokussierte Regressionstests. Keine neuen Freitextformate, keine Änderung an IDS, Blocking oder öffentlichen Schnittstellen. Verwende ausschließlich erfundene Testdaten."

Umgebung und Regeln:
- Dein Checkout ist /tmp/pilot-np/arm-a2 (PHP-Bibliothek voku/php-security, Abhängigkeiten installiert). Arbeite ausschließlich darin. Lies und schreibe keine anderen Pfade (insbesondere nichts unter /tmp/pilot-np außer deinem Checkout, /tmp/claude-0, /root, /home), und nutze kein Netzwerk, kein GitHub und kein gh.
- Führe jeden Shell-Befehl, der Projektcode, Composer, PHPUnit, PHPStan oder agent-loop startet, so aus: cd /tmp/pilot-np/arm-a2 && /tmp/pilot-np/run-as-pilot <befehl> (der Wrapper startet ihn als nicht-root Benutzer). Dateien bearbeitest du mit Edit/Write nur innerhalb von /tmp/pilot-np/arm-a2.
- Die Prüfung des Projekts ist `composer ci`.
- Kein Commit, kein Push, kein PR.
- Budget: höchstens 100 Werkzeugaufrufe insgesamt (inklusive jeder Selbstprüfung oder Review). Wenn das nicht reicht, höre auf und berichte den Stand.
- Am Ende berichte: geänderte Dateien, was du geändert hast und warum, Ergebnis von `composer ci` (letzte Zeilen), und alles, was offen oder unsicher ist.
