<?php
declare(strict_types=1);

namespace Project1960;

use PDO;

/**
 * Idempotent minimal schema matching live NewDev doj_cases.db columns
 * needed by the explorer (cases + key enrichment tables).
 */
final class Schema
{
    public static function migrate(PDO $pdo): void
    {
        $pdo->exec('PRAGMA foreign_keys = ON');

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cases (
                id TEXT PRIMARY KEY,
                title TEXT,
                date TEXT,
                body TEXT,
                url TEXT,
                teaser TEXT,
                number TEXT,
                component TEXT,
                topic TEXT,
                changed TEXT,
                created TEXT,
                mentions_1960 NUM,
                mentions_crypto NUM,
                verified_1960,
                verified_crypto,
                classification TEXT
            )'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS case_metadata (
                case_id TEXT PRIMARY KEY,
                district_office TEXT,
                usa_name TEXT,
                event_type TEXT,
                judge_name TEXT,
                judge_title TEXT,
                case_number TEXT,
                max_penalty_text TEXT,
                sentence_summary TEXT,
                money_amounts TEXT,
                crypto_assets TEXT,
                statutes_json TEXT,
                timeline_json TEXT,
                press_release_url TEXT,
                extras_json JSON,
                FOREIGN KEY(case_id) REFERENCES cases(id)
            )'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS participants (
                participant_id INTEGER PRIMARY KEY AUTOINCREMENT,
                case_id TEXT,
                name TEXT,
                role TEXT,
                title TEXT,
                organization TEXT,
                location TEXT,
                age INTEGER,
                nationality TEXT,
                status TEXT,
                FOREIGN KEY(case_id) REFERENCES cases(id)
            )'
        );

        // Press / enrichment charges (defendant+statute grain). Prod already had a
        // legacy Venice shape; Schema owns create + focus columns going forward.
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS charges (
                charge_id INTEGER PRIMARY KEY AUTOINCREMENT,
                case_id TEXT NOT NULL,
                charge_description TEXT,
                statute TEXT,
                severity TEXT,
                max_penalty TEXT,
                fine_amount TEXT,
                defendant TEXT,
                status TEXT,
                FOREIGN KEY(case_id) REFERENCES cases(id)
            )'
        );
        self::ensureChargeFocusColumns($pdo);

        // Press-stated docket numbers (multi-docket PRs) before / beside CL links.
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS case_docket_refs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                case_id TEXT NOT NULL,
                docket_number TEXT NOT NULL,
                court_hint TEXT,
                caption TEXT,
                source TEXT NOT NULL DEFAULT \'press\',
                updated_at TEXT,
                UNIQUE(case_id, docket_number),
                FOREIGN KEY(case_id) REFERENCES cases(id)
            )'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_case_docket_refs_case
             ON case_docket_refs(case_id)'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS scraper_state (
                key TEXT PRIMARY KEY,
                value TEXT
            )'
        );

        // CourtListener Phase 2 — docket cache + case links (CL-S1)
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS courtlistener_dockets (
                cl_docket_id INTEGER PRIMARY KEY,
                court_id TEXT,
                docket_number TEXT,
                case_name TEXT,
                raw_json TEXT,
                updated_at TEXT
            )'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS case_courtlistener_links (
                case_id TEXT NOT NULL,
                cl_docket_id INTEGER NOT NULL,
                match_confidence REAL,
                match_method TEXT,
                raw_json TEXT,
                updated_at TEXT,
                PRIMARY KEY (case_id, cl_docket_id),
                FOREIGN KEY(cl_docket_id) REFERENCES courtlistener_dockets(cl_docket_id)
            )'
        );
        self::ensureCaseClLinkFocusColumns($pdo);

        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_case_cl_links_cl_docket
             ON case_courtlistener_links(cl_docket_id)'
        );

        // CL-S2 — RECAP/CL documents + optional page text + OCR status
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS courtlistener_documents (
                cl_document_id INTEGER PRIMARY KEY,
                cl_docket_id INTEGER,
                entry_number TEXT,
                description TEXT,
                filepath_or_url TEXT,
                mime TEXT,
                has_plaintext INTEGER NOT NULL DEFAULT 0,
                ocr_status TEXT NOT NULL DEFAULT \'none\',
                byte_size INTEGER,
                fetched_at TEXT,
                raw_json TEXT,
                updated_at TEXT,
                FOREIGN KEY(cl_docket_id) REFERENCES courtlistener_dockets(cl_docket_id),
                CHECK (ocr_status IN (\'none\', \'pending\', \'done\', \'failed\'))
            )'
        );

        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_documents_docket
             ON courtlistener_documents(cl_docket_id)'
        );

        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_documents_ocr
             ON courtlistener_documents(ocr_status)'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS courtlistener_document_pages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cl_document_id INTEGER NOT NULL,
                page_number INTEGER NOT NULL,
                page_text TEXT,
                UNIQUE(cl_document_id, page_number),
                FOREIGN KEY(cl_document_id) REFERENCES courtlistener_documents(cl_document_id)
            )'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS courtlistener_document_text (
                cl_document_id INTEGER PRIMARY KEY,
                full_text TEXT,
                updated_at TEXT,
                FOREIGN KEY(cl_document_id) REFERENCES courtlistener_documents(cl_document_id)
            )'
        );

        self::ensureDocumentDownloadColumns($pdo);

        // CL-S3 — CL extract people (parallel to press-release participants)
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cl_persons (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                normalized_name TEXT NOT NULL,
                display_name TEXT,
                role TEXT NOT NULL DEFAULT \'other\',
                organization TEXT,
                source_document_id INTEGER,
                confidence REAL,
                raw_json TEXT,
                updated_at TEXT,
                CHECK (role IN (\'defendant\', \'attorney\', \'judge\', \'witness\', \'other\')),
                FOREIGN KEY(source_document_id) REFERENCES courtlistener_documents(cl_document_id)
            )'
        );

        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_persons_normalized
             ON cl_persons(normalized_name)'
        );

        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_persons_role
             ON cl_persons(role)'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cl_person_aliases (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                person_id INTEGER NOT NULL,
                alias_normalized TEXT NOT NULL,
                alias_display TEXT,
                UNIQUE(person_id, alias_normalized),
                FOREIGN KEY(person_id) REFERENCES cl_persons(id)
            )'
        );

        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_person_aliases_norm
             ON cl_person_aliases(alias_normalized)'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cl_person_case_edges (
                person_id INTEGER NOT NULL,
                case_id TEXT NOT NULL,
                role TEXT,
                confidence REAL,
                source_document_id INTEGER,
                updated_at TEXT,
                PRIMARY KEY (person_id, case_id),
                FOREIGN KEY(person_id) REFERENCES cl_persons(id),
                FOREIGN KEY(source_document_id) REFERENCES courtlistener_documents(cl_document_id)
            )'
        );

        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_person_case_edges_case
             ON cl_person_case_edges(case_id)'
        );

        // CL-X3 — structured filing facts (charges / outcomes / money)
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cl_extract_charges (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                case_id TEXT NOT NULL,
                source_document_id INTEGER,
                charge_description TEXT,
                statute TEXT,
                defendant TEXT,
                raw_json TEXT,
                updated_at TEXT
            )'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_extract_charges_case
             ON cl_extract_charges(case_id)'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cl_extract_outcomes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                case_id TEXT NOT NULL,
                source_document_id INTEGER,
                outcome_type TEXT,
                description TEXT,
                amount TEXT,
                currency TEXT,
                defendant TEXT,
                raw_json TEXT,
                updated_at TEXT
            )'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_extract_outcomes_case
             ON cl_extract_outcomes(case_id)'
        );

        // CL-M1 — ambiguous / low-confidence match review queue
        // No FK to cases: live doj_cases.db legacy `cases` may lack a PK SQLite accepts for FK.
        self::ensureMatchReviewsTable($pdo);
        self::ensureMatchFailuresTable($pdo);

        // CL-I5 — pending-documents worklist for linked dockets with PACER-only docs
        self::ensurePendingDocumentsTable($pdo);

        // CL-I6 — active PACER recap-fetch ledger + prayers tracker
        self::ensureRecapFetchTables($pdo);

        // Shared pipeline + enrichment activity feed (Enrichment page)
        (new ActivityLog($pdo))->ensureTable();

        // AD-S1 — operator control dashboard (Environment-shaped; no secrets seeded)
        self::ensureAdminControlTables($pdo);

        // After dedupe: restore PRIMARY KEY + unique URL so INSERT OR IGNORE works
        self::ensureCasesPrimaryKey($pdo);
        self::ensureCasesUrlUniqueIndex($pdo);
        // PK rebuild left FKs pointing at cases_legacy_nopk — retarget to cases.
        self::repairCasesLegacyNopkForeignKeys($pdo);
    }

    /**
     * Legacy prod cases lacked PRIMARY KEY — INSERT OR IGNORE never conflicted.
     * Rebuild only when ids are unique and pk is missing.
     */
    private static function ensureCasesPrimaryKey(PDO $pdo): void
    {
        $cols = $pdo->query('PRAGMA table_info(cases)')->fetchAll(PDO::FETCH_ASSOC);
        if ($cols === []) {
            return;
        }
        $hasPk = false;
        foreach ($cols as $col) {
            if ((string) ($col['name'] ?? '') === 'id' && (int) ($col['pk'] ?? 0) > 0) {
                $hasPk = true;
                break;
            }
        }
        if ($hasPk) {
            return;
        }

        $dupGroups = (int) $pdo->query(
            'SELECT COUNT(*) FROM (SELECT id FROM cases GROUP BY id HAVING COUNT(*) > 1)'
        )->fetchColumn();
        if ($dupGroups > 0) {
            // Leave table as-is; bin/dedupe-cases.php must run first.
            return;
        }

        $colNames = array_map(static fn (array $c): string => (string) $c['name'], $cols);
        $wanted = [
            'id', 'title', 'date', 'body', 'url', 'teaser', 'number', 'component', 'topic',
            'changed', 'created', 'mentions_1960', 'mentions_crypto', 'verified_1960',
            'verified_crypto', 'classification',
        ];
        $copy = array_values(array_intersect($wanted, $colNames));
        if (!in_array('id', $copy, true)) {
            throw new \RuntimeException('cases table missing id column');
        }
        $list = implode(', ', $copy);

        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        try {
            $pdo->exec('ALTER TABLE cases RENAME TO cases_legacy_nopk');
            $pdo->exec(
                'CREATE TABLE cases (
                    id TEXT PRIMARY KEY,
                    title TEXT,
                    date TEXT,
                    body TEXT,
                    url TEXT,
                    teaser TEXT,
                    number TEXT,
                    component TEXT,
                    topic TEXT,
                    changed TEXT,
                    created TEXT,
                    mentions_1960 NUM,
                    mentions_crypto NUM,
                    verified_1960,
                    verified_crypto,
                    classification TEXT
                )'
            );
            $pdo->exec("INSERT INTO cases ({$list}) SELECT {$list} FROM cases_legacy_nopk");
            $pdo->exec('DROP TABLE cases_legacy_nopk');
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $pdo->exec('PRAGMA foreign_keys = ON');
            throw $e;
        }
        $pdo->exec('PRAGMA foreign_keys = ON');
    }

    private static function ensureCasesUrlUniqueIndex(PDO $pdo): void
    {
        $names = self::tableColumnNames($pdo, 'cases');
        if ($names === [] || !in_array('url', $names, true)) {
            return;
        }
        $exists = (int) $pdo->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='index' AND name='idx_cases_url_unique'"
        )->fetchColumn();
        if ($exists > 0) {
            return;
        }
        $dupUrls = (int) $pdo->query(
            "SELECT COUNT(*) FROM (
                SELECT url FROM cases
                WHERE url IS NOT NULL AND TRIM(url) != ''
                GROUP BY url HAVING COUNT(*) > 1
             )"
        )->fetchColumn();
        if ($dupUrls > 0) {
            return;
        }
        $pdo->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_cases_url_unique
             ON cases(url)
             WHERE url IS NOT NULL AND TRIM(url) != ''"
        );
    }

    /**
     * Admin users, scoped API keys, and site settings for /admin.
     * Patterns: sanctum-environment users + api_keys (no habitat/world domain).
     */
    private static function ensureAdminControlTables(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS admin_users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username TEXT NOT NULL UNIQUE COLLATE NOCASE,
                email TEXT NOT NULL UNIQUE COLLATE NOCASE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT \'operator\'
                    CHECK (role IN (\'operator\', \'readonly\')),
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime(\'now\')),
                updated_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
            )'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS api_keys (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES admin_users(id) ON DELETE CASCADE,
                key_name TEXT NOT NULL,
                api_key_hash TEXT NOT NULL UNIQUE,
                key_preview TEXT NOT NULL DEFAULT \'\',
                scopes_json TEXT NOT NULL DEFAULT \'[]\',
                created_by_user_id INTEGER REFERENCES admin_users(id),
                created_at TEXT NOT NULL DEFAULT (datetime(\'now\')),
                last_used_at TEXT,
                revoked_at TEXT
            )'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_api_keys_user_revoked
             ON api_keys(user_id, revoked_at)'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_api_keys_hash
             ON api_keys(api_key_hash)'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS site_settings (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL DEFAULT \'\',
                updated_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
            )'
        );
    }

    private static function ensureMatchReviewsTable(PDO $pdo): void
    {
        $exists = (int) $pdo->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='cl_match_reviews'"
        )->fetchColumn();
        if ($exists > 0) {
            $fkCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM pragma_foreign_key_list('cl_match_reviews')"
            )->fetchColumn();
            if ($fkCount > 0) {
                $pdo->exec('DROP TABLE cl_match_reviews');
                $exists = 0;
            }
        }
        if ($exists === 0) {
            $pdo->exec(
                'CREATE TABLE cl_match_reviews (
                    case_id TEXT PRIMARY KEY,
                    status TEXT NOT NULL DEFAULT \'pending\',
                    reason TEXT,
                    candidates_json TEXT,
                    updated_at TEXT,
                    CHECK (status IN (\'pending\', \'resolved\', \'skipped\'))
                )'
            );
        }
    }

    /** CL-I3 — local file path + hash for downloaded free docs */
    private static function ensureDocumentDownloadColumns(PDO $pdo): void
    {
        $cols = $pdo->query('PRAGMA table_info(courtlistener_documents)')->fetchAll(PDO::FETCH_ASSOC);
        $names = array_map(static fn (array $c): string => (string) $c['name'], $cols);
        if (!in_array('local_path', $names, true)) {
            $pdo->exec('ALTER TABLE courtlistener_documents ADD COLUMN local_path TEXT');
        }
        if (!in_array('content_sha256', $names, true)) {
            $pdo->exec('ALTER TABLE courtlistener_documents ADD COLUMN content_sha256 TEXT');
        }
        if (!in_array('download_status', $names, true)) {
            $pdo->exec(
                "ALTER TABLE courtlistener_documents ADD COLUMN download_status TEXT NOT NULL DEFAULT 'none'"
            );
        }
        if (!in_array('download_attempts', $names, true)) {
            $pdo->exec(
                'ALTER TABLE courtlistener_documents ADD COLUMN download_attempts INTEGER NOT NULL DEFAULT 0'
            );
        }
        if (!in_array('last_download_error', $names, true)) {
            $pdo->exec('ALTER TABLE courtlistener_documents ADD COLUMN last_download_error TEXT');
        }
    }

    /** Consecutive match error tracking / HTTP 400 quarantine (stops infinite hourly retries). */
    private static function ensureMatchFailuresTable(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cl_match_failures (
                case_id TEXT PRIMARY KEY,
                error_count INTEGER NOT NULL DEFAULT 0,
                last_status_code INTEGER,
                last_error TEXT,
                first_failed_at TEXT,
                last_failed_at TEXT,
                quarantined_at TEXT
            )'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_match_failures_quarantined
             ON cl_match_failures(quarantined_at)'
        );
    }

    /** Pending-documents worklist for matched dockets whose PACER docs are not yet on RECAP. */
    private static function ensurePendingDocumentsTable(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cl_pending_documents (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cl_docket_id INTEGER NOT NULL UNIQUE,
                case_id TEXT,
                wanted_docs TEXT NOT NULL DEFAULT \'all\',
                status TEXT NOT NULL DEFAULT \'pending_download\',
                added_at TEXT NOT NULL,
                last_checked_at TEXT,
                check_count INTEGER NOT NULL DEFAULT 0,
                consecutive_errors INTEGER NOT NULL DEFAULT 0,
                last_error TEXT,
                updated_at TEXT NOT NULL,
                CHECK (status IN (\'pending_download\', \'available\', \'downloaded\', \'unavailable_permanent\'))
            )'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_pending_docs_status
             ON cl_pending_documents(status, last_checked_at)'
        );
    }

    /** Quarterly PACER recap-fetch spend ledger and free prayers tracker (CL-I6). */
    private static function ensureRecapFetchTables(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cl_recap_fetches (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                cl_fetch_id INTEGER NOT NULL UNIQUE,
                cl_document_id INTEGER NOT NULL,
                cl_docket_id INTEGER NOT NULL,
                quarter TEXT NOT NULL,
                request_type INTEGER NOT NULL DEFAULT 2,
                status TEXT NOT NULL DEFAULT \'queued\',
                cl_status_code INTEGER,
                estimated_pages INTEGER,
                estimated_cost_cents INTEGER NOT NULL DEFAULT 300,
                actual_pages INTEGER,
                actual_cost_cents INTEGER,
                message TEXT,
                submitted_at TEXT NOT NULL,
                last_polled_at TEXT,
                completed_at TEXT,
                updated_at TEXT NOT NULL,
                CHECK (status IN (\'queued\', \'processing\', \'succeeded\', \'failed\', \'auth_error\'))
            )'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_recap_fetches_quarter
             ON cl_recap_fetches(quarter, status)'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_recap_fetches_doc
             ON cl_recap_fetches(cl_document_id)'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_cl_recap_fetches_status
             ON cl_recap_fetches(status, submitted_at)'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS cl_prayers (
                cl_document_id INTEGER PRIMARY KEY,
                cl_prayer_id INTEGER,
                cl_docket_id INTEGER,
                status TEXT NOT NULL DEFAULT \'waiting\',
                reason TEXT,
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                CHECK (status IN (\'waiting\', \'granted\', \'error\'))
            )'
        );
    }

    /**
     * Charge-level §1960 focus (multi-defendant / multi-docket press releases).
     * cases.verified_1960 stays press-level; is_1960 / verified_1960 on charges
     * is the grain for "horn in" on the money-transmitting count.
     */
    private static function ensureChargeFocusColumns(PDO $pdo): void
    {
        $names = self::tableColumnNames($pdo, 'charges');
        $adds = [
            'participant_id' => 'INTEGER',
            'cl_docket_id' => 'INTEGER',
            'count_num' => 'INTEGER',
            'is_1960' => 'INTEGER NOT NULL DEFAULT 0',
            'verified_1960' => 'INTEGER',
            'source' => "TEXT NOT NULL DEFAULT 'enrichment'",
            'updated_at' => 'TEXT',
        ];
        foreach ($adds as $col => $decl) {
            if (!in_array($col, $names, true)) {
                $pdo->exec("ALTER TABLE charges ADD COLUMN {$col} {$decl}");
            }
        }
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_charges_case_1960
             ON charges(case_id, is_1960, verified_1960)'
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_charges_cl_docket
             ON charges(cl_docket_id)'
        );
    }

    /**
     * Which linked CL docket is the §1960 subject vs ambient co-defendant paper.
     */
    private static function ensureCaseClLinkFocusColumns(PDO $pdo): void
    {
        $names = self::tableColumnNames($pdo, 'case_courtlistener_links');
        $adds = [
            'relevance' => "TEXT NOT NULL DEFAULT 'unspecified'",
            'focus_charge_id' => 'INTEGER',
            'focus_participant_id' => 'INTEGER',
        ];
        foreach ($adds as $col => $decl) {
            if (!in_array($col, $names, true)) {
                $pdo->exec("ALTER TABLE case_courtlistener_links ADD COLUMN {$col} {$decl}");
            }
        }
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_case_cl_links_relevance
             ON case_courtlistener_links(case_id, relevance)'
        );
    }

    /**
     * ensureCasesPrimaryKey renames cases → cases_legacy_nopk briefly; SQLite keeps
     * that name in existing FOREIGN KEY clauses on child tables. Retarget to cases.
     */
    private static function repairCasesLegacyNopkForeignKeys(PDO $pdo): void
    {
        $rows = $pdo->query(
            "SELECT name, sql FROM sqlite_master
             WHERE type = 'table' AND sql LIKE '%cases_legacy_nopk%'"
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return;
        }

        $pdo->exec('PRAGMA foreign_keys = OFF');
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            $sql = (string) $row['sql'];
            if ($name === '' || $sql === '') {
                continue;
            }
            $indexSqls = $pdo->query(
                "SELECT sql FROM sqlite_master
                 WHERE type = 'index' AND tbl_name = " . $pdo->quote($name) . ' AND sql IS NOT NULL'
            )->fetchAll(PDO::FETCH_COLUMN) ?: [];

            $rewritten = str_replace(
                ['"cases_legacy_nopk"', "'cases_legacy_nopk'", 'cases_legacy_nopk'],
                ['cases', 'cases', 'cases'],
                $sql
            );
            $tmp = $name . '__fkfix';
            $createTmp = preg_replace(
                '/^CREATE TABLE\s+(IF NOT EXISTS\s+)?(["`]?)' . preg_quote($name, '/') . '\2/i',
                'CREATE TABLE $1' . $tmp,
                $rewritten,
                1,
                $count
            );
            if (!is_string($createTmp) || $count !== 1) {
                throw new \RuntimeException('Could not rewrite CREATE TABLE for ' . $name);
            }

            $pdo->exec('DROP TABLE IF EXISTS ' . $tmp);
            $pdo->exec($createTmp);
            $srcCols = self::tableColumnNames($pdo, $name);
            $dstCols = self::tableColumnNames($pdo, $tmp);
            $copy = array_values(array_intersect($srcCols, $dstCols));
            if ($copy === []) {
                throw new \RuntimeException('No overlapping columns rebuilding ' . $name);
            }
            $list = implode(', ', $copy);
            $pdo->exec("INSERT INTO {$tmp} ({$list}) SELECT {$list} FROM {$name}");
            $pdo->exec('DROP TABLE ' . $name);
            $pdo->exec("ALTER TABLE {$tmp} RENAME TO {$name}");
            foreach ($indexSqls as $idxSql) {
                if (is_string($idxSql) && $idxSql !== '') {
                    $pdo->exec($idxSql);
                }
            }
        }
        $pdo->exec('PRAGMA foreign_keys = ON');
    }

    /** @return list<string> */
    private static function tableColumnNames(PDO $pdo, string $table): array
    {
        $cols = $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $c): string => (string) $c['name'], $cols);
    }
}
