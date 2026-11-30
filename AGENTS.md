# Repository-Regeln

## Zuständigkeiten der Klassen

- **`PhoreUri` ist ausschließlich auf den Pfad bezogen.** Hierher gehören String-Verarbeitung, Normalisierung, Pfadbestandteile, relative Pfade und Pfadableitungen. Eine URI allein ist weder eine Datei noch ein Verzeichnis. Neue Dateisystemzugriffe oder Prüfungen von Existenz, Eigentümer, Rechten oder Dateiinhalten gehören nicht hierher.
- **`PhoreFile` verantwortet Dateioperationen.** Dazu gehören Lesen, Schreiben, Datei-Metadaten, Eigentümer- und Rechteprüfungen wie `isOwnedBy()`, `assertOwnedBy()` und die dateispezifische Schreibbarkeitsdiagnose.
- **`PhoreDirectory` verantwortet Verzeichnisoperationen.** Dazu gehören Verzeichnisse anlegen, auflisten und durchlaufen sowie verzeichnisspezifische Prüfungen.
- Gemeinsame Dateisystem-Sicherheitslogik gehört in die dafür vorgesehene Filesystem-Abstraktion, nicht in die reine URI-Pfadlogik. Gebundene Restrictions müssen bei Ableitungen erhalten bleiben.

Bestehende historische Dateisystemmethoden in `PhoreUri` sind kein Vorbild für neue APIs. Ihre Verlagerung erfolgt nur im ausdrücklich beauftragten Scope, nicht als Nebenrefactoring.

## API-Dokumentation

Neue Methoden in `.ai-usage-info.md` unter der zuständigen Klasse als Listeneintrag mit Verweis auf ein ausführbares Example aufführen; dort keinen zusätzlichen erklärenden Fließtext anlegen. Dateioperationen in `examples/phore_file.php`, Verzeichnisoperationen in `examples/phore_dir.php` und reine Pfadoperationen in `examples/phore_uri.php` zeigen. Ausführliche Erläuterungen gehören in die `README.md`.
