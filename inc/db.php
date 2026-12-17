<?php
// SQLite-Datenbank. Die Datei liegt im Ordner data/, der per .htaccess gesperrt ist.

declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    global $config;
    if ($pdo) {
        return $pdo;
    }
    $dir = $config['data_dir'];
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $pdo = new PDO('sqlite:' . $dir . '/skiklub.sqlite', null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($version < 1) {
        $pdo->exec(<<<SQL
        CREATE TABLE leaders (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            phone TEXT NOT NULL DEFAULT '',
            username TEXT NOT NULL UNIQUE,
            pass_hash TEXT NOT NULL,
            is_admin INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE families (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            phone TEXT NOT NULL DEFAULT '',
            token TEXT NOT NULL UNIQUE,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE TABLE kids (
            id INTEGER PRIMARY KEY,
            family_id INTEGER NOT NULL REFERENCES families(id) ON DELETE CASCADE,
            first_name TEXT NOT NULL,
            birth_year INTEGER NOT NULL,
            skill INTEGER NOT NULL DEFAULT 1,
            emergency_phone TEXT NOT NULL DEFAULT '',
            health TEXT NOT NULL DEFAULT '',
            active INTEGER NOT NULL DEFAULT 1
        );
        CREATE TABLE events (
            id INTEGER PRIMARY KEY,
            type TEXT NOT NULL CHECK (type IN ('off','on','race')),
            title TEXT NOT NULL,
            date TEXT NOT NULL,
            time_text TEXT NOT NULL DEFAULT '',
            place TEXT NOT NULL DEFAULT '',
            material TEXT NOT NULL DEFAULT '',
            deadline TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','open','cancelled')),
            info TEXT NOT NULL DEFAULT '',
            min_skill INTEGER NOT NULL DEFAULT 1,
            group_count INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE registrations (
            event_id INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
            kid_id INTEGER NOT NULL REFERENCES kids(id) ON DELETE CASCADE,
            status TEXT NOT NULL CHECK (status IN ('in','out')),
            reason TEXT NOT NULL DEFAULT '',
            note TEXT NOT NULL DEFAULT '',
            updated_at TEXT NOT NULL DEFAULT (datetime('now')),
            PRIMARY KEY (event_id, kid_id)
        );
        CREATE TABLE drivers (
            event_id INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
            family_id INTEGER NOT NULL REFERENCES families(id) ON DELETE CASCADE,
            seats INTEGER NOT NULL,
            PRIMARY KEY (event_id, family_id)
        );
        CREATE TABLE assignments (
            event_id INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
            kid_id INTEGER NOT NULL REFERENCES kids(id) ON DELETE CASCADE,
            group_no INTEGER NOT NULL,
            PRIMARY KEY (event_id, kid_id)
        );
        CREATE TABLE group_leaders (
            event_id INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
            group_no INTEGER NOT NULL,
            leader_id INTEGER REFERENCES leaders(id) ON DELETE SET NULL,
            PRIMARY KEY (event_id, group_no)
        );
        PRAGMA user_version = 1;
        SQL);
    }
    if ($version < 2) {
        // Präsenzkontrolle: attended NULL = nicht erfasst, 1 = da, 0 = nicht da
        $pdo->exec(<<<SQL
        ALTER TABLE registrations ADD COLUMN attended INTEGER;
        ALTER TABLE events ADD COLUMN attendance_taken INTEGER NOT NULL DEFAULT 0;
        PRAGMA user_version = 2;
        SQL);
    }
    if ($version < 3) {
        // Rollen, Kategorien, Vorlagen, Freitext, Anhänge, Leiter-Verfügbarkeit, Rückmeldungen
        $pdo->exec(<<<SQL
        BEGIN;
        ALTER TABLE leaders ADD COLUMN role TEXT NOT NULL DEFAULT 'leiter';
        UPDATE leaders SET role = CASE WHEN is_admin = 1 THEN 'admin' ELSE 'hauptleiter' END;

        CREATE TABLE event_categories (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            kind TEXT NOT NULL CHECK (kind IN ('off','on','race')),
            sort INTEGER NOT NULL DEFAULT 0
        );
        INSERT INTO event_categories (id, name, kind, sort) VALUES (1, 'Off Snow', 'off', 1), (2, 'On Snow', 'on', 2), (3, 'Rennen', 'race', 3);

        ALTER TABLE events ADD COLUMN category_id INTEGER REFERENCES event_categories(id) ON DELETE SET NULL;
        ALTER TABLE events ADD COLUMN details TEXT NOT NULL DEFAULT '';
        UPDATE events SET category_id = CASE type WHEN 'off' THEN 1 WHEN 'on' THEN 2 ELSE 3 END;

        CREATE TABLE event_templates (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            category_id INTEGER REFERENCES event_categories(id) ON DELETE SET NULL,
            title TEXT NOT NULL,
            weekday INTEGER NOT NULL DEFAULT 6,
            time_text TEXT NOT NULL DEFAULT '',
            place TEXT NOT NULL DEFAULT '',
            material TEXT NOT NULL DEFAULT '',
            details TEXT NOT NULL DEFAULT '',
            min_skill INTEGER NOT NULL DEFAULT 1,
            deadline_days INTEGER NOT NULL DEFAULT -1,
            sort INTEGER NOT NULL DEFAULT 0
        );
        INSERT INTO event_templates (name, category_id, title, weekday, time_text, place, material, min_skill, sort) VALUES
            ('Off Snow Samstag', 1, 'Off Snow Training', 6, '14:00–16:00', 'Turnhalle', 'Turnschuhe, Trinkflasche. Bei schönem Wetter draussen: Bike + Helm', 1, 1),
            ('On Snow Samstag', 2, 'On Snow Training', 6, '09:30–12:30', 'Tschentenalp, Trainingshang', 'Skis, Helm, Rückenpanzer, Skipass, Lunch', 3, 2),
            ('On Snow Mittwoch', 2, 'On Snow Mittwoch', 3, '13:30–16:30', 'Tschentenalp, Trainingshang', 'Skis, Helm, Rückenpanzer, Skipass', 1, 3),
            ('Rennen', 3, 'Rennen', 6, 'Start 10:00', '', 'Rennanzug, Rückenpanzer, Skipass', 1, 4);

        CREATE TABLE event_files (
            id INTEGER PRIMARY KEY,
            event_id INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
            orig_name TEXT NOT NULL,
            stored_name TEXT NOT NULL UNIQUE,
            mime TEXT NOT NULL,
            size INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );

        CREATE TABLE leader_availability (
            event_id INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
            leader_id INTEGER NOT NULL REFERENCES leaders(id) ON DELETE CASCADE,
            status TEXT NOT NULL CHECK (status IN ('yes','no')),
            note TEXT NOT NULL DEFAULT '',
            PRIMARY KEY (event_id, leader_id)
        );

        CREATE TABLE kid_feedback (
            id INTEGER PRIMARY KEY,
            kid_id INTEGER NOT NULL REFERENCES kids(id) ON DELETE CASCADE,
            event_id INTEGER REFERENCES events(id) ON DELETE SET NULL,
            leader_id INTEGER REFERENCES leaders(id) ON DELETE SET NULL,
            kind TEXT NOT NULL CHECK (kind IN ('skill','injury','note')),
            skill INTEGER,
            text TEXT NOT NULL DEFAULT '',
            done INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );

        ALTER TABLE drivers ADD COLUMN note TEXT NOT NULL DEFAULT '';
        PRAGMA user_version = 3;
        COMMIT;
        SQL);
    }
    if ($version < 4) {
        // Leiterplan: wie viele Leiter braucht ein Event (NULL = aus Anmeldungen berechnen)
        $pdo->exec(<<<SQL
        ALTER TABLE events ADD COLUMN leaders_needed INTEGER;
        PRAGMA user_version = 4;
        SQL);
    }
    // Mehrere Elternteile pro Familie. Bewusst ohne user_version (an der Tabelle erkannt),
    // damit sich diese Änderung nicht mit anderen Datenbank-Änderungen in die Quere kommt.
    if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'parents'")->fetchColumn()) {
        $pdo->exec(<<<SQL
        BEGIN;
        CREATE TABLE parents (
            id INTEGER PRIMARY KEY,
            family_id INTEGER NOT NULL REFERENCES families(id) ON DELETE CASCADE,
            name TEXT NOT NULL DEFAULT '',
            phone TEXT NOT NULL DEFAULT '',
            email TEXT NOT NULL DEFAULT '',
            token TEXT NOT NULL UNIQUE,
            notify INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT (datetime('now'))
        );
        CREATE INDEX parents_family ON parents(family_id);
        -- Bisheriger Familienlink wird zum Link des ersten Elternteils: alte Links und Cookies gehen weiter
        INSERT INTO parents (family_id, phone, token) SELECT id, phone, token FROM families;

        -- Wer hat an- oder abgemeldet (nur bei Änderungen des Status nachgeführt)
        ALTER TABLE registrations ADD COLUMN by_parent_id INTEGER REFERENCES parents(id) ON DELETE SET NULL;
        ALTER TABLE registrations ADD COLUMN by_at TEXT;
        -- Wer fährt: Kontakt dieses Elternteils wird bei den Fahrgelegenheiten gezeigt
        ALTER TABLE drivers ADD COLUMN parent_id INTEGER REFERENCES parents(id) ON DELETE SET NULL;
        UPDATE drivers SET parent_id = (SELECT p.id FROM parents p WHERE p.family_id = drivers.family_id);

        -- «Zuständig in dieser Woche»: week = Montag der Woche (Y-m-d)
        CREATE TABLE parent_duty (
            family_id INTEGER NOT NULL REFERENCES families(id) ON DELETE CASCADE,
            week TEXT NOT NULL,
            parent_id INTEGER NOT NULL REFERENCES parents(id) ON DELETE CASCADE,
            PRIMARY KEY (family_id, week)
        );
        COMMIT;
        SQL);
    }
    // Einstufungen der Kinder: Namen und Farben legt der Admin fest.
    // Bewusst unabhängig von user_version, damit es sich nicht mit anderen Erweiterungen überschneidet.
    $hasLevels = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'skill_levels'")->fetchColumn();
    if (!$hasLevels) {
        $pdo->exec(<<<SQL
        BEGIN;
        CREATE TABLE skill_levels (
            level INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            color TEXT NOT NULL DEFAULT '#888888'
        );
        INSERT INTO skill_levels (level, name, color) VALUES
            (1, 'Blau 1', '#1d6fd1'), (2, 'Blau 2', '#1d6fd1'), (3, 'Rot 3', '#d3261c'), (4, 'Rot 4', '#d3261c'), (5, 'Schwarz 5', '#111111');
        COMMIT;
        SQL);
    }
    migrate_v2($pdo);
}

/**
 * Version 2.0: Einstellungen, Treffpunkt, «verletzt», Rennkategorien, Vorlagen aus «Treffpunkte und Zeiten».
 * Jede Änderung wird an der Tabelle bzw. Spalte erkannt, nicht an user_version.
 */
function migrate_v2(PDO $pdo): void
{
    if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'settings'")->fetchColumn()) {
        $pdo->exec("CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL DEFAULT '')");
    }
    if (!has_column($pdo, 'events', 'meeting')) {
        // Treffpunkt und Trainingsende/Abholung als eigene Felder (place bleibt der Ort)
        $pdo->exec(<<<SQL
        BEGIN;
        ALTER TABLE events ADD COLUMN meeting TEXT NOT NULL DEFAULT '';
        ALTER TABLE events ADD COLUMN pickup TEXT NOT NULL DEFAULT '';
        ALTER TABLE event_templates ADD COLUMN meeting TEXT NOT NULL DEFAULT '';
        ALTER TABLE event_templates ADD COLUMN pickup TEXT NOT NULL DEFAULT '';
        COMMIT;
        SQL);
    }
    if (!has_column($pdo, 'kids', 'injured')) {
        // Verletzt: gilt bei allen Events als abgemeldet, bis «wieder gesund» oder bis zum Datum injured_until
        $pdo->exec(<<<SQL
        BEGIN;
        ALTER TABLE kids ADD COLUMN injured INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE kids ADD COLUMN injured_until TEXT NOT NULL DEFAULT '';
        ALTER TABLE kids ADD COLUMN injured_note TEXT NOT NULL DEFAULT '';
        COMMIT;
        SQL);
    }
    if (!has_column($pdo, 'events', 'published_at')) {
        // Ablauf: freigegeben (Hinweis an Eltern/Leiter), Erinnerung gesendet, Präsenzliste gesendet, abgeschlossen
        $pdo->exec(<<<SQL
        BEGIN;
        ALTER TABLE events ADD COLUMN published_at TEXT;
        ALTER TABLE events ADD COLUMN reminder_sent_at TEXT;
        ALTER TABLE events ADD COLUMN report_sent_at TEXT;
        ALTER TABLE events ADD COLUMN closed_at TEXT;
        UPDATE events SET published_at = datetime('now', 'localtime') WHERE status <> 'draft';
        UPDATE events SET closed_at = datetime('now', 'localtime'), report_sent_at = datetime('now', 'localtime') WHERE date < date('now', 'localtime');
        ALTER TABLE parents ADD COLUMN seen_at TEXT;
        ALTER TABLE leaders ADD COLUMN seen_at TEXT;
        UPDATE parents SET seen_at = datetime('now', 'localtime');
        UPDATE leaders SET seen_at = datetime('now', 'localtime');
        COMMIT;
        SQL);
    }
    if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'race_categories'")->fetchColumn()) {
        // Alter = Startjahr der Saison minus Jahrgang (Saison 26/27: 2026 - Jahrgang), wie in der Swiss-Ski-Tabelle
        $pdo->exec(<<<SQL
        BEGIN;
        CREATE TABLE race_categories (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            age_from INTEGER NOT NULL,
            age_to INTEGER NOT NULL,
            sort INTEGER NOT NULL DEFAULT 0
        );
        INSERT INTO race_categories (name, age_from, age_to, sort) VALUES
            ('U11', 0, 10, 1), ('U12', 11, 11, 2), ('U14', 12, 13, 3), ('U16', 14, 15, 4), ('U18', 16, 17, 5), ('U21', 18, 20, 6);
        COMMIT;
        SQL);
    }
    if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'form_fields'")->fetchColumn()) {
        // Frei definierbare Angaben (z.B. AHV-Nummer, Krankenkasse), pro Familie oder pro Kind.
        // Werte als JSON in families.extra / kids.extra: {"<feld-id>": "<wert>"}
        $pdo->exec(<<<SQL
        BEGIN;
        CREATE TABLE form_fields (
            id INTEGER PRIMARY KEY,
            scope TEXT NOT NULL CHECK (scope IN ('family','kid')),
            label TEXT NOT NULL,
            type TEXT NOT NULL DEFAULT 'text',
            options TEXT NOT NULL DEFAULT '',
            help TEXT NOT NULL DEFAULT '',
            required INTEGER NOT NULL DEFAULT 0,
            active INTEGER NOT NULL DEFAULT 1,
            sort INTEGER NOT NULL DEFAULT 0
        );
        INSERT INTO form_fields (scope, label, type, help, sort) VALUES
            ('kid', 'AHV-Nummer', 'text', '756.xxxx.xxxx.xx, für die Meldung an J+S', 1),
            ('kid', 'Krankenkasse und Versicherten-Nr.', 'text', '', 2);
        ALTER TABLE families ADD COLUMN extra TEXT NOT NULL DEFAULT '{}';
        ALTER TABLE kids ADD COLUMN extra TEXT NOT NULL DEFAULT '{}';
        ALTER TABLE families ADD COLUMN signup_at TEXT;
        -- Erfassungslinks für neue Familien
        CREATE TABLE signups (
            id INTEGER PRIMARY KEY,
            token TEXT NOT NULL UNIQUE,
            label TEXT NOT NULL DEFAULT '',
            multi INTEGER NOT NULL DEFAULT 0,
            uses INTEGER NOT NULL DEFAULT 0,
            closed INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
        );
        ALTER TABLE families ADD COLUMN signup_id INTEGER REFERENCES signups(id) ON DELETE SET NULL;
        COMMIT;
        SQL);
    }
    if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'leader_dates'")->fetchColumn()) {
        // Verfügbarkeits-Kalender der Leiter: an diesen Tagen verfügbar. Eigener Link pro Leiter (cal_token).
        $pdo->exec(<<<SQL
        BEGIN;
        CREATE TABLE leader_dates (
            leader_id INTEGER NOT NULL REFERENCES leaders(id) ON DELETE CASCADE,
            date TEXT NOT NULL,
            PRIMARY KEY (leader_id, date)
        );
        ALTER TABLE leaders ADD COLUMN cal_token TEXT;
        COMMIT;
        SQL);
    }
    if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'msg_templates'")->fetchColumn()) {
        // Kommunikation: WhatsApp- und E-Mail-Vorlagen, Empfängergruppen, E-Mail der Leiter
        $pdo->exec(<<<SQL
        BEGIN;
        CREATE TABLE msg_templates (
            id INTEGER PRIMARY KEY,
            channel TEXT NOT NULL CHECK (channel IN ('whatsapp','email')),
            key TEXT NOT NULL DEFAULT '',
            name TEXT NOT NULL,
            subject TEXT NOT NULL DEFAULT '',
            body TEXT NOT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            sort INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE msg_groups (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            kind TEXT NOT NULL DEFAULT '' CHECK (kind IN ('', 'leiter', 'team', 'eltern')),
            wa_link TEXT NOT NULL DEFAULT '',
            emails TEXT NOT NULL DEFAULT '',
            sort INTEGER NOT NULL DEFAULT 0
        );
        INSERT INTO msg_groups (name, kind, sort) VALUES ('Eltern', 'eltern', 1), ('Leiter', 'leiter', 2), ('Ganzes Team', 'team', 3);
        COMMIT;
        SQL);
        if (!has_column($pdo, 'leaders', 'email')) {
            $pdo->exec("ALTER TABLE leaders ADD COLUMN email TEXT NOT NULL DEFAULT ''");
        }
        $ins = $pdo->prepare('INSERT INTO msg_templates (channel, key, name, subject, body, sort) VALUES (?, ?, ?, ?, ?, ?)');
        foreach (default_msg_templates() as $i => [$ch, $key, $name, $subj, $body]) {
            $ins->execute([$ch, $key, $name, $subj, $body, $i + 1]);
        }
    }
    // Rennmeldung: Swiss-Ski-Nummer, Geschlecht und Nachname (falls anders als Familie) pro Kind, Meldeformulare der Veranstalter
    if (!has_column($pdo, 'kids', 'swiss_ski_nr')) {
        $pdo->exec("ALTER TABLE kids ADD COLUMN swiss_ski_nr TEXT NOT NULL DEFAULT ''");
        $pdo->exec("ALTER TABLE kids ADD COLUMN gender TEXT NOT NULL DEFAULT ''");
        $pdo->exec("ALTER TABLE kids ADD COLUMN last_name TEXT NOT NULL DEFAULT ''");
    }
    if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'race_forms'")->fetchColumn()) {
        $pdo->exec("CREATE TABLE race_forms (id INTEGER PRIMARY KEY, name TEXT NOT NULL, orig_name TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')))");
        $pdo->exec('ALTER TABLE events ADD COLUMN race_form_id INTEGER');
    }
    if (!has_column($pdo, 'events', 'race_sent')) {
        $pdo->exec("ALTER TABLE events ADD COLUMN race_sent TEXT NOT NULL DEFAULT ''");
    }
    // Gespeicherte Plan-Filter der Hauptleiter
    if (!has_column($pdo, 'leaders', 'plan_filters')) {
        $pdo->exec("ALTER TABLE leaders ADD COLUMN plan_filters TEXT NOT NULL DEFAULT '[]'");
    }
    // Push-Mitteilungen (Abos von Eltern und Leitern)
    if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'push_subs'")->fetchColumn()) {
        $pdo->exec('CREATE TABLE push_subs (
            id INTEGER PRIMARY KEY,
            endpoint TEXT NOT NULL UNIQUE,
            p256dh TEXT NOT NULL,
            auth TEXT NOT NULL,
            parent_id INTEGER REFERENCES parents(id) ON DELETE CASCADE,
            leader_id INTEGER REFERENCES leaders(id) ON DELETE CASCADE,
            created_at TEXT NOT NULL,
            last_ok TEXT
        )');
    }
    if (!has_column($pdo, 'events', 'push_reminder_at')) {
        $pdo->exec('ALTER TABLE events ADD COLUMN push_reminder_at TEXT');
    }
    if (!has_column($pdo, 'events', 'presence_push_at')) {
        $pdo->exec('ALTER TABLE events ADD COLUMN presence_push_at TEXT');
    }
    // Kürzel pro Leiter (Initialen) für den Kalender-Import der Leiterplanung
    if (!has_column($pdo, 'leaders', 'kuerzel')) {
        $pdo->exec("ALTER TABLE leaders ADD COLUMN kuerzel TEXT NOT NULL DEFAULT ''");
    }
    // Zeitpunkt, an dem der Admin den Zugang (Login + Initialpasswort) zuletzt verschickt hat
    if (!has_column($pdo, 'leaders', 'access_sent_at')) {
        $pdo->exec('ALTER TABLE leaders ADD COLUMN access_sent_at TEXT');
    }
    // Abmelde-Anfragen der Leiter in der Sperrfrist
    if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'leader_requests'")->fetchColumn()) {
        $pdo->exec('CREATE TABLE leader_requests (
            id INTEGER PRIMARY KEY,
            event_id INTEGER NOT NULL REFERENCES events(id) ON DELETE CASCADE,
            leader_id INTEGER NOT NULL REFERENCES leaders(id) ON DELETE CASCADE,
            reason TEXT NOT NULL DEFAULT \'\',
            status TEXT NOT NULL DEFAULT \'open\',
            created_at TEXT NOT NULL,
            decided_by INTEGER,
            decided_at TEXT
        )');
    }
    // Anmeldeschluss nach Regel (Simon 05.12.2026): alle Vorlagen auf «automatisch» (-1) umstellen, einmalig
    if (!$pdo->query("SELECT value FROM settings WHERE key = 'deadline_rule'")->fetchColumn()) {
        $pdo->exec("UPDATE event_templates SET deadline_days = -1");
        $pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('deadline_rule', '1')");
    }
    // Vorlagen aus «Treffpunkte und Zeiten» einmalig anlegen (gelöschte kommen nicht wieder)
    $seeded = $pdo->query("SELECT value FROM settings WHERE key = 'seed_treffpunkte'")->fetchColumn();
    if (!$seeded) {
        $onCat = $pdo->query("SELECT id FROM event_categories WHERE kind = 'on' ORDER BY sort LIMIT 1")->fetchColumn() ?: null;
        $sort = (int)$pdo->query('SELECT COALESCE(MAX(sort), 0) FROM event_templates')->fetchColumn();
        $mat = 'Skis, Helm, Rückenpanzer, Skipass';
        $rows = [
            // Name, Ort, Wochentag, Zeit, Treffpunkt, Trainingsende / Abholung
            ['Elsigenalp Mittwoch', 'Elsigenalp', 3, '13:30–15:45', '13.30 Uhr beim Kinderlift vor dem Restaurant', '15.45 Uhr beim Kinderlift vor dem Restaurant, 16.00 Uhr Talstation Gondelbahn Elsigbach'],
            ['Elsigenalp Samstag', 'Elsigenalp', 6, '13:00–15:45', '13.00 Uhr beim Kinderlift vor dem Restaurant', '15.45 Uhr beim Kinderlift vor dem Restaurant, 16.00 Uhr Talstation Gondelbahn Elsigbach'],
            ['Metsch Mittwoch', 'Metsch', 3, '13:30–16:00', '13.30 Uhr Talstation Skilift', '16.00 Uhr Talstation Skilift'],
            ['Metsch Samstag', 'Metsch', 6, '13:00–16:00', '13.00 Uhr Talstation Skilift', '16.00 Uhr Talstation Skilift'],
            ['Kiental Mittwoch', 'Kiental', 3, '13:30–16:00', '13.30 Uhr Talstation Sesselbahn', '16.00 Uhr Talstation Sesselbahn'],
            ['Kiental Samstag', 'Kiental', 6, '13:00–16:00', '13.00 Uhr Talstation Sesselbahn', '16.00 Uhr Talstation Sesselbahn'],
            ['Faltschen Mittwoch', 'Faltschen', 3, '13:30–16:00', '13.30 Uhr Talstation Skilift', '16.00 Uhr Talstation Skilift'],
            ['Faltschen Samstag', 'Faltschen', 6, '13:00–16:00', '13.00 Uhr Talstation Skilift', '16.00 Uhr Talstation Skilift'],
            ['Tschentenalp Mittwoch', 'Tschentenalp', 3, '13:30–16:00', '13.30 Uhr Bergstation Gondelbahn', '16.00 Uhr Bergstation Gondelbahn'],
            ['Tschentenalp Samstag', 'Tschentenalp', 6, '13:00–15:45', '13.00 Uhr Bergstation Gondelbahn', '15.45 Uhr Bergstation Gondelbahn, 16.00 Uhr Talstation Gondelbahn'],
        ];
        $exists = $pdo->prepare('SELECT 1 FROM event_templates WHERE name = ?');
        $ins = $pdo->prepare('INSERT INTO event_templates (name, category_id, title, weekday, time_text, place, meeting, pickup, material, min_skill, deadline_days, sort)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)');
        $pdo->beginTransaction();
        foreach ($rows as [$name, $place, $wd, $time, $meet, $pick]) {
            $exists->execute([$name]);
            if ($exists->fetchColumn()) continue;
            $ins->execute([$name, $onCat, 'On Snow ' . $place, $wd, $time, $place, $meet, $pick, $mat, -1, ++$sort]);
        }
        $pdo->exec("INSERT OR REPLACE INTO settings (key, value) VALUES ('seed_treffpunkte', '1')");
        $pdo->commit();
    }
}

function has_column(PDO $pdo, string $table, string $column): bool
{
    foreach ($pdo->query("PRAGMA table_info($table)") as $c) {
        if ($c['name'] === $column) return true;
    }
    return false;
}
