-- ════════════════════════════════════════════════════════════════
--  Datenbank "fahrzeugverwaltung" für MyEndPoint
-- ════════════════════════════════════════════════════════════════
--  Einspielen (XAMPP):
--    phpMyAdmin → Reiter "Importieren" → diese Datei wählen → "Importieren"
--    oder in der Konsole:  C:\xampp\mysql\bin\mysql.exe -u root < datenbank/fahrzeugverwaltung.sql
--
--  Das Skript LÖSCHT NICHTS: Tabellen, die es schon gibt, bleiben, wie sie sind,
--  und Beispieldaten mit derselben ID werden übersprungen (INSERT IGNORE).
--  Für einen frischen Anfang die Datenbank vorher in phpMyAdmin löschen.
--
--  Aufbau (→ = Fremdschlüssel):
--
--    fahrzeugarten ← fahrzeugtypen ← fahrzeuge → treibstoffe
--                                       │  └──→ fahrzeughalter
--                                       │
--                     fahrzeugausstattung  (Kreuztabelle, n:m)
--                                       │
--                                 ausstattungen
--
--  Ein Fahrzeug hat viele Ausstattungen, eine Ausstattung steckt in vielen Fahrzeugen.
--  Das geht nicht mit einer Spalte in fahrzeuge, dafür gibt es die Kreuztabelle:
--  Jede Zeile verbindet genau ein Fahrzeug mit genau einer Ausstattung.
--  In Java/JPA wäre das eine @ManyToMany mit @JoinTable.
--
--  Warum hat die Kreuztabelle eine eigene ID (FZAID)?
--  Die API greift per api.php/<ressource>/<id> zu und braucht dafür GENAU EINEN
--  Primärschlüssel (PdoDriver). Dass ein Paar nur einmal vorkommt, sichert der
--  UNIQUE-Schlüssel auf (FID, AID): ein zweites Mal → 409 "existiert bereits".
--
--  Namensregel der API: FTID in fahrzeuge heißt wie der Primärschlüssel von
--  fahrzeugtypen und verweist deshalb darauf. Hier gibt es zusätzlich echte
--  Fremdschlüssel, die die API ebenfalls erkennt.
-- ════════════════════════════════════════════════════════════════

CREATE DATABASE IF NOT EXISTS `fahrzeugverwaltung`
    DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `fahrzeugverwaltung`;

-- ── Stammdaten ───────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `fahrzeugarten` (
    `FAID`        INT          NOT NULL AUTO_INCREMENT,
    `Bezeichnung` VARCHAR(30)  NOT NULL,
    PRIMARY KEY (`FAID`),
    UNIQUE KEY `uq_fahrzeugarten_bezeichnung` (`Bezeichnung`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fahrzeugtypen` (
    `FTID`        INT          NOT NULL AUTO_INCREMENT,
    `Bezeichnung` VARCHAR(30)  NOT NULL,
    `FAID`        INT          NOT NULL,                 -- → fahrzeugarten
    PRIMARY KEY (`FTID`),
    KEY `idx_fahrzeugtypen_faid` (`FAID`),
    CONSTRAINT `fk_fahrzeugtypen_fahrzeugarten`
        FOREIGN KEY (`FAID`) REFERENCES `fahrzeugarten` (`FAID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `treibstoffe` (
    `TSID` INT         NOT NULL AUTO_INCREMENT,
    `Name` VARCHAR(20) NOT NULL,
    PRIMARY KEY (`TSID`),
    UNIQUE KEY `uq_treibstoffe_name` (`Name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `fahrzeughalter` (
    `FHID`       INT         NOT NULL AUTO_INCREMENT,
    `Name`       VARCHAR(50) NOT NULL,
    `Geburtstag` DATE        NULL,
    PRIMARY KEY (`FHID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ausstattungen` (
    `AID`         INT                    NOT NULL AUTO_INCREMENT,
    `Bezeichnung` VARCHAR(50)            NOT NULL,
    `Aufpreis`    DECIMAL(8,2) UNSIGNED  NULL,           -- in Euro, NULL = Serie
    PRIMARY KEY (`AID`),
    UNIQUE KEY `uq_ausstattungen_bezeichnung` (`Bezeichnung`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Fahrzeuge ────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `fahrzeuge` (
    `FID`           INT                   NOT NULL AUTO_INCREMENT,
    `Marke`         VARCHAR(30)           NOT NULL,
    `Fahrzeug_Name` VARCHAR(50)           NULL,
    `Leistung`      SMALLINT UNSIGNED     NULL,          -- in kW
    `Preis`         DECIMAL(9,2)          NULL,          -- in Euro
    `Elektrisch`    TINYINT(1)            NOT NULL DEFAULT 0,   -- die API liest das als bool
    `FTID`          INT                   NOT NULL,      -- → fahrzeugtypen (Pflicht)
    `TSID`          INT                   NULL,          -- → treibstoffe
    `FHID`          INT                   NULL,          -- → fahrzeughalter
    PRIMARY KEY (`FID`),
    KEY `idx_fahrzeuge_ftid` (`FTID`),
    KEY `idx_fahrzeuge_tsid` (`TSID`),
    KEY `idx_fahrzeuge_fhid` (`FHID`),
    CONSTRAINT `fk_fahrzeuge_fahrzeugtypen`  FOREIGN KEY (`FTID`) REFERENCES `fahrzeugtypen`  (`FTID`),
    CONSTRAINT `fk_fahrzeuge_treibstoffe`    FOREIGN KEY (`TSID`) REFERENCES `treibstoffe`    (`TSID`),
    CONSTRAINT `fk_fahrzeuge_fahrzeughalter` FOREIGN KEY (`FHID`) REFERENCES `fahrzeughalter` (`FHID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Kreuztabelle: welches Fahrzeug hat welche Ausstattung (n:m) ──

CREATE TABLE IF NOT EXISTS `fahrzeugausstattung` (
    `FZAID`      INT  NOT NULL AUTO_INCREMENT,           -- eigene ID für api.php/fahrzeugausstattung/<id>
    `FID`        INT  NOT NULL,                          -- → fahrzeuge
    `AID`        INT  NOT NULL,                          -- → ausstattungen
    `Eingebaut`  DATE NULL,                              -- Zusatzinfo zur Verbindung
    PRIMARY KEY (`FZAID`),
    UNIQUE KEY `uq_fahrzeugausstattung_paar` (`FID`, `AID`),   -- jedes Paar nur einmal
    KEY `idx_fahrzeugausstattung_aid` (`AID`),
    -- RESTRICT (Standard): Ein Fahrzeug mit Ausstattung lässt sich erst löschen, wenn die
    -- Zeilen hier weg sind. Die API meldet das vorher mit 409 (ReferenceChecker).
    CONSTRAINT `fk_fahrzeugausstattung_fahrzeuge`     FOREIGN KEY (`FID`) REFERENCES `fahrzeuge`     (`FID`),
    CONSTRAINT `fk_fahrzeugausstattung_ausstattungen` FOREIGN KEY (`AID`) REFERENCES `ausstattungen` (`AID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Anmeldung (sicherheit.login in config/gateway.php) ───────────
--  Diese Tabelle ist KEINE Ressource und darf nie eine werden (ConfigValidator prüft das).

CREATE TABLE IF NOT EXISTS `benutzer` (
    `IID`       INT          NOT NULL AUTO_INCREMENT,
    `username`  VARCHAR(50)  NOT NULL,
    `useremail` VARCHAR(100) NOT NULL,
    `password`  VARCHAR(255) NOT NULL,                   -- Hash von password_hash(), nie das Passwort
    PRIMARY KEY (`IID`),
    UNIQUE KEY `uq_benutzer_username`  (`username`),
    UNIQUE KEY `uq_benutzer_useremail` (`useremail`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Beispieldaten ────────────────────────────────────────────────

INSERT IGNORE INTO `fahrzeugarten` (`FAID`, `Bezeichnung`) VALUES
    (1, 'PKW'),
    (2, 'LKW'),
    (3, 'Motorrad');

INSERT IGNORE INTO `fahrzeugtypen` (`FTID`, `Bezeichnung`, `FAID`) VALUES
    (1, 'Kombi',      1),
    (2, 'Limousine',  1),
    (3, 'Sattelzug',  2),
    (4, 'SUV',        1),
    (5, 'Naked Bike', 3);

INSERT IGNORE INTO `treibstoffe` (`TSID`, `Name`) VALUES
    (1, 'Benzin'),
    (2, 'Diesel'),
    (3, 'Strom'),
    (4, 'Hybrid');

INSERT IGNORE INTO `fahrzeughalter` (`FHID`, `Name`, `Geburtstag`) VALUES
    (1, 'Anna Schmidt', '1990-05-01'),
    (2, 'Ben Müller',   NULL),
    (3, 'Clara Weiß',   '1985-11-23');

INSERT IGNORE INTO `ausstattungen` (`AID`, `Bezeichnung`, `Aufpreis`) VALUES
    (1, 'Navigationssystem', 890.00),
    (2, 'Sitzheizung',       350.00),
    (3, 'Anhängerkupplung',  690.00),
    (4, 'Rückfahrkamera',    450.00),
    (5, 'Klimaanlage',       NULL);

INSERT IGNORE INTO `fahrzeuge`
    (`FID`, `Marke`, `Fahrzeug_Name`, `Leistung`, `Preis`, `Elektrisch`, `FTID`, `TSID`, `FHID`) VALUES
    (1, 'VW',    'Golf',    110, 24999.90, 0, 1, 1, 1),
    (2, 'VW',    'ID.3',    150, 39000.00, 1, 2, 3, 2),
    (3, 'MAN',   'TGX',     400, NULL,     0, 3, 2, NULL),
    (4, 'Opel',  'Astra',    96, 19999.00, 0, 1, 1, 1),
    (5, 'Skoda', 'Kodiaq',  140, 42500.00, 0, 4, 4, 3),
    (6, 'BMW',   'R 1250 R', 100, 15990.00, 0, 5, 1, NULL);

INSERT IGNORE INTO `fahrzeugausstattung` (`FZAID`, `FID`, `AID`, `Eingebaut`) VALUES
    (1, 1, 1, '2024-03-15'),   -- Golf: Navi
    (2, 1, 2, '2024-03-15'),   -- Golf: Sitzheizung
    (3, 2, 1, NULL),           -- ID.3: Navi
    (4, 2, 4, NULL),           -- ID.3: Rückfahrkamera
    (5, 2, 5, NULL),           -- ID.3: Klima
    (6, 3, 3, '2023-01-10'),   -- TGX: Anhängerkupplung
    (7, 5, 3, NULL),           -- Kodiaq: Anhängerkupplung
    (8, 5, 5, NULL);           -- Kodiaq: Klima

-- Demo-Konto zum Testen: login "admin" (oder admin@example.org), Passwort "admin123".
-- NUR für die Entwicklung. Eigenes Passwort: php bin/passwort-hash.php und den Hash hier eintragen.
INSERT IGNORE INTO `benutzer` (`IID`, `username`, `useremail`, `password`) VALUES
    (1, 'admin', 'admin@example.org', '$2y$10$TT.zZFhsAzSE8tbNuEBxaujQhHTSzLDw8QJQ4JfP.2tOfmgei8eIW');
