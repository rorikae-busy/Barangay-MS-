<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const DB_HOST = "127.0.0.1";
const DB_NAME = "database_bms";
const DB_USER = "root";
const DB_PASS = "";
const DB_PORT = 3307;

const ROLES = [
    'captain'   => 'Barangay Captain',
    'secretary' => 'Secretary',
    'treasurer' => 'Treasurer',
    'assistant' => 'Asst. Secretary',
];

function db(): mysqli
{
    static $conn = null;
    if ($conn instanceof mysqli) return $conn;
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, "", DB_PORT);
    $conn->set_charset("utf8mb4");
    $conn->query("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $conn->select_db(DB_NAME);
    ensureSchema($conn);
    return $conn;
}

function ensureSchema(mysqli $conn): void
{
    // users — PK = user_id (USR-YYYY-000001), no is_active
    $conn->query(
        "CREATE TABLE IF NOT EXISTS users (
            user_id            VARCHAR(32)  NOT NULL,
            username           VARCHAR(80)  NOT NULL UNIQUE,
            password_hash      VARCHAR(255) NOT NULL,
            full_name          VARCHAR(150) NOT NULL,
            role               VARCHAR(40)  NOT NULL DEFAULT 'secretary',
            email              VARCHAR(180) NOT NULL DEFAULT '',
            contact            VARCHAR(60)  NOT NULL DEFAULT '',
            profile_photo      LONGBLOB     NULL,
            profile_photo_mime VARCHAR(50)  NULL,
            is_online          TINYINT(1)   NOT NULL DEFAULT 0,
            session_token      VARCHAR(128) NULL,
            created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // households — PK = household_id (HOU-YYYY-000001)
    $conn->query(
        "CREATE TABLE IF NOT EXISTS households (
            household_id   VARCHAR(32)  NOT NULL,
            head_name      VARCHAR(150) NOT NULL,
            address        VARCHAR(255) NOT NULL,
            members        INT          NOT NULL DEFAULT 1,
            created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (household_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // residents — PK = resident_id (RES-YYYY-000001); FK household_id → households
    $conn->query(
        "CREATE TABLE IF NOT EXISTS residents (
            resident_id    VARCHAR(32)  NOT NULL,
            full_name      VARCHAR(150) NOT NULL,
            birthday       DATE         NULL,
            gender         VARCHAR(20)  NOT NULL DEFAULT '',
            civil_status   VARCHAR(30)  NOT NULL DEFAULT '',
            address        VARCHAR(255) NOT NULL,
            contact        VARCHAR(60)  NOT NULL DEFAULT '',
            household_id   VARCHAR(32)  NULL,
            zone_name      VARCHAR(50)  NOT NULL DEFAULT 'Zone 1',
            status         VARCHAR(30)  NOT NULL DEFAULT 'Active',
            created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (resident_id),
            CONSTRAINT fk_resident_household
                FOREIGN KEY (household_id) REFERENCES households(household_id)
                ON UPDATE CASCADE ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // documents — PK = request_id (DOC-YYYY-000001); FK released_by/processed_by → users(user_id)
    $conn->query(
        "CREATE TABLE IF NOT EXISTS documents (
            request_id                VARCHAR(32)  NOT NULL,
            resident_name             VARCHAR(150) NOT NULL,
            document_type             VARCHAR(120) NOT NULL,
            date_requested            DATE         NOT NULL,
            status                    VARCHAR(30)  NOT NULL DEFAULT 'Pending',
            notes                     TEXT         NULL,
            rejection_reason          TEXT         NULL,
            released_at               DATETIME     NULL,
            released_by               VARCHAR(32)  NULL,
            processed_by              VARCHAR(32)  NULL,
            proof_photo               LONGBLOB     NULL,
            proof_photo_mime          VARCHAR(50)  NULL,
            recipient_name            VARCHAR(150) NULL,
            relationship_to_requester VARCHAR(100) NULL,
            created_at                DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at                DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (request_id),
            CONSTRAINT fk_doc_released_by
                FOREIGN KEY (released_by)  REFERENCES users(user_id) ON UPDATE CASCADE ON DELETE SET NULL,
            CONSTRAINT fk_doc_processed_by
                FOREIGN KEY (processed_by) REFERENCES users(user_id) ON UPDATE CASCADE ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // single-row config tables keep a surrogate INT PK for UPDATE simplicity
    $conn->query(
        "CREATE TABLE IF NOT EXISTS barangay (
            id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name     VARCHAR(150) NOT NULL DEFAULT '',
            city     VARCHAR(100) NOT NULL DEFAULT '',
            province VARCHAR(100) NOT NULL DEFAULT '',
            zip      VARCHAR(20)  NOT NULL DEFAULT '',
            address  VARCHAR(255) NOT NULL DEFAULT '',
            contact  VARCHAR(60)  NOT NULL DEFAULT '',
            email    VARCHAR(180) NOT NULL DEFAULT '',
            updated_at DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $conn->query(
        "CREATE TABLE IF NOT EXISTS document_settings (
            id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            header    VARCHAR(255) NOT NULL DEFAULT '',
            signatory VARCHAR(150) NOT NULL DEFAULT '',
            updated_at DATETIME   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    $conn->query(
        "CREATE TABLE IF NOT EXISTS system_settings (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            language    VARCHAR(60) NOT NULL DEFAULT 'Filipino',
            date_format VARCHAR(30) NOT NULL DEFAULT 'MM/DD/YYYY',
            updated_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // archived_residents — PK = archive_resident_id (ARC-RES-YYYY-000001); resident_id for traceability
    $conn->query(
        "CREATE TABLE IF NOT EXISTS archived_residents (
            archive_resident_id VARCHAR(32)  NOT NULL,
            resident_id         VARCHAR(32)  NOT NULL,
            full_name           VARCHAR(150) NOT NULL,
            birthday            DATE         NULL,
            gender              VARCHAR(20)  NOT NULL DEFAULT '',
            civil_status        VARCHAR(30)  NOT NULL DEFAULT '',
            address             VARCHAR(255) NOT NULL,
            contact             VARCHAR(60)  NOT NULL DEFAULT '',
            household           VARCHAR(100) NOT NULL DEFAULT '',
            zone_name           VARCHAR(50)  NOT NULL DEFAULT 'Zone 1',
            status              VARCHAR(30)  NOT NULL DEFAULT 'Archived',
            archived_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (archive_resident_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    // archived_documents — PK = archive_doc_id (ARC-DOC-YYYY-000001); request_id for traceability
    $conn->query(
        "CREATE TABLE IF NOT EXISTS archived_documents (
            archive_doc_id                VARCHAR(32)  NOT NULL,
            request_id                    VARCHAR(32)  NOT NULL,
            resident_name                 VARCHAR(150) NOT NULL,
            document_type                 VARCHAR(120) NOT NULL,
            date_requested                DATE         NOT NULL,
            status                        VARCHAR(30)  NOT NULL,
            notes                         TEXT         NULL,
            rejection_reason              TEXT         NULL,
            released_at                   DATETIME     NULL,
            released_by_name              VARCHAR(150) NULL,
            processed_by_name             VARCHAR(150) NULL,
            recipient_name                VARCHAR(150) NULL,
            relationship_to_requester     VARCHAR(100) NULL,
            proof_photo                   LONGBLOB     NULL,
            proof_photo_mime              VARCHAR(50)  NULL,
            archived_at                   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (archive_doc_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );

    migrateOldSchema($conn);
    seedUsers($conn);
    seedHouseholds($conn);
    seedResidents($conn);
    seedDocuments($conn);
    seedSettings($conn);
}

/* ============================================================
   MIGRATION — upgrades any old schema to the new code-PK schema.
   Safe to run repeatedly; each step is guarded by column checks.
   ============================================================ */
function migrateOldSchema(mysqli $conn): void
{
    $cols = function(string $t) use ($conn): array {
        $r = []; $res = $conn->query("SHOW COLUMNS FROM `$t`");
        while ($c = $res->fetch_assoc()) $r[$c['Field']] = true;
        return $r;
    };

    $year = date('Y');

    /* ── 1. users: INT id + is_active → user_id VARCHAR PK, drop is_active ── */
    $usrC = $cols('users');

    if (isset($usrC['id']) && !isset($usrC['user_id'])) {
        // Drop FKs in documents that reference users(id)
        $fkRes = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='documents' AND REFERENCED_TABLE_NAME='users'");
        while ($f = $fkRes->fetch_assoc())
            $conn->query("ALTER TABLE documents DROP FOREIGN KEY `{$f['CONSTRAINT_NAME']}`");

        $conn->query("ALTER TABLE users ADD COLUMN user_id VARCHAR(32) NULL AFTER id");
        $conn->query("UPDATE users SET user_id = CONCAT('USR-{$year}-', LPAD(id, 6, '0'))");
        $conn->query("ALTER TABLE users MODIFY COLUMN user_id VARCHAR(32) NOT NULL");
        $conn->query("ALTER TABLE users DROP PRIMARY KEY, DROP COLUMN id");
        $conn->query("ALTER TABLE users ADD PRIMARY KEY (user_id)");
        $usrC = $cols('users');
    }

    // Drop is_active from users if present
    if (isset($usrC['is_active'])) {
        $conn->query("ALTER TABLE users DROP COLUMN is_active");
    }

    /* ── 2. households: household_code → household_id ── */
    $hhC = $cols('households');
    if (isset($hhC['household_code']) && !isset($hhC['household_id'])) {
        // Drop FKs in residents referencing households
        $fkRes = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='residents' AND REFERENCED_TABLE_NAME='households'");
        while ($f = $fkRes->fetch_assoc())
            $conn->query("ALTER TABLE residents DROP FOREIGN KEY `{$f['CONSTRAINT_NAME']}`");
        $conn->query("ALTER TABLE households CHANGE COLUMN household_code household_id VARCHAR(32) NOT NULL");
    } elseif (isset($hhC['id']) && !isset($hhC['household_id'])) {
        $fkRes = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='residents' AND REFERENCED_TABLE_NAME='households'");
        while ($f = $fkRes->fetch_assoc())
            $conn->query("ALTER TABLE residents DROP FOREIGN KEY `{$f['CONSTRAINT_NAME']}`");
        $conn->query("ALTER TABLE households DROP PRIMARY KEY, DROP COLUMN id");
        $conn->query("ALTER TABLE households ADD PRIMARY KEY (household_id)");
    }

    /* ── 3. residents: resident_code → resident_id, household_code → household_id ── */
    $resC = $cols('residents');

    if (isset($resC['resident_code']) && !isset($resC['resident_id'])) {
        $fkRes = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='residents' AND CONSTRAINT_NAME != 'PRIMARY'");
        while ($f = $fkRes->fetch_assoc())
            $conn->query("ALTER TABLE residents DROP FOREIGN KEY `{$f['CONSTRAINT_NAME']}`");
        $conn->query("ALTER TABLE residents CHANGE COLUMN resident_code resident_id VARCHAR(32) NOT NULL");
        $resC = $cols('residents');
    }
    if (isset($resC['household_code']) && !isset($resC['household_id'])) {
        $conn->query("ALTER TABLE residents CHANGE COLUMN household_code household_id VARCHAR(32) NULL");
        $resC = $cols('residents');
    }
    if (isset($resC['id']) && !isset($resC['resident_id'])) {
        if (isset($resC['archived'])) migrateLegacyArchivedResidents($conn);
        $resC2 = $cols('residents');
        if (isset($resC2['archived']))    $conn->query("ALTER TABLE residents DROP COLUMN archived");
        if (isset($resC2['household_id'])) {} // keep
        $conn->query("ALTER TABLE residents DROP PRIMARY KEY, DROP COLUMN id");
        $conn->query("ALTER TABLE residents ADD PRIMARY KEY (resident_id)");
        $resC = $cols('residents');
    }

    // Ensure FK residents.household_id → households.household_id
    $fkExists = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='residents'
        AND CONSTRAINT_NAME='fk_resident_household'")->num_rows;
    if (!$fkExists) {
        try {
            $conn->query("ALTER TABLE residents ADD CONSTRAINT fk_resident_household
                FOREIGN KEY (household_id) REFERENCES households(household_id)
                ON UPDATE CASCADE ON DELETE SET NULL");
        } catch (Throwable $e) { /* ignore */ }
    }

    /* ── 4. documents: request_code → request_id, INT FKs → VARCHAR(32) ── */
    $docC = $cols('documents');

    // Drop old FKs first if needed
    $dropDocFks = function() use ($conn) {
        $fkRes = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='documents' AND CONSTRAINT_NAME != 'PRIMARY'
            AND REFERENCED_TABLE_NAME='users'");
        while ($f = $fkRes->fetch_assoc())
            $conn->query("ALTER TABLE documents DROP FOREIGN KEY `{$f['CONSTRAINT_NAME']}`");
    };

    if (isset($docC['request_code']) && !isset($docC['request_id'])) {
        $dropDocFks();
        $conn->query("ALTER TABLE documents CHANGE COLUMN request_code request_id VARCHAR(32) NOT NULL");
        $docC = $cols('documents');
    }

    // Migrate INT released_by/processed_by to VARCHAR user_id
    if (isset($docC['released_by'])) {
        $relCol = $conn->query("SHOW COLUMNS FROM documents LIKE 'released_by'")->fetch_assoc();
        if ($relCol && stripos($relCol['Type'], 'int') !== false) {
            $dropDocFks();
            // Convert INT → user_id string using USR-YEAR-NNNNNN pattern
            $conn->query("UPDATE documents SET released_by  = CONCAT('USR-{$year}-', LPAD(released_by,  6, '0')) WHERE released_by  IS NOT NULL AND released_by  REGEXP '^[0-9]+$'");
            $conn->query("UPDATE documents SET processed_by = CONCAT('USR-{$year}-', LPAD(processed_by, 6, '0')) WHERE processed_by IS NOT NULL AND processed_by REGEXP '^[0-9]+$'");
            $conn->query("ALTER TABLE documents MODIFY COLUMN released_by  VARCHAR(32) NULL");
            $conn->query("ALTER TABLE documents MODIFY COLUMN processed_by VARCHAR(32) NULL");
            $docC = $cols('documents');
        }
    }

    if (isset($docC['id']) && !isset($docC['request_id'])) {
        if (isset($docC['archived'])) migrateLegacyArchivedDocuments($conn);
        $docC2 = $cols('documents');
        if (isset($docC2['archived'])) $conn->query("ALTER TABLE documents DROP COLUMN archived");
        $conn->query("ALTER TABLE documents DROP PRIMARY KEY, DROP COLUMN id");
        $conn->query("ALTER TABLE documents ADD PRIMARY KEY (request_id)");
        $docC = $cols('documents');
    }

    // Re-add FKs on documents → users(user_id)
    foreach (['fk_doc_released_by'=>'released_by','fk_doc_processed_by'=>'processed_by'] as $fkName=>$col) {
        $exists = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='documents'
            AND CONSTRAINT_NAME='$fkName'")->num_rows;
        if (!$exists) {
            try {
                $conn->query("ALTER TABLE documents ADD CONSTRAINT $fkName
                    FOREIGN KEY ($col) REFERENCES users(user_id) ON UPDATE CASCADE ON DELETE SET NULL");
            } catch (Throwable $e) { /* ignore */ }
        }
    }

    /* ── 5. archived_residents: migrate to archive_resident_id + resident_id ── */
    $arC = $cols('archived_residents');
    if (!isset($arC['archive_resident_id'])) {
        // Remove old PK
        if (isset($arC['id'])) {
            if (isset($arC['original_resident_id'])) $conn->query("ALTER TABLE archived_residents DROP COLUMN original_resident_id");
            $conn->query("ALTER TABLE archived_residents DROP PRIMARY KEY, DROP COLUMN id");
        } elseif (isset($arC['resident_code'])) {
            $conn->query("ALTER TABLE archived_residents DROP PRIMARY KEY");
        }

        $conn->query("ALTER TABLE archived_residents ADD COLUMN archive_resident_id VARCHAR(32) NOT NULL DEFAULT '' FIRST");

        if (!isset($arC['resident_id']) && isset($arC['resident_code'])) {
            $conn->query("ALTER TABLE archived_residents ADD COLUMN resident_id VARCHAR(32) NOT NULL DEFAULT '' AFTER archive_resident_id");
            $conn->query("UPDATE archived_residents SET resident_id = resident_code");
            $conn->query("ALTER TABLE archived_residents DROP COLUMN resident_code");
        } elseif (!isset($arC['resident_id'])) {
            $conn->query("ALTER TABLE archived_residents ADD COLUMN resident_id VARCHAR(32) NOT NULL DEFAULT '' AFTER archive_resident_id");
        }

        // Generate archive_resident_ids
        $rows = $conn->query("SELECT resident_id, archived_at FROM archived_residents ORDER BY archived_at ASC, resident_id ASC");
        $i = 1;
        while ($row = $rows->fetch_assoc()) {
            $archId = 'ARC-RES-' . $year . '-' . str_pad((string)$i, 6, '0', STR_PAD_LEFT);
            $esc = $conn->real_escape_string($row['resident_id']);
            $conn->query("UPDATE archived_residents SET archive_resident_id='$archId' WHERE resident_id='$esc' AND archive_resident_id=''");
            $i++;
        }
        $conn->query("ALTER TABLE archived_residents ADD PRIMARY KEY (archive_resident_id)");
    }

    /* ── 6. archived_documents: migrate to archive_doc_id + request_id ── */
    $adC = $cols('archived_documents');
    if (!isset($adC['archive_doc_id'])) {
        if (isset($adC['id'])) {
            if (isset($adC['original_document_id'])) $conn->query("ALTER TABLE archived_documents DROP COLUMN original_document_id");
            $conn->query("ALTER TABLE archived_documents DROP PRIMARY KEY, DROP COLUMN id");
        } elseif (isset($adC['request_code'])) {
            $conn->query("ALTER TABLE archived_documents DROP PRIMARY KEY");
        }

        $conn->query("ALTER TABLE archived_documents ADD COLUMN archive_doc_id VARCHAR(32) NOT NULL DEFAULT '' FIRST");

        if (!isset($adC['request_id']) && isset($adC['request_code'])) {
            $conn->query("ALTER TABLE archived_documents ADD COLUMN request_id VARCHAR(32) NOT NULL DEFAULT '' AFTER archive_doc_id");
            $conn->query("UPDATE archived_documents SET request_id = request_code");
            $conn->query("ALTER TABLE archived_documents DROP COLUMN request_code");
        } elseif (!isset($adC['request_id'])) {
            $conn->query("ALTER TABLE archived_documents ADD COLUMN request_id VARCHAR(32) NOT NULL DEFAULT '' AFTER archive_doc_id");
        }

        // Generate archive_doc_ids
        $rows = $conn->query("SELECT request_id, archived_at FROM archived_documents ORDER BY archived_at ASC, request_id ASC");
        $i = 1;
        while ($row = $rows->fetch_assoc()) {
            $archId = 'ARC-DOC-' . $year . '-' . str_pad((string)$i, 6, '0', STR_PAD_LEFT);
            $esc = $conn->real_escape_string($row['request_id']);
            $conn->query("UPDATE archived_documents SET archive_doc_id='$archId' WHERE request_id='$esc' AND archive_doc_id=''");
            $i++;
        }
        $conn->query("ALTER TABLE archived_documents ADD PRIMARY KEY (archive_doc_id)");
    }

    $conn->query("DROP TABLE IF EXISTS app_settings");
}

function migrateLegacyArchivedResidents(mysqli $conn): void
{
    $hasCols = $conn->query("SHOW COLUMNS FROM residents LIKE 'archived'")->num_rows > 0;
    if (!$hasCols) return;
    $rows = $conn->query("SELECT resident_code, full_name, birthday, gender, civil_status,
            address, contact, household, zone_name, status FROM residents WHERE archived=1");
    if (!$rows || $rows->num_rows === 0) return;
    $year = date('Y');
    $max = _getArchiveSeq($conn, 'archived_residents', 'archive_resident_id');
    $ins = $conn->prepare("INSERT IGNORE INTO archived_residents
        (archive_resident_id,resident_id,full_name,birthday,gender,civil_status,address,contact,household,zone_name,status)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)");
    while ($row = $rows->fetch_assoc()) {
        $archId = 'ARC-RES-' . $year . '-' . str_pad((string)$max, 6, '0', STR_PAD_LEFT);
        $max++;
        $hh = $row['household'] ?? '';
        $ins->bind_param("sssssssssss",
            $archId,$row['resident_code'],$row['full_name'],$row['birthday'],
            $row['gender'],$row['civil_status'],$row['address'],
            $row['contact'],$hh,$row['zone_name'],$row['status']);
        $ins->execute();
    }
    $conn->query("DELETE FROM residents WHERE archived=1");
}

function migrateLegacyArchivedDocuments(mysqli $conn): void
{
    $hasCols = $conn->query("SHOW COLUMNS FROM documents LIKE 'archived'")->num_rows > 0;
    if (!$hasCols) return;
    // Note: released_by/processed_by may still be INT at this point
    $rows = $conn->query("SELECT d.request_code,d.resident_name,d.document_type,d.date_requested,
            d.status,d.notes,d.rejection_reason,d.released_at,
            d.recipient_name,d.relationship_to_requester,d.proof_photo,d.proof_photo_mime,
            rb.full_name AS released_by_name, pb.full_name AS processed_by_name
        FROM documents d
        LEFT JOIN users rb ON d.released_by=rb.user_id
        LEFT JOIN users pb ON d.processed_by=pb.user_id
        WHERE d.archived=1");
    if (!$rows || $rows->num_rows === 0) return;
    $year = date('Y');
    $max = _getArchiveSeq($conn, 'archived_documents', 'archive_doc_id');
    $ins = $conn->prepare("INSERT IGNORE INTO archived_documents
        (archive_doc_id,request_id,resident_name,document_type,date_requested,status,
         notes,rejection_reason,released_at,released_by_name,processed_by_name,
         recipient_name,relationship_to_requester,proof_photo,proof_photo_mime)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
    while ($row = $rows->fetch_assoc()) {
        $archId = 'ARC-DOC-' . $year . '-' . str_pad((string)$max, 6, '0', STR_PAD_LEFT);
        $max++;
        $nullPhoto = null;
        $ins->bind_param("sssssssssssssbs",
            $archId,$row['request_code'],$row['resident_name'],$row['document_type'],
            $row['date_requested'],$row['status'],$row['notes'],
            $row['rejection_reason'],$row['released_at'],
            $row['released_by_name'],$row['processed_by_name'],
            $row['recipient_name'],$row['relationship_to_requester'],
            $nullPhoto,$row['proof_photo_mime']);
        if ($row['proof_photo']) $ins->send_long_data(13,$row['proof_photo']);
        $ins->execute();
    }
    $conn->query("DELETE FROM documents WHERE archived=1");
}

/** Get next sequential int for archive ID generation from a column */
function _getArchiveSeq(mysqli $conn, string $table, string $col): int
{
    $max = 0;
    $chk = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$col'");
    if (!$chk || $chk->num_rows === 0) return 1;
    $r = $conn->query("SELECT `$col` AS code FROM `$table`");
    while ($row = $r->fetch_assoc())
        if (preg_match('/(\d+)$/', (string)($row['code'] ?? ''), $m))
            $max = max($max, (int)$m[1]);
    return $max + 1;
}

/* ============================================================  SEED  */
function tableCount(mysqli $conn, string $table): int
{
    return (int)($conn->query("SELECT COUNT(*) AS t FROM {$table}")->fetch_assoc()['t'] ?? 0);
}

function seedUsers(mysqli $conn): void
{
    if (tableCount($conn,'users') > 0) return;
    $stmt = $conn->prepare("INSERT INTO users (user_id,username,password_hash,full_name,role,email,contact,is_online) VALUES (?,?,?,?,?,?,?,0)");
    $year = date('Y');
    $i = 1;
    foreach ([
        ["CellyG",    "captain123",   "Celina G.",  "captain",   "celina@barangay.gov.ph",  "+63 998 111 0001"],
        ["Yunisss_a", "barangay123",  "Eunice A.",  "secretary", "eunice@barangay.gov.ph",  "+63 912 345 6789"],
        ["Kzyn013",   "treasurer123", "Kizeyn L.",  "treasurer", "kizeyn@barangay.gov.ph",  "+63 917 222 3333"],
    ] as [$u,$p,$fn,$r,$e,$c]) {
        $uid = 'USR-' . $year . '-' . str_pad((string)$i, 6, '0', STR_PAD_LEFT);
        $h = password_hash($p, PASSWORD_BCRYPT);
        $stmt->bind_param("sssssss",$uid,$u,$h,$fn,$r,$e,$c);
        $stmt->execute();
        $i++;
    }
}

function seedHouseholds(mysqli $conn): void
{
    if (tableCount($conn,'households') > 0) return;
    $stmt = $conn->prepare("INSERT INTO households (household_id,head_name,address,members) VALUES (?,?,?,?)");
    foreach ([
        ["HOU-2023-000001","Eunice P.",  "Zone 2, Disneyland",4],
        ["HOU-2023-000002","Kizeyn L.",  "Zone 3, Disneyland",5],
        ["HOU-2023-000003","Viene S.",   "Zone 4, Disneyland",2],
        ["HOU-2023-000004","Ghincel L.", "Zone 1, Disneyland",4],
    ] as [$c,$h,$a,$m]) { $stmt->bind_param("sssi",$c,$h,$a,$m); $stmt->execute(); }
}

function seedResidents(mysqli $conn): void
{
    if (tableCount($conn,'residents') > 0) return;
    $stmt = $conn->prepare("INSERT INTO residents (resident_id,full_name,address,household_id,zone_name,status,created_at) VALUES (?,?,?,?,?,?,?)");
    foreach ([
        ["RES-2023-000001","Eunice P.",     "123 Mabini St.",     "HOU-2023-000001","Zone 2","Active","2026-04-08 08:00:00"],
        ["RES-2023-000002","Kizeyn L.",     "45 Rizal Ave.",      "HOU-2023-000002","Zone 3","Active","2026-04-08 09:00:00"],
        ["RES-2023-000003","Viene S.",      "78 Luna St.",        "HOU-2023-000003","Zone 4","Active","2026-04-07 10:00:00"],
        ["RES-2023-000004","Ghincel L.",    "12 Bonifacio Blvd.", "HOU-2023-000004","Zone 1","Active","2026-04-06 11:00:00"],
        ["RES-2023-000005","Juan dela Cruz","89 Aguinaldo St.",   null,             "Zone 5","Active","2026-04-05 12:00:00"],
    ] as [$c,$fn,$a,$hh,$z,$s,$dt]) { $stmt->bind_param("sssssss",$c,$fn,$a,$hh,$z,$s,$dt); $stmt->execute(); }
}

function seedDocuments(mysqli $conn): void
{
    if (tableCount($conn,'documents') > 0) return;
    $stmt = $conn->prepare("INSERT INTO documents (request_id,resident_name,document_type,date_requested,status) VALUES (?,?,?,?,?)");
    foreach ([
        ["DOC-2023-000001","Eunice P.",   "Barangay Clearance",       "2026-04-20","Pending"],
        ["DOC-2023-000002","Kizeyn L.",   "Business Permit",          "2026-05-25","Approved"],
        ["DOC-2023-000003","Viene S.",    "Barangay Clearance",       "2026-04-27","Rejected"],
        ["DOC-2023-000004","Ghincel L.",  "Business Permit",          "2026-06-17","Approved"],
        ["DOC-2023-000005","Maria Santos","Certificate of Residency", "2026-04-08","Pending"],
        ["DOC-2023-000006","Pedro Reyes", "Barangay Indigency",       "2026-04-07","Pending"],
    ] as [$c,$n,$t,$d,$s]) { $stmt->bind_param("sssss",$c,$n,$t,$d,$s); $stmt->execute(); }
}

function seedSettings(mysqli $conn): void
{
    if (tableCount($conn,'barangay')===0)
        $conn->query("INSERT INTO barangay (name,city,province,zip,address,contact,email)
            VALUES ('Barangay Maligaya','Quezon City','Metro Manila','1105',
                    'Barangay Hall, Mabini Street, Zone 2','+63 998 000 1111','maligaya@barangay.gov.ph')");
    if (tableCount($conn,'document_settings')===0)
        $conn->query("INSERT INTO document_settings (header,signatory)
            VALUES ('Republic of the Philippines | Barangay Maligaya','Celina G.')");
    if (tableCount($conn,'system_settings')===0)
        $conn->query("INSERT INTO system_settings (language,date_format) VALUES ('Filipino','MM/DD/YYYY')");
}

/* ============================================================  SETTINGS  */
function defaultSettings(): array {
    return [
        "barangay"=>["name"=>"Barangay Maligaya","city"=>"Quezon City","province"=>"Metro Manila",
                     "zip"=>"1105","address"=>"Barangay Hall, Mabini Street, Zone 2",
                     "contact"=>"+63 998 000 1111","email"=>"maligaya@barangay.gov.ph"],
        "document"=>["header"=>"Republic of the Philippines | Barangay Maligaya","signatory"=>"Celina G."],
        "system"  =>["language"=>"Filipino","dateFormat"=>"MM/DD/YYYY"],
    ];
}

function getSetting(mysqli $conn, string $key, mixed $fallback=null): mixed
{
    if ($key==="barangay") {
        $row=$conn->query("SELECT name,city,province,zip,address,contact,email FROM barangay LIMIT 1")->fetch_assoc();
        return $row ? ["name"=>$row["name"],"city"=>$row["city"],"province"=>$row["province"],
                       "zip"=>$row["zip"],"address"=>$row["address"],"contact"=>$row["contact"],"email"=>$row["email"]] : $fallback;
    }
    if ($key==="document") {
        $row=$conn->query("SELECT header,signatory FROM document_settings LIMIT 1")->fetch_assoc();
        return $row ? ["header"=>$row["header"],"signatory"=>$row["signatory"]] : $fallback;
    }
    if ($key==="system") {
        $row=$conn->query("SELECT language,date_format FROM system_settings LIMIT 1")->fetch_assoc();
        return $row ? ["language"=>$row["language"],"dateFormat"=>$row["date_format"]] : $fallback;
    }
    return $fallback;
}

function getAllSettings(mysqli $conn): array {
    $d=defaultSettings();
    return ["barangay"=>getSetting($conn,"barangay",$d["barangay"]),
            "document"=>getSetting($conn,"document",$d["document"]),
            "system"  =>getSetting($conn,"system",  $d["system"])];
}

function setSetting(mysqli $conn, string $key, mixed $value): void
{
    if (!is_array($value)) return;
    if ($key==="barangay") {
        $n=$conn->real_escape_string((string)($value["name"]??""));
        $ci=$conn->real_escape_string((string)($value["city"]??""));
        $pr=$conn->real_escape_string((string)($value["province"]??""));
        $z=$conn->real_escape_string((string)($value["zip"]??""));
        $a=$conn->real_escape_string((string)($value["address"]??""));
        $co=$conn->real_escape_string((string)($value["contact"]??""));
        $e=$conn->real_escape_string((string)($value["email"]??""));
        $ex=$conn->query("SELECT id FROM barangay LIMIT 1")->fetch_assoc();
        if ($ex) $conn->query("UPDATE barangay SET name='$n',city='$ci',province='$pr',zip='$z',address='$a',contact='$co',email='$e' WHERE id={$ex['id']}");
        else     $conn->query("INSERT INTO barangay (name,city,province,zip,address,contact,email) VALUES ('$n','$ci','$pr','$z','$a','$co','$e')");
        return;
    }
    if ($key==="document") {
        $h=$conn->real_escape_string((string)($value["header"]??""));
        $s=$conn->real_escape_string((string)($value["signatory"]??""));
        $ex=$conn->query("SELECT id FROM document_settings LIMIT 1")->fetch_assoc();
        if ($ex) $conn->query("UPDATE document_settings SET header='$h',signatory='$s' WHERE id={$ex['id']}");
        else     $conn->query("INSERT INTO document_settings (header,signatory) VALUES ('$h','$s')");
        return;
    }
    if ($key==="system") {
        $l=$conn->real_escape_string((string)($value["language"]??"Filipino"));
        $df=$conn->real_escape_string((string)($value["dateFormat"]??"MM/DD/YYYY"));
        $ex=$conn->query("SELECT id FROM system_settings LIMIT 1")->fetch_assoc();
        if ($ex) $conn->query("UPDATE system_settings SET language='$l',date_format='$df' WHERE id={$ex['id']}");
        else     $conn->query("INSERT INTO system_settings (language,date_format) VALUES ('$l','$df')");
        return;
    }
}

/* ============================================================  CODE GEN  */
/**
 * Generate next code for a table/column using PREFIX+YEAR+6-digit sequence.
 * Scans both live and archive tables to avoid reuse.
 */
function nextCode(mysqli $conn, string $table, string $column, string $prefix): string
{
    $max = 0;
    $archiveMap = [
        'residents'  => ['archived_residents',  'resident_id'],
        'documents'  => ['archived_documents',  'request_id'],
        'households' => null,
        'users'      => null,
    ];

    $scanTables = [[$table, $column]];
    if (isset($archiveMap[$table]) && $archiveMap[$table])
        $scanTables[] = $archiveMap[$table];

    foreach ($scanTables as [$t, $col]) {
        $chk = $conn->query("SHOW COLUMNS FROM `$t` LIKE '$col'");
        if (!$chk || $chk->num_rows === 0) continue;
        $r = $conn->query("SELECT `{$col}` AS code FROM `{$t}`");
        while ($row = $r->fetch_assoc())
            if (preg_match('/(\d+)$/', (string)($row["code"] ?? ""), $m))
                $max = max($max, (int)$m[1]);
    }
    return $prefix . str_pad((string)($max + 1), 6, "0", STR_PAD_LEFT);
}

/* ============================================================  FETCH  */
function fetchResidents(mysqli $conn): array
{
    $result=$conn->query(
        "SELECT r.resident_id,r.full_name,r.birthday,r.gender,r.civil_status,
                r.address,r.contact,r.household_id,r.zone_name,r.status,r.created_at,
                h.head_name AS household_head
         FROM residents r
         LEFT JOIN households h ON r.household_id=h.household_id
         ORDER BY r.created_at DESC,r.resident_id DESC");
    $rows=[];
    while ($row=$result->fetch_assoc()) {
        $rows[]=[
            "dbId"       =>$row["resident_id"],
            "id"         =>$row["resident_id"],
            "fullName"   =>$row["full_name"],
            "birthday"   =>$row["birthday"]??"",
            "gender"     =>$row["gender"]??"",
            "civilStatus"=>$row["civil_status"]??"",
            "address"    =>$row["address"],
            "contact"    =>$row["contact"]??"",
            "householdId"=>$row["household_id"],
            "household"  =>$row["household_id"]??"",
            "zone"       =>$row["zone_name"],
            "status"     =>$row["status"],
            "createdAt"  =>substr((string)$row["created_at"],0,10),
            "archived"   =>false,
        ];
    }
    $arch=$conn->query(
        "SELECT archive_resident_id,resident_id,full_name,birthday,gender,civil_status,
                address,contact,household,zone_name,archived_at
         FROM archived_residents ORDER BY archived_at DESC,archive_resident_id DESC");
    while ($row=$arch->fetch_assoc()) {
        $rows[]=[
            "dbId"       =>$row["resident_id"],
            "id"         =>$row["resident_id"],
            "archiveId"  =>$row["archive_resident_id"],
            "fullName"   =>$row["full_name"],
            "birthday"   =>$row["birthday"]??"",
            "gender"     =>$row["gender"]??"",
            "civilStatus"=>$row["civil_status"]??"",
            "address"    =>$row["address"],
            "contact"    =>$row["contact"]??"",
            "householdId"=>null,
            "household"  =>$row["household"]??"",
            "zone"       =>$row["zone_name"],
            "status"     =>"Archived",
            "createdAt"  =>substr((string)$row["archived_at"],0,10),
            "archived"   =>true,
            "archivedAt" =>$row["archived_at"]??"",
        ];
    }
    return $rows;
}

function fetchHouseholds(mysqli $conn): array
{
    $result=$conn->query(
        "SELECT h.household_id,h.head_name,h.address,
                COUNT(r.resident_id) AS resident_count
         FROM households h
         LEFT JOIN residents r ON r.household_id=h.household_id
         GROUP BY h.household_id
         ORDER BY h.household_id DESC");
    $rows=[];
    while ($row=$result->fetch_assoc()) {
        $rows[]=[
            "dbId"   =>$row["household_id"],
            "id"     =>$row["household_id"],
            "head"   =>$row["head_name"],
            "address"=>$row["address"],
            "members"=>(int)$row["resident_count"],
        ];
    }
    return $rows;
}

function fetchDocuments(mysqli $conn): array
{
    $result=$conn->query(
        "SELECT d.request_id,d.resident_name,d.document_type,d.date_requested,
                d.status,d.notes,d.rejection_reason,d.released_at,
                d.released_by,d.processed_by,
                (d.proof_photo IS NOT NULL) AS has_proof,
                d.recipient_name,d.relationship_to_requester,
                rb.full_name AS released_by_name,
                pb.full_name AS processed_by_name
         FROM documents d
         LEFT JOIN users rb ON d.released_by=rb.user_id
         LEFT JOIN users pb ON d.processed_by=pb.user_id
         ORDER BY d.date_requested DESC,d.request_id DESC");
    $rows=[];
    while ($row=$result->fetch_assoc()) {
        $rows[]=[
            "dbId"                   =>$row["request_id"],
            "id"                     =>$row["request_id"],
            "name"                   =>$row["resident_name"],
            "type"                   =>$row["document_type"],
            "dateRequested"          =>$row["date_requested"],
            "status"                 =>$row["status"],
            "notes"                  =>$row["notes"]??"",
            "rejectionReason"        =>$row["rejection_reason"]??"",
            "releasedAt"             =>$row["released_at"]??"",
            "releasedBy"             =>$row["released_by_name"]??"",
            "processedBy"            =>$row["processed_by_name"]??"",
            "hasProof"               =>(bool)$row["has_proof"],
            "recipientName"          =>$row["recipient_name"]??"",
            "relationshipToRequester"=>$row["relationship_to_requester"]??"",
            "archived"               =>false,
        ];
    }
    $arch=$conn->query(
        "SELECT archive_doc_id,request_id,resident_name,document_type,date_requested,status,
                notes,rejection_reason,released_at,released_by_name,processed_by_name,
                recipient_name,relationship_to_requester,
                (proof_photo IS NOT NULL) AS has_proof,
                archived_at
         FROM archived_documents ORDER BY archived_at DESC,archive_doc_id DESC");
    while ($row=$arch->fetch_assoc()) {
        $rows[]=[
            "dbId"                   =>$row["request_id"],
            "id"                     =>$row["request_id"],
            "archiveId"              =>$row["archive_doc_id"],
            "name"                   =>$row["resident_name"],
            "type"                   =>$row["document_type"],
            "dateRequested"          =>$row["date_requested"],
            "status"                 =>$row["status"],
            "notes"                  =>$row["notes"]??"",
            "rejectionReason"        =>$row["rejection_reason"]??"",
            "releasedAt"             =>$row["released_at"]??"",
            "releasedBy"             =>$row["released_by_name"]??"",
            "processedBy"            =>$row["processed_by_name"]??"",
            "hasProof"               =>(bool)$row["has_proof"],
            "recipientName"          =>$row["recipient_name"]??"",
            "relationshipToRequester"=>$row["relationship_to_requester"]??"",
            "archived"               =>true,
            "archivedAt"             =>$row["archived_at"]??"",
        ];
    }
    return $rows;
}

function fetchUsers(mysqli $conn): array
{
    $result=$conn->query("SELECT user_id,username,full_name,role,email,contact,is_online,
            (profile_photo IS NOT NULL) AS has_photo FROM users ORDER BY user_id ASC");
    $rows=[];
    while ($row=$result->fetch_assoc()) {
        $rows[]=[
            "dbId"    =>$row["user_id"],
            "id"      =>$row["user_id"],
            "username"=>$row["username"],
            "fullName"=>$row["full_name"],
            "role"    =>$row["role"],
            "email"   =>$row["email"],
            "contact" =>$row["contact"],
            "isOnline"=>(bool)$row["is_online"],
            "isActive"=>true,       // always true since is_active column was removed
            "hasPhoto"=>(bool)$row["has_photo"],
            "position"=>ROLES[$row["role"]]??ucfirst($row["role"]),
            "status"  =>$row["is_online"]?"Active Now":"Offline",
        ];
    }
    return $rows;
}

function buildNotifications(mysqli $conn): array
{
    $p=(int)($conn->query("SELECT COUNT(*) AS t FROM documents WHERE status='Pending'")->fetch_assoc()["t"]??0);
    $n=(int)($conn->query("SELECT COUNT(*) AS t FROM residents WHERE created_at>=DATE_SUB(CURDATE(),INTERVAL 7 DAY)")->fetch_assoc()["t"]??0);
    return ["$p document request(s) need review.","$n new resident(s) were added this week.","Backup reminder: export a fresh backup before large updates."];
}

function bootstrapPayload(mysqli $conn, string $userId): array
{
    $u=$conn->prepare("SELECT user_id,username,full_name,role,email,contact,(profile_photo IS NOT NULL) AS has_photo FROM users WHERE user_id=?");
    $u->bind_param("s",$userId); $u->execute();
    $me=$u->get_result()->fetch_assoc();
    return [
        "residents"    =>fetchResidents($conn),
        "households"   =>fetchHouseholds($conn),
        "documents"    =>fetchDocuments($conn),
        "users"        =>fetchUsers($conn),
        "settings"     =>getAllSettings($conn),
        "notifications"=>buildNotifications($conn),
        "me"=>$me?["dbId"=>$me["user_id"],"username"=>$me["username"],"fullName"=>$me["full_name"],
                   "role"=>$me["role"],"position"=>ROLES[$me["role"]]??ucfirst($me["role"]),
                   "email"=>$me["email"],"contact"=>$me["contact"],"hasPhoto"=>(bool)$me["has_photo"]]:null,
    ];
}

function replaceTableFromBackup(mysqli $conn, string $table, array $columns, array $rows): void
{
    $conn->query("DELETE FROM {$table}");
    if ($rows===[]) return;
    $ph=implode(", ",array_fill(0,count($columns),"?"));
    $stmt=$conn->prepare("INSERT INTO {$table} (".implode(", ",$columns).") VALUES ($ph)");
    foreach ($rows as $row) {
        $values=[]; $types="";
        foreach ($columns as $col) {
            $v=$row[$col]??null; $types.=is_int($v)?"i":"s"; $values[]=is_int($v)?$v:(string)($v??"");
        }
        $refs=[$types]; foreach ($values as $i=>$_) $refs[]=&$values[$i];
        call_user_func_array([$stmt,"bind_param"],$refs); $stmt->execute();
    }
}
