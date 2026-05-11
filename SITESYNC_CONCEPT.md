# SiteSync – Konzept

ProcessWire-Modul für branch-basiertes Deployment ganzer `/site/`-Verzeichnisse via GitHub. Schwestermodul zu [GitSync](https://github.com/frameless-at/gitsync), aber eigenständig.

---

## Vision

Entwickler ist unterwegs, sagt Claude Code per Smartphone „Ändere die Button-Farbe auf #aa22c7". Claude editiert `/site/templates/styles/main.css`, committet und pusht **auf einen Feature-Branch** (`claude/buttons-purple`). **Niemals direkt auf den deployten Branch.**

Der neue Commit erscheint im SiteSync-Admin in der Branches-Liste mit „updates available". Der Entwickler prüft auf GitHub den Diff. Wenn passt: ein Klick „Switch to claude/buttons-purple" → SiteSync deployt diesen Branch atomar ins `/site/`. Nächster Page-Refresh zeigt die neue Farbe.

Wenn etwas kaputt ist: zurück auf `live-stable` switchen. Site läuft sofort wieder.

**Kernidee: Push ≠ Deploy.** Claude erzeugt Vorschläge. Der Branch-Switch ist der bewusste Deploy-Akt. Branch-Protection auf `live-stable`/`main` (in GitHub konfiguriert) verhindert Direct-Push auf die deployte Linie.

---

## Scope

### Was das Modul tut
- Mappt **eine PW-Installation** auf **ein GitHub-Repo** (1:1, im Gegensatz zu GitSync n:n).
- Listet alle Branches des Repos im Admin – mit Status (active / updates available / behind).
- **Branch-Switch** = atomarer Deploy: aktuell aktiver Branch wird durch gewählten Branch ersetzt.
- Differenzialer Sync via Git-Blob-SHA-Vergleich (von GitSync übernommen).
- Webhook für Auto-Deploy bei Push auf den **aktiven** Branch.
- Pre/Post-Deploy-Hooks (Cache leeren, Modules-Refresh, optional Migrations).

### Was das Modul NICHT tut
- Keine DB-Migrationen. Felder/Templates-Definitionen liegen in der DB, nicht im Filesystem. Empfehlung: [RockMigrations](https://www.baumrock.com/en/processwire/modules/rockmigrations/) parallel nutzen, Migrations-Datei mitsynchen, Post-Hook führt sie aus.
- Kein Sync von `site/assets/` (Uploads, Cache, Sessions, Logs) – per Default ausgeschlossen.
- Kein Sync von `site/config.php` – Live-DB-Credentials bleiben unangetastet.
- Kein Git-Binary auf dem Server. Reine GitHub-REST-API (wie GitSync).

---

## Branch-Disziplin (Pflicht)

- **Aktiv deployter Branch** (z. B. `live-stable`) ist eine Schutzzone. Nur durch bewussten Switch oder Merge-via-PR änderbar.
- **Claude und andere Auto-Tools pushen IMMER auf Feature-Branches** (`claude/*`, `feature/*`, `staging`).
- **GitHub-Branch-Protection** auf `live-stable` und `main` ist Voraussetzung – kein Direct-Push, PR + Review erforderlich. SiteSync vertraut darauf.

### Empfohlene Repo-Struktur
```
main           ← kanonischer Entwicklungsbranch (PR-Target)
live-stable    ← aktuell deployt, geschützt
staging        ← Pre-Prod-Testbranch (optional eigenes SiteSync-Setup)
claude/*       ← Claude-generierte Vorschläge
feature/*      ← manuelle Feature-Branches
```

### Rollback-Strategie
- Jeder erfolgreich deployte Branch+Commit wird in der Switch-Historie protokolliert.
- „Rollback to previous" = One-Click-Switch auf vorherigen aktiven Branch+Commit.
- Optional: Snapshot-Backup vor jedem Switch (tar.gz von `/site/templates/` etc.) für Disaster-Recovery.

---

## Architektur

### Eigenständig, keine harte Dependency auf GitSync
- `'requires' => 'ProcessWire>=3.0.0'` – kein GitSync.
- Beide Module nebeneinander installierbar, ohne Konflikte.
- Eigener Webhook-Endpoint (`/sitesync-webhook/`), eigene Permission (`sitesync`), eigene Konfig.

### Optionaler GitSync-Token-Fallback (Soft-Integration)
SiteSync betreibt einen **eigenen** `github_token`. Da ein Anwender mit installiertem GitSync den gleichen Token oft schon dort hinterlegt hat, gibt es einen **opt-in** Fallback:

- Konfig-Feld `use_gitsync_token` (bool, default `false`).
- Wenn aktiviert UND `GitSync` ist installiert UND hat einen `github_token` → SiteSync verwendet diesen Token zur Laufzeit.
- Eigenes `github_token` bleibt vorhanden und bleibt Vorrang, sofern gesetzt; der Fallback greift nur, wenn das eigene Feld leer ist oder explizit deaktiviert wurde.
- UI im Konfig-Formular: Checkbox sichtbar nur, wenn GitSync installiert ist; sonst ein dezenter Hinweis. Im Admin-Banner („No GitHub token configured") wird der resolved Token herangezogen, nicht nur das eigene Feld.

Begründung: Eigenständigkeit bleibt der Default (Modul ohne GitSync uneingeschränkt nutzbar), aber bei Co-Installation wird die UX-Hürde „Token doppelt eintragen" vermieden. Die Soft-Dependency ist explizit, opt-in und auf Token-Lesen begrenzt — kein Code-Pfad in SiteSync verlangt GitSync zur Laufzeit.

### GitHub-Client
`SiteSyncGitHub.php` ist ein eigenständiger ~750-Zeilen-REST-Client. Eine echte Library-Extraktion (drittes Modul) wäre Overkill.

### Admin-UX/UI
- **Admin-Layout**: `MarkupAdminDataTable`-Struktur mit klaren Spalten-Patterns und Action-Links.
- **Branches-View**: Branch-Name, Last-Commit-SHA als Link, Datum, Status-Badge, Action-Button.
- **Status-Badges**: `#4CAF50` für „active", `#FF9800` für „updates available" und „not deployed", `#1565C0` mit Bolt-Icon für Webhook-aktiv.
- **Webhook-Credentials-Modal**: UIkit-Modal mit Payload URL + Secret, Copy-on-Click-Pattern.
- **Form-Pattern**: `InputfieldForm` + `InputfieldFieldset`, kollabierbar, Submit-Buttons mit fa-Icons.
- **Notice-Pattern**: `$this->message()` / `$this->warning()` / `$this->error()` mit `Notice::allowMarkup` wo nötig.
- **fa-Icons**: `fa-github`, `fa-code-fork`, `fa-download`, `fa-bolt`, `fa-check`, `fa-chain-broken`, `fa-undo`, `fa-history`.
- **CSRF + Permission**: CSRF-Token in versteckten Forms, dedizierte Permission `sitesync`, Markdown-Notices für fehlende Konfig.
- **Rate-Limit-Anzeige** unten auf jeder API-Seite.
- **Setup-Page** unter „Setup > SiteSync".

Konzept-spezifische UI-Eigenschaften:
- Hauptseite zeigt **eine Repo-Verbindung** statt einer Tabelle mit n Mappings.
- Action-Spalte enthält **„Switch"** (oder **„Sync now"** bei pendierenden Updates auf dem aktiven Branch).
- Zusätzliche **Switch-Historie** als zweite Tabelle unten („Recent deploys").
- Konfig-Sektion „Path Filters" mit Allowlist/Denylist-Editor.

---

## Datei-Struktur

```
SiteSync/
├── SiteSync.module.php        Process-Modul (Admin-UI + Switch-Logik)
├── SiteSyncConfig.php         Token, Webhook-Secret, Repo, Pfad-Filter, Hooks
├── SiteSyncGitHub.php         GitHub-REST-Client
├── SiteSyncDeploy.php         Atomic-Deploy-Engine (Staging-Dir, Lock, Snapshot)
├── SiteSync.js                Optional, falls AJAX-Branch-Refresh gebraucht wird
├── LICENSE                    MIT (wie GitSync)
└── README.md
```

---

## Konfig-Felder (`SiteSyncConfig.php`)

| Feld | Typ | Default | Zweck |
|---|---|---|---|
| `github_token` | text | `''` | GitHub Personal Access Token (fine-grained, read Contents). |
| `use_gitsync_token` | bool | `false` | Wenn aktiv und GitSync installiert: dessen `github_token` als Fallback verwenden, falls eigener leer. |
| `repo_url` | text | `''` | GitHub-Repo-URL (`https://github.com/owner/repo`). |
| `active_branch` | text | `''` | Aktuell deployter Branch. Wird durch Switch-Aktion gesetzt. |
| `webhook_secret` | text | `''` | HMAC-Secret für Webhook (auto-generiert beim Install). |
| `auto_deploy_on_push` | bool | `true` | Wenn `false`, ist Webhook nur Notification, jeder Deploy ist manueller Switch. |
| `protected_branches` | textarea | `live-stable\nmain\nproduction` | Branches, deren Switch eine Extra-Bestätigung braucht. |
| `path_allowlist` | textarea | (siehe unten) | Glob-Patterns relativ zu `/site/`. Nur diese werden synchronisiert. |
| `path_denylist` | textarea | (siehe unten) | Glob-Patterns. Werden IMMER ausgeschlossen, auch wenn allowlist matched. |
| `pre_deploy_hook` | text | `''` | Optional: PHP-File-Pfad (relativ zu `/site/`), wird vor Deploy ausgeführt. |
| `post_deploy_hook` | text | `''` | Optional: PHP-File-Pfad, wird nach Deploy ausgeführt (z. B. Migrations). |
| `enable_snapshots` | bool | `true` | Erstellt tar.gz von Templates/Modules vor jedem Switch. |
| `snapshot_retention` | int | `5` | Anzahl behaltener Snapshots. |

### Default-Allowlist
```
templates/**
modules/**
classes/**
ready.php
init.php
finished.php
*.php
```

### Default-Denylist (immer wirksam)
```
assets/**
config.php
config-*.php
install.php
.htaccess
sessions/**
logs/**
cache/**
backups/**
```

---

## Sync-Engine (`SiteSyncDeploy.php`)

### Tracked Sync (kein reiner Mirror)

SiteSync ist **kein** reiner Mirror, sondern führt ein per-Installation persistiertes Set „verwalteter Pfade" (`site/assets/cache/SiteSync/managed-files.json`). Format: assoziatives Mapping `{"path": "blob-sha", ...}`. Eine Datei zählt als verwaltet, sobald SiteSync sie aktiv geschrieben hat (in einem `toUpdate`-Schritt) **und** sie noch im jeweils aktuellen Branch vorhanden ist. Der gespeicherte SHA ist der Blob-SHA, mit dem SiteSync die Datei zuletzt geschrieben hat.

Konsequenzen für die Diff-Berechnung:

- `toUpdate` ist unverändert: Branch-Dateien, die lokal fehlen oder einen abweichenden Blob-SHA haben.
- `toDelete` umfasst nur Dateien, die (a) im verwalteten Set stehen, (b) lokal vorhanden sind und (c) nicht (mehr) im Branch sind. Dateien, die SiteSync nie selbst geschrieben hat — manuell vom Anwender angelegte Templates, durch den PW-Modul-Installer angelegte Module-Dateien, von Drittmodulen erzeugte Helfer — bleiben unangetastet.
- `conflicts` (nur in der Vorschau): Pfade in `toUpdate`, deren lokale SHA weder dem Branch-SHA noch dem im verwalteten Set gespeicherten SHA entspricht. Das signalisiert eine lokale Änderung an einer getrackten Datei, die der Deploy überschreiben würde — typischer Hotfix-Workflow, bei dem direkt auf dem Server editiert und nicht in den Branch gepusht wurde. Die Vorschau-Seite zeigt diese Pfade in einem gelben Warnpanel mit Aufforderung, die lokale Änderung erst zu pushen.
- Nach jedem erfolgreichen Deploy wird das Set neu geschrieben als „bisher verwaltete Pfade, die noch im Branch sind, plus neu geschriebene Pfade", jeweils mit dem aktuellen Branch-SHA. Aus dem Branch entfernte Pfade fallen damit ebenfalls aus dem Set.

Migrations-Verhalten: Bei der Einführung des Tracking-Sets existiert noch keine `managed-files.json`. Das Set startet leer (Clean Slate). Beim ersten Deploy nach Inkrafttreten löscht SiteSync deshalb nichts; alles vorher Vorhandene gilt als unverwaltet und bleibt bestehen. Erst Dateien, die SiteSync ab diesem Punkt aktiv schreibt, kommen in seine Verwaltung. Eine eventuell vorhandene Legacy-Datei im alten Listenformat (`["path", ...]`) wird kompatibel gelesen; bis das Set im neuen Format überschrieben wurde, ist die Konflikt-Erkennung für diese Einträge deaktiviert (keine SHA gespeichert).

### Atomic-Deploy-Algorithmus

```
1. Lock erwerben (file lock auf /site/assets/cache/SiteSync/.lock)
   → wenn vergeben: exit "deploy in progress"
2. Branch-Info + Tree-API → remote file map (path → blob SHA)
3. Path-Filter anwenden (allowlist + denylist + hardcoded protected)
4. Local file map bauen (gleicher SHA-Algo wie GitHub)
5. Diff bestimmen: toUpdate = remote-vs-local, toDelete = managed ∩ local − remote
6. Optional Snapshot: tar.gz von /site/templates/, /site/modules/, /site/classes/
7. Pre-Deploy-Hook ausführen (falls konfiguriert).
   Bricht der Hook ab (Datei nicht gefunden, Path-Traversal, Exception im Code), wird der Deploy
   sofort abgebrochen, BEVOR irgendetwas mutiert wurde. Snapshot bleibt liegen (Recovery-Schutz).
8. Atomic write:
   a) Geänderte Dateien zuerst nach /site/<path>.sitesync-tmp schreiben
   b) Wenn alle ok: rename() jedes tmp → endgültig (ist atomic auf POSIX)
   c) Bei Fehler: alle .sitesync-tmp löschen, abort
9. Löschungen ausführen (nur Pfade aus toDelete; allowlist/denylist greifen schon vorher)
10. Empty dirs aufräumen
11. PW caches: $modules->refresh(), $cache->maintenance()
12. Post-Deploy-Hook ausführen (falls konfiguriert).
    Anders als der Pre-Hook bricht ein Post-Hook-Fehler den Deploy NICHT ab — alle Mutationen sind
    bereits erfolgreich erfolgt. Der Fehler wird in `sitesync.txt` protokolliert; der Switch gilt
    als erfolgreich.
13. Switch-Historie aktualisieren (vorheriger Branch+Commit als rollback-target)
14. active_branch + last_commit_sha persistieren
15. managed-files.json schreiben: (previous_managed ∩ remoteFiles) ∪ paths(toUpdate)
16. Lock freigeben
```

### Differenzialer Sync
Eigene Sync-Engine in `SiteSyncDeploy::deploy()`:
- Operiert auf `/site/`.
- Pfad-Filter VOR dem Diff anwenden – nicht erlaubte Pfade landen weder in toUpdate noch in toDelete.
- Löschungen nur Dateien, die SiteSync früher selbst geschrieben hat (managed-files.json) UND nicht mehr im Branch sind. Unverwaltete lokale Dateien (manuell installierte Module, eigene Templates, von Drittmodulen erzeugte Dateien) bleiben unangetastet.
- Hardcoded geschützte Pfade sind immer ausgeschlossen, unabhängig von der User-Konfig. Aktuell:
  - PW-Bootstrap (`templates/admin.php`, `config.php`, `config-dev.php`, `.htaccess`, `install.php`).
  - Secret-tragende Dateien (`.env`, `.htpasswd`, sowie alles mit Dateinamens-Präfix `.env.` → `.env.local`, `.env.production`, …).
  - SiteSync selbst (`modules/SiteSync/`).
- Plausibilitätsprüfung (`guardDestructiveDeploy`): bricht ab, wenn ein Deploy 0 Updates aber ≥5 Löschungen ergibt oder mehr als 50 % der lokalen Dateien gelöscht würden — beides starke Indikatoren für eine Fehlkonfiguration.

### Rollback
- Switch-Historie speichert pro Deploy: timestamp, branch, commit-sha, snapshot-pfad.
- „Rollback" = Switch zurück auf vorherigen Branch+Commit (regulärer Deploy mit anderen Targets).
- „Restore from snapshot" (Notfall): tar.gz extrahieren, dann normaler Deploy als Sync-Punkt.

---

## Webhook-Flow

### Endpoint: `/sitesync-webhook/`
- Reagiert nur auf Pushes des **konfigurierten Repos**.
- **Auto-Deploy nur**, wenn `ref` == `active_branch` UND `auto_deploy_on_push == true`.
- Pushes auf andere Branches: HTTP 200 + Log + Notification (kein Deploy).

### Hold-back bei lokalen Konflikten
Vor jedem Auto-Deploy aus dem Webhook führt der Handler einen `previewDeploy()` aus und prüft das `conflicts`-Set (siehe Sync-Engine, „Tracked Sync"). Sobald mindestens ein Konflikt vorliegt — also eine getrackte Datei auf dem Server zwischen dem letzten Deploy und jetzt direkt geändert wurde — wird der Deploy **nicht** ausgeführt:

- HTTP 409 als Antwort an GitHub, JSON-Body enthält die Konflikt-Pfade.
- Log-Eintrag „Held back …: N tracked file(s) modified locally".
- Persistierter Konflikt-State in `webhook_held_back` (Zeitstempel, Branch, Commit-SHA, Pfade).
- Im Admin: roter Hinweisbalken oben auf der Hauptseite mit Commit-Bezug, Branch-Name, betroffenen Pfaden (im aufklappbaren Tree) und Handlungsanweisung „Push your local changes to the branch, then click Sync now".
- `webhook_held_back` wird automatisch geleert, sobald entweder (a) ein manueller Deploy erfolgreich durchläuft oder (b) ein nachfolgender Webhook-Push den Konflikt-Check passiert und die Mutation erfolgreich ausführt — typischer Fall: der User pusht die lokale Änderung, GitHub liefert den nächsten Webhook, dieser läuft sauber.

Damit kann ein direkt auf dem Server angewandter Hotfix nicht unbemerkt durch einen späteren Push aus dem Repository überschrieben werden.

### Sicherheit
- HMAC-SHA256-Verifikation via `X-Hub-Signature-256`.
- HTTP 403 bei fehlender/ungültiger Signatur.
- Rate-Limit auf Modul-Ebene: max 1 Deploy / 30s pro Branch (verhindert Push-Storms).
- Pre-flight Konflikt-Check (siehe Hold-back oben) bricht den Deploy ab, bevor lokale Änderungen still überschrieben werden.

---

## Sicherheit

### Übernommen aus GitSync
- HMAC-Webhook-Verifikation.
- CSRF-Schutz auf allen state-changing Admin-Aktionen.
- Path-Traversal-Check (`..` und führendes `/` blockieren).
- Dedizierte Permission `sitesync`.
- Token in PW-Modul-Config (DB), nicht im Filesystem.

### Zusätzlich für SiteSync
- **Path-Allowlist/Denylist** – verhindert versehentliches Überschreiben von `config.php`, `assets/`, etc.
- **Lock-File** gegen parallele Webhook-Syncs.
- **Atomic Writes** via tmp+rename – kein Halbzustand bei laufenden Requests.
- **Snapshot vor Switch** – Disaster-Recovery wenn Sync kaputt geht.
- **Active-Branch-Schutz** – Push auf `protected_branches` triggert Warnung in Admin (auch wenn Switch initial konfiguriert wurde, signalisiert es ungewöhnliche Aktivität).

---

## Branch-Switch-Flow (Kernfeature)

### UI (1:1 GitSync-Branches-View)
Tabelle mit allen Branches, Spalten:
| Branch | Last Commit | Date | Status | Action |
|---|---|---|---|---|
| **live-stable** ✓ | `a3f2b1c` | 2026-04-28 14:32 | 🟢 active | (current) |
| claude/buttons-purple | `e8d9c0f` | 2026-04-28 16:01 | 🟠 not deployed | **Switch** |
| feature/footer-redesign | `b1a2c3d` | 2026-04-26 09:14 | 🟠 not deployed | **Switch** |

### Switch-Aktion
1. User klickt „Switch" → Confirm-Dialog mit Diff-Stats („27 files updated, 3 files deleted; snapshot will be created").
2. Bei `protected_branches`: zusätzliche Bestätigung („This is a protected branch. Continue?").
3. POST an `/admin/setup/sitesync/switch/` (CSRF-validiert).
4. `SiteSyncDeploy::deploy(targetBranch)` läuft.
5. Bei Erfolg: Redirect zu Branches-View, `$this->message("Switched to {branch}. Snapshot: {path}")`.
6. Bei Fehler: `$this->error()` mit Stack-Trace im Log.

### Switch-Historie (zweite Tabelle auf Hauptseite)
| Zeitpunkt | Von | Auf | Commit | Snapshot | Aktion |
|---|---|---|---|---|---|
| vor 2 Min | live-stable | claude/buttons-purple | `e8d9c0f` | snap-2026-04-28-1601.tar.gz | **Rollback** |

---

## Bekannte Limitierungen

1. **Datei ≠ Datenbank.** PW-Felder, Templates-Definitionen, Seitenbaum sind in der DB. SiteSync syncht nur Filesystem. Lösung: RockMigrations (oder ähnliches) parallel, Migration als File mitsyncen, Post-Hook führt sie aus.
2. **Tree-API-Limit** (100k Files). Bei normalen Sites kein Problem.
3. **Konkurrierende Pushes** während laufendem Deploy werden gequeued (Lock-File). Im Extremfall Race-Condition, akzeptabel.
4. **`assets/` divergiert** zwischen Dev und Prod (Uploads). Per Design ausgeschlossen.
5. **Self-Update** (SiteSync syncht sich selbst, falls in `site/modules/` liegt) funktioniert, kann aber Page-Reload erfordern (wie bei GitSync).

---

## MVP-Roadmap

### Phase 1 – Core (2 Tage)
- [ ] Modul-Skeleton mit `getModuleInfo`, Permission, Setup-Page-Mount.
- [ ] `SiteSyncGitHub.php` aus GitSync kopieren + umbenennen.
- [ ] Konfig-Page mit Token, Repo-URL, Webhook-Secret-Generierung.
- [ ] Hauptseite mit Repo-Status (1:1 GitSync-Stil).
- [ ] Branches-View (1:1 GitSync, Action: „Switch" statt „Sync").
- [ ] `SiteSyncDeploy::deploy()` ohne Atomic-Writes (erst mal direkt schreiben).
- [ ] Path-Allowlist/Denylist implementieren.

### Phase 2 – Safety (1–2 Tage)
- [ ] Atomic Writes via tmp+rename.
- [ ] Lock-File.
- [ ] Snapshot vor Switch + Retention.
- [ ] Switch-Historie + Rollback-Action.

### Phase 3 – Webhook (1 Tag)
- [ ] Webhook-Endpoint (`/sitesync-webhook/`).
- [ ] `auto_deploy_on_push` Logik.
- [ ] Webhook-Credentials-Modal.

### Phase 4 – Hooks & Polish (1 Tag) — **erledigt** (Screenshots offen)
- [x] Pre/Post-Deploy-Hooks (inkl. Exception-Handling laut Phase-5-Trio I).
- [x] Rate-Limit-Anzeige (Fuß der Hauptseite).
- [x] README.
- [ ] Screenshots (manueller Schritt, kein Code).

### Phase 5 – Resilience & Polish — **erledigt**

Aus dem Fallstrick-Review identifizierte Punkte mittlerer Priorität — kein akuter Bug, aber Verbesserungen, die das Modul in Randfällen sauberer verhalten lassen.

**B. SHA-Pinning beim Confirm-Switch — erledigt**

`previewDeploy()` ermittelte das Branch-HEAD, der User klickte „Confirm", `deploy()` fragte das HEAD nochmal ab. Bei zwischenzeitlichem Push deployte SiteSync eine andere Version als die in der Vorschau gezeigte.

- Vorschau-POST trägt ein verstecktes `preview_sha`-Feld (40-stelliger Hex-String).
- `___executeSwitch` validiert das Format und übergibt den SHA als dritten Parameter an `deploy($branch, 'manual', $previewSha)` (Mechanismus existierte bereits für Rollbacks).

**C. Lokale Symlinks erkennen und überspringen — erledigt**

- `buildLocalFileMap` prüft `is_link($fullPath)` und überspringt Symlinks komplett — sie tauchen weder in `localFiles` noch in `toUpdate`/`toDelete` auf.
- Zusätzlich Sicherheitsschutz in der atomic-write-Schleife: vor jedem `rename()` wird `is_link($entry['final'])` geprüft. Würde der Rename einen Symlink durch eine reguläre Datei ersetzen, bricht der Deploy mit klarer Fehlermeldung ab.

**D. Symlinks im Repository-Tree — erledigt**

- `SiteSyncGitHub::getTree` und `getTreeByCommit` mappen jetzt das `mode`-Feld mit.
- `SiteSyncDeploy::deploy()` und `previewDeploy()` überspringen Einträge mit `mode === "120000"` (git-Symlinks). Geloggt in `sitesync.txt`. Zweite Iteration (tatsächlich Symlinks anlegen) bleibt für später; bisherige Iteration verhindert das fehlerhafte Schreiben des Symlink-Ziels als regulären Dateiinhalt.

**F. `managedFiles` nach Snapshot-Restore rekonstruieren — erledigt**

- Während `restoreSnapshot()` wird parallel zur Datei-Wiederherstellung ein neues `managedFiles`-Set aufgebaut: pro extrahierter Datei wird der git-blob-SHA des Snapshot-Inhalts berechnet und unter dem relativen Pfad eingetragen.
- Nach erfolgreichem Restore wird `managed-files.json` mit diesem Set überschrieben (via `saveManagedFiles([], $newManaged, $newManaged)`).
- Effekt: die nächste Vorschau zeigt nach Restore wieder klare Zustände, kein False-Positive-Konflikt.

**G. Klare GitHub-Auth-Fehlermeldung — erledigt**

- `SiteSyncGitHub::apiRequest` differenziert HTTP 401 und HTTP 403 separat.
- 401 → „GitHub authentication failed (HTTP 401). The Personal Access Token in Setup → SiteSync → Settings is invalid, expired, or revoked. Generate a fresh fine-grained token with 'Contents: read' access to the configured repository and paste it into the token field."
- 403 (nicht Rate-Limit) → „GitHub returned 403 Forbidden. The configured token does not have permission for this operation. Check that the token grants 'Contents: read' access to the configured repository."
- 403 mit Rate-Limit-Erschöpfung bleibt wie bisher mit Reset-Time-Anzeige.

**Deferred UX — erledigt**

- Im `SiteSyncConfig` wird, sobald GitSync installiert ist, ein `InputfieldMarkup` mit einem kleinen Inline-JS-Snippet zur GitHub-Connection-Fieldset hinzugefügt. Das Snippet lauscht auf `input`-Events des Token-Felds und togglet die Sichtbarkeit der `Inputfield_use_gitsync_token`-Wrapper. Damit ist die fehlende Richtung (Token befüllt → Checkbox aus) abgedeckt, ohne dass PW-`showIf` für Password-Inputs zuverlässig auswerten muss.

**Abgegrenzt (nicht in dieser Phase)**

- **E.** Datei-Encoding/Zeilenende-Drift erzeugt False-Positive-Konflikte. Nicht zuverlässig technisch lösbar; gehört in eine README-Notiz zu User-Disziplin.
- **H.** `repo_url`-Wechsel führt zu Massen-Deletes. `guardDestructiveDeploy` fängt das ab; zusätzliche UX-Warnung wäre Komfort, kein Korrektheitsproblem.
- **J.** Riesendateien (>50 MB) sprengen PHP-Memory. Stream-basierte Verarbeitung wäre größerer Umbau und betrifft Edge-Cases.
- **L.** Branch-Protection-Hinweis im Admin. Konzeptionell Vorbedingung des Anwenders, nicht Aufgabe von SiteSync.

---

## Kickoff-Prompt für neue Session

Wenn du in einer neuen Session in diesem Repo loslegst, gib Claude folgenden Prompt:

```
Wir bauen SiteSync, ein ProcessWire-Modul für branch-basiertes Deployment
ganzer /site/-Verzeichnisse via GitHub. Konzept liegt in SITESYNC_CONCEPT.md.

WICHTIG:
- Pushes von Auto-Tools (Claude) gehen IMMER auf Feature-Branches
  (claude/<task> oder feature/<name>), NIEMALS direkt auf den aktiv
  deployten Branch (live-stable/main).
- Branch-Protection auf live-stable/main ist Voraussetzung.
- Path-Denylist (assets/, config.php, etc.) ist NICHT optional.
- Hardcoded geschützte Pfade (modules/SiteSync/, templates/admin.php, …)
  sind im Deploy-Pfad fest verdrahtet und nicht durch User-Konfig
  überschreibbar.
```

---

## Lizenz

MIT.
