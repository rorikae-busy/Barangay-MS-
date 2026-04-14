<?php
declare(strict_types=1);

session_start();
header("Content-Type: application/json; charset=utf-8");

require __DIR__ . "/db.php";

function jsonResponse(array $payload, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function requestData(): array
{
    $raw = file_get_contents("php://input");
    if ($raw) { $d = json_decode($raw, true); if (is_array($d)) return $d; }
    return $_POST ?: [];
}

function requireAuth(): string
{
    if (empty($_SESSION["user_id"]))
        jsonResponse(["success" => false, "error" => "Unauthorized. Please log in."], 401);
    return (string) $_SESSION["user_id"];
}

function requireFields(array $data, array $fields): void
{
    foreach ($fields as $f)
        if (!array_key_exists($f, $data) || trim((string)$data[$f]) === "")
            jsonResponse(["success" => false, "error" => "Missing field: {$f}"], 422);
}

try {
    $conn     = db();
    $resource = $_GET["resource"] ?? "bootstrap";
    $data     = requestData();

    switch ($resource) {

        // ── BOOTSTRAP ─────────────────────────────────────────────────────────
        case "bootstrap":
            $userId = requireAuth();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── RESIDENT SAVE ─────────────────────────────────────────────────────
        case "resident-save":
            requireAuth();
            requireFields($data, ["fullName", "address", "zone", "status"]);

            // householdId now holds household_id (string) or null
            $householdId = !empty($data["householdId"]) ? (string)$data["householdId"] : null;

            $birthday    = !empty($data["birthday"]) ? $data["birthday"] : null;
            $gender      = $data["gender"]      ?? "";
            $civilStatus = $data["civilStatus"] ?? "";
            $contact     = $data["contact"]     ?? "";

            if (!empty($data["dbId"])) {
                // UPDATE — dbId is the resident_id string
                $resId = (string)$data["dbId"];

                // Get old household_id before updating (for member count update)
                $oldHq = $conn->prepare("SELECT household_id FROM residents WHERE resident_id = ?");
                $oldHq->bind_param("s", $resId);
                $oldHq->execute();
                $oldRow = $oldHq->get_result()->fetch_assoc();
                $oldHouseholdId = $oldRow ? $oldRow["household_id"] : null;

                $stmt = $conn->prepare(
                    "UPDATE residents SET full_name=?,birthday=?,gender=?,civil_status=?,
                     address=?,contact=?,household_id=?,zone_name=?,status=?
                     WHERE resident_id=?"
                );
                $stmt->bind_param("ssssssssss",
                    $data["fullName"], $birthday, $gender, $civilStatus,
                    $data["address"], $contact, $householdId,
                    $data["zone"], $data["status"], $resId
                );
                $stmt->execute();

                // Update member counts if household changed
                if ($oldHouseholdId !== $householdId) {
                    foreach (array_filter([$oldHouseholdId, $householdId]) as $hc) {
                        $esc = $conn->real_escape_string($hc);
                        $conn->query("UPDATE households SET members=(SELECT COUNT(*) FROM residents WHERE household_id='$esc') WHERE household_id='$esc'");
                    }
                }
            } else {
                // INSERT
                $code = nextCode($conn, "residents", "resident_id", "RES-" . date("Y") . "-");
                $stmt = $conn->prepare(
                    "INSERT INTO residents
                     (resident_id,full_name,birthday,gender,civil_status,address,contact,household_id,zone_name,status,created_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,NOW())"
                );
                $stmt->bind_param("ssssssssss",
                    $code, $data["fullName"], $birthday, $gender, $civilStatus,
                    $data["address"], $contact, $householdId, $data["zone"], $data["status"]
                );
                $stmt->execute();

                if ($householdId) {
                    $esc = $conn->real_escape_string($householdId);
                    $conn->query("UPDATE households SET members=(SELECT COUNT(*) FROM residents WHERE household_id='$esc') WHERE household_id='$esc'");
                }
            }

            $userId = requireAuth();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── RESIDENT ARCHIVE ──────────────────────────────────────────────────
        case "resident-archive":
            requireAuth();
            requireFields($data, ["dbId"]);
            $resId = (string)$data["dbId"];
            $conn->begin_transaction();
            try {
                $sel = $conn->prepare(
                    "SELECT resident_id,full_name,birthday,gender,civil_status,
                            address,contact,household_id,zone_name,status
                     FROM residents WHERE resident_id=?"
                );
                $sel->bind_param("s", $resId);
                $sel->execute();
                $r = $sel->get_result()->fetch_assoc();
                if (!$r) jsonResponse(["success" => false, "error" => "Resident not found."], 404);

                // store display label (household_id) as the text household field
                $hhLabel = $r["household_id"] ?? "";

                // Generate archive ID
                $archId = nextCode($conn, "archived_residents", "archive_resident_id", "ARC-RES-" . date("Y") . "-");

                $ins = $conn->prepare(
                    "INSERT INTO archived_residents
                     (archive_resident_id,resident_id,full_name,birthday,gender,civil_status,
                      address,contact,household,zone_name,status)
                     VALUES (?,?,?,?,?,?,?,?,?,?,'Archived')"
                );
                $ins->bind_param("ssssssssss",
                    $archId,$r["resident_id"],$r["full_name"],$r["birthday"],
                    $r["gender"],$r["civil_status"],$r["address"],
                    $r["contact"],$hhLabel,$r["zone_name"]
                );
                $ins->execute();

                $del = $conn->prepare("DELETE FROM residents WHERE resident_id=?");
                $del->bind_param("s", $resId);
                $del->execute();

                // Update member count
                if ($r["household_id"]) {
                    $esc = $conn->real_escape_string($r["household_id"]);
                    $conn->query("UPDATE households SET members=(SELECT COUNT(*) FROM residents WHERE household_id='$esc') WHERE household_id='$esc'");
                }

                $conn->commit();
            } catch (Throwable $e) { $conn->rollback(); throw $e; }
            $userId = requireAuth();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── RESIDENT RESTORE ──────────────────────────────────────────────────
        case "resident-restore":
            requireAuth();
            requireFields($data, ["dbId"]);
            $resId = (string)$data["dbId"];
            $conn->begin_transaction();
            try {
                $sel = $conn->prepare(
                    "SELECT archive_resident_id,resident_id,full_name,birthday,gender,civil_status,
                            address,contact,household,zone_name
                     FROM archived_residents WHERE resident_id=?"
                );
                $sel->bind_param("s", $resId);
                $sel->execute();
                $r = $sel->get_result()->fetch_assoc();
                if (!$r) jsonResponse(["success" => false, "error" => "Archived resident not found."], 404);

                // Resolve household_id FK (archived stores the id as text)
                $hhId = null;
                if (!empty($r["household"])) {
                    $hq = $conn->prepare("SELECT household_id FROM households WHERE household_id=? LIMIT 1");
                    $hq->bind_param("s", $r["household"]);
                    $hq->execute();
                    $hr = $hq->get_result()->fetch_assoc();
                    if ($hr) $hhId = $hr["household_id"];
                }

                $ins = $conn->prepare(
                    "INSERT INTO residents
                     (resident_id,full_name,birthday,gender,civil_status,
                      address,contact,household_id,zone_name,status,created_at)
                     VALUES (?,?,?,?,?,?,?,?,?,'Active',NOW())"
                );
                $ins->bind_param("sssssssss",
                    $r["resident_id"],$r["full_name"],$r["birthday"],
                    $r["gender"],$r["civil_status"],$r["address"],
                    $r["contact"],$hhId,$r["zone_name"]
                );
                $ins->execute();

                $del = $conn->prepare("DELETE FROM archived_residents WHERE archive_resident_id=?");
                $del->bind_param("s", $r["archive_resident_id"]);
                $del->execute();

                $conn->commit();
            } catch (Throwable $e) { $conn->rollback(); throw $e; }
            $userId = requireAuth();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── HOUSEHOLD SAVE ────────────────────────────────────────────────────
        case "household-save":
            requireAuth();
            requireFields($data, ["head", "address"]);

            if (!empty($data["dbId"])) {
                $hhId = (string)$data["dbId"];
                $stmt = $conn->prepare("UPDATE households SET head_name=?,address=? WHERE household_id=?");
                $stmt->bind_param("sss", $data["head"], $data["address"], $hhId);
                $stmt->execute();
            } else {
                $code = nextCode($conn, "households", "household_id", "HOU-" . date("Y") . "-");
                $stmt = $conn->prepare("INSERT INTO households (household_id,head_name,address,members) VALUES (?,?,?,0)");
                $stmt->bind_param("sss", $code, $data["head"], $data["address"]);
                $stmt->execute();
            }
            $userId = requireAuth();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── HOUSEHOLD DELETE ──────────────────────────────────────────────────
        case "household-delete":
            requireAuth();
            requireFields($data, ["dbId"]);
            $hhId = (string)$data["dbId"];

            // Unlink residents (set FK to NULL)
            $ul = $conn->prepare("UPDATE residents SET household_id=NULL WHERE household_id=?");
            $ul->bind_param("s", $hhId);
            $ul->execute();

            $del = $conn->prepare("DELETE FROM households WHERE household_id=?");
            $del->bind_param("s", $hhId);
            $del->execute();
            $userId = requireAuth();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── DOCUMENT SAVE ─────────────────────────────────────────────────────
        case "document-save":
            $userId = requireAuth();
            requireFields($data, ["status"]);

            if (!empty($data["dbId"])) {
                $reqId = (string)$data["dbId"];
                $chk = $conn->prepare("SELECT status,released_at FROM documents WHERE request_id=?");
                $chk->bind_param("s", $reqId);
                $chk->execute();
                $chkRow = $chk->get_result()->fetch_assoc();

                $allowReleasedEdit = !empty($data["allowReleasedEdit"]) && $data["allowReleasedEdit"] === true;
                if ($chkRow && !empty($chkRow["released_at"]) && !$allowReleasedEdit)
                    jsonResponse(["success" => false, "error" => "Released documents cannot be edited."], 422);

                $newStatus = $data["status"];
                if ($newStatus === "Released")
                    jsonResponse(["success" => false, "error" => "Use the Release button to release a document."], 422);

                $rejectionReason = ($newStatus === "Rejected") ? ($data["rejectionReason"] ?? "") : null;

                if ($allowReleasedEdit && !empty($chkRow["released_at"])) {
                    $stmt = $conn->prepare(
                        "UPDATE documents SET status=?,rejection_reason=?,processed_by=?,
                         released_at=NULL,released_by=NULL,recipient_name=NULL,
                         relationship_to_requester=NULL,proof_photo=NULL,proof_photo_mime=NULL
                         WHERE request_id=?"
                    );
                    $stmt->bind_param("ssss", $newStatus, $rejectionReason, $userId, $reqId);
                } else {
                    $stmt = $conn->prepare(
                        "UPDATE documents SET status=?,rejection_reason=?,processed_by=? WHERE request_id=?"
                    );
                    $stmt->bind_param("ssss", $newStatus, $rejectionReason, $userId, $reqId);
                }
                $stmt->execute();
            } else {
                requireFields($data, ["name", "type", "dateRequested"]);
                $notes = $data["notes"] ?? "";
                $code  = nextCode($conn, "documents", "request_id", "DOC-" . date("Y") . "-");
                $stmt  = $conn->prepare(
                    "INSERT INTO documents (request_id,resident_name,document_type,date_requested,status,notes)
                     VALUES (?,?,?,?,?,?)"
                );
                $stmt->bind_param("ssssss", $code, $data["name"], $data["type"], $data["dateRequested"], $data["status"], $notes);
                $stmt->execute();
            }
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── DOCUMENT PROOF UPLOAD ─────────────────────────────────────────────
        case "document-proof":
            $userId = requireAuth();
            $reqId = trim((string)($_POST["dbId"] ?? ""));
            if (!$reqId) jsonResponse(["success" => false, "error" => "Missing document ID."], 422);
            if (empty($_FILES["proof"])) jsonResponse(["success" => false, "error" => "No file uploaded."], 422);

            $file = $_FILES["proof"];
            $mime = mime_content_type($file["tmp_name"]);
            if (!in_array($mime, ["image/jpeg","image/png","image/gif","image/webp"], true))
                jsonResponse(["success" => false, "error" => "Only JPG, PNG, GIF, WEBP allowed."], 422);
            if ($file["size"] > 5*1024*1024)
                jsonResponse(["success" => false, "error" => "Image must be under 5 MB."], 422);

            $photoData = file_get_contents($file["tmp_name"]);
            $stmt = $conn->prepare("UPDATE documents SET proof_photo=?,proof_photo_mime=? WHERE request_id=?");
            $null = null;
            $stmt->bind_param("bss", $null, $mime, $reqId);
            $stmt->send_long_data(0, $photoData);
            $stmt->execute();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── DOCUMENT PROOF GET ────────────────────────────────────────────────
        case "document-proof-get":
            requireAuth();
            $reqId = trim((string)($_GET["docId"] ?? ""));
            if (!$reqId) { http_response_code(404); exit; }
            $stmt = $conn->prepare("SELECT proof_photo,proof_photo_mime FROM documents WHERE request_id=?");
            $stmt->bind_param("s", $reqId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if (!$row || !$row["proof_photo"]) { http_response_code(404); exit; }
            header("Content-Type: ".$row["proof_photo_mime"]);
            header("Cache-Control: max-age=3600");
            echo $row["proof_photo"]; exit;

        // ── ARCHIVED DOCUMENT PROOF GET ───────────────────────────────────────
        case "archived-proof-get":
            requireAuth();
            $reqId = trim((string)($_GET["docId"] ?? ""));
            if (!$reqId) { http_response_code(404); exit; }
            $stmt = $conn->prepare("SELECT proof_photo,proof_photo_mime FROM archived_documents WHERE request_id=?");
            $stmt->bind_param("s", $reqId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if (!$row || !$row["proof_photo"]) { http_response_code(404); exit; }
            header("Content-Type: ".$row["proof_photo_mime"]);
            header("Cache-Control: max-age=3600");
            echo $row["proof_photo"]; exit;

        // ── DOCUMENT RELEASE ──────────────────────────────────────────────────
        case "document-release":
            $userId  = requireAuth();
            $reqId = trim((string)($_POST["dbId"] ?? ""));
            if (!$reqId) jsonResponse(["success" => false, "error" => "Missing document ID."], 422);

            $recipientName           = trim((string)($_POST["recipientName"] ?? ""));
            $relationshipToRequester = trim((string)($_POST["relationshipToRequester"] ?? ""));
            if (!$recipientName)           jsonResponse(["success" => false, "error" => "Recipient full name is required."], 422);
            if (!$relationshipToRequester) jsonResponse(["success" => false, "error" => "Relationship to requester is required."], 422);

            $chk = $conn->prepare("SELECT status,released_at FROM documents WHERE request_id=?");
            $chk->bind_param("s", $reqId);
            $chk->execute();
            $chkRow = $chk->get_result()->fetch_assoc();
            if (!$chkRow) jsonResponse(["success" => false, "error" => "Document not found."], 404);
            if (!empty($chkRow["released_at"])) jsonResponse(["success" => false, "error" => "Document is already released."], 422);

            $stmt = $conn->prepare(
                "UPDATE documents SET released_at=NOW(),released_by=?,processed_by=?,
                 recipient_name=?,relationship_to_requester=? WHERE request_id=?"
            );
            $stmt->bind_param("sssss", $userId, $userId, $recipientName, $relationshipToRequester, $reqId);
            $stmt->execute();

            if (!empty($_FILES["proof"])) {
                $file = $_FILES["proof"];
                $mime = mime_content_type($file["tmp_name"]);
                if (!in_array($mime, ["image/jpeg","image/png","image/gif","image/webp"], true))
                    jsonResponse(["success" => false, "error" => "Only JPG, PNG, GIF, WEBP allowed."], 422);
                if ($file["size"] > 5*1024*1024)
                    jsonResponse(["success" => false, "error" => "Image must be under 5 MB."], 422);
                $photoData = file_get_contents($file["tmp_name"]);
                $pstmt = $conn->prepare("UPDATE documents SET proof_photo=?,proof_photo_mime=? WHERE request_id=?");
                $null  = null;
                $pstmt->bind_param("bss", $null, $mime, $reqId);
                $pstmt->send_long_data(0, $photoData);
                $pstmt->execute();
            }
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── DOCUMENT ARCHIVE ──────────────────────────────────────────────────
        case "document-archive":
            requireAuth();
            requireFields($data, ["dbId"]);
            $reqId = (string)$data["dbId"];
            $conn->begin_transaction();
            try {
                $sel = $conn->prepare(
                    "SELECT d.request_id,d.resident_name,d.document_type,d.date_requested,
                            d.status,d.notes,d.rejection_reason,d.released_at,
                            d.recipient_name,d.relationship_to_requester,
                            d.proof_photo,d.proof_photo_mime,
                            rb.full_name AS released_by_name,
                            pb.full_name AS processed_by_name
                     FROM documents d
                     LEFT JOIN users rb ON d.released_by=rb.user_id
                     LEFT JOIN users pb ON d.processed_by=pb.user_id
                     WHERE d.request_id=?"
                );
                $sel->bind_param("s", $reqId);
                $sel->execute();
                $doc = $sel->get_result()->fetch_assoc();
                if (!$doc) jsonResponse(["success" => false, "error" => "Document not found."], 404);

                // Generate archive doc ID
                $archId = nextCode($conn, "archived_documents", "archive_doc_id", "ARC-DOC-" . date("Y") . "-");

                $ins = $conn->prepare(
                    "INSERT INTO archived_documents
                     (archive_doc_id,request_id,resident_name,document_type,date_requested,status,
                      notes,rejection_reason,released_at,released_by_name,processed_by_name,
                      recipient_name,relationship_to_requester,proof_photo,proof_photo_mime)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
                );
                $nullPhoto = null;
                $ins->bind_param("sssssssssssssbs",
                    $archId,$doc["request_id"],$doc["resident_name"],$doc["document_type"],
                    $doc["date_requested"],$doc["status"],$doc["notes"],
                    $doc["rejection_reason"],$doc["released_at"],
                    $doc["released_by_name"],$doc["processed_by_name"],
                    $doc["recipient_name"],$doc["relationship_to_requester"],
                    $nullPhoto,$doc["proof_photo_mime"]
                );
                if ($doc["proof_photo"]) $ins->send_long_data(13, $doc["proof_photo"]);
                $ins->execute();

                $del = $conn->prepare("DELETE FROM documents WHERE request_id=?");
                $del->bind_param("s", $reqId);
                $del->execute();

                $conn->commit();
            } catch (Throwable $e) { $conn->rollback(); throw $e; }
            $userId = requireAuth();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── DOCUMENT RESTORE ──────────────────────────────────────────────────
        case "document-restore":
            requireAuth();
            requireFields($data, ["dbId"]);
            $reqId = (string)$data["dbId"];
            $conn->begin_transaction();
            try {
                $sel = $conn->prepare(
                    "SELECT archive_doc_id,request_id,resident_name,document_type,date_requested,status,
                            notes,rejection_reason,released_at,released_by_name,processed_by_name,
                            recipient_name,relationship_to_requester,proof_photo,proof_photo_mime
                     FROM archived_documents WHERE request_id=?"
                );
                $sel->bind_param("s", $reqId);
                $sel->execute();
                $doc = $sel->get_result()->fetch_assoc();
                if (!$doc) jsonResponse(["success" => false, "error" => "Archived document not found."], 404);

                // Resolve released_by / processed_by IDs from stored names
                $releasedById  = null;
                $processedById = null;
                foreach ([["released_by_name", &$releasedById], ["processed_by_name", &$processedById]] as [$nameCol, &$idVar]) {
                    if (!empty($doc[$nameCol])) {
                        $uq = $conn->prepare("SELECT user_id FROM users WHERE full_name=? LIMIT 1");
                        $uq->bind_param("s", $doc[$nameCol]);
                        $uq->execute();
                        $ur = $uq->get_result()->fetch_assoc();
                        if ($ur) $idVar = $ur["user_id"];
                    }
                }

                $ins = $conn->prepare(
                    "INSERT INTO documents
                     (request_id,resident_name,document_type,date_requested,status,
                      notes,rejection_reason,released_at,released_by,processed_by,
                      recipient_name,relationship_to_requester,proof_photo,proof_photo_mime)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
                );
                $nullPhoto = null;
                $ins->bind_param("ssssssssssssbs",
                    $doc["request_id"],$doc["resident_name"],$doc["document_type"],
                    $doc["date_requested"],$doc["status"],$doc["notes"],
                    $doc["rejection_reason"],$doc["released_at"],
                    $releasedById,$processedById,
                    $doc["recipient_name"],$doc["relationship_to_requester"],
                    $nullPhoto,$doc["proof_photo_mime"]
                );
                if ($doc["proof_photo"]) $ins->send_long_data(12, $doc["proof_photo"]);
                $ins->execute();

                $del = $conn->prepare("DELETE FROM archived_documents WHERE archive_doc_id=?");
                $del->bind_param("s", $doc["archive_doc_id"]);
                $del->execute();

                $conn->commit();
            } catch (Throwable $e) { $conn->rollback(); throw $e; }
            $userId = requireAuth();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── SETTINGS SAVE ─────────────────────────────────────────────────────
        case "settings-save":
            $userId = requireAuth();
            requireFields($data, ["section", "values"]);
            if (!is_array($data["values"])) jsonResponse(["success" => false, "error" => "Invalid payload."], 422);

            if ($data["section"] === "account") {
                $vals = $data["values"];
                $fields = []; $types = ""; $args = [];
                if (isset($vals["username"])) { $fields[] = "username=?";      $types .= "s"; $args[] = $vals["username"]; }
                if (isset($vals["fullName"]))  { $fields[] = "full_name=?";    $types .= "s"; $args[] = $vals["fullName"]; }
                if (isset($vals["email"]))     { $fields[] = "email=?";        $types .= "s"; $args[] = $vals["email"]; }
                if (isset($vals["contact"]))   { $fields[] = "contact=?";      $types .= "s"; $args[] = $vals["contact"]; }
                if (!empty($vals["password"])) { $fields[] = "password_hash=?";$types .= "s"; $args[] = password_hash($vals["password"], PASSWORD_BCRYPT); }
                if ($fields) {
                    $types .= "s"; $args[] = $userId;
                    $stmt = $conn->prepare("UPDATE users SET ".implode(", ",$fields)." WHERE user_id=?");
                    $refs = [$types];
                    foreach ($args as $i => $_) $refs[] = &$args[$i];
                    call_user_func_array([$stmt, "bind_param"], $refs);
                    $stmt->execute();
                }
            } else {
                $defaults = defaultSettings();
                if (!array_key_exists($data["section"], $defaults))
                    jsonResponse(["success" => false, "error" => "Unknown settings section."], 422);
                $current = getSetting($conn, $data["section"], $defaults[$data["section"]]);
                if (!is_array($current)) $current = $defaults[$data["section"]];
                setSetting($conn, $data["section"], array_merge($current, $data["values"]));
            }
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── PROFILE PHOTO UPLOAD ──────────────────────────────────────────────
        case "profile-photo":
            $userId = requireAuth();
            if (empty($_FILES["photo"])) jsonResponse(["success" => false, "error" => "No file uploaded."], 422);
            $file = $_FILES["photo"];
            $mime = mime_content_type($file["tmp_name"]);
            if (!in_array($mime, ["image/jpeg","image/png","image/gif","image/webp"], true))
                jsonResponse(["success" => false, "error" => "Only JPG, PNG, GIF, WEBP allowed."], 422);
            if ($file["size"] > 3*1024*1024) jsonResponse(["success" => false, "error" => "Image must be under 3 MB."], 422);
            $photoData = file_get_contents($file["tmp_name"]);
            $stmt = $conn->prepare("UPDATE users SET profile_photo=?,profile_photo_mime=? WHERE user_id=?");
            $null = null;
            $stmt->bind_param("bss", $null, $mime, $userId);
            $stmt->send_long_data(0, $photoData);
            $stmt->execute();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── PROFILE PHOTO GET ─────────────────────────────────────────────────
        case "profile-photo-get":
            $currentUserId = requireAuth();
            $targetId = !empty($_GET["userId"]) ? (string)$_GET["userId"] : $currentUserId;
            $stmt = $conn->prepare("SELECT profile_photo,profile_photo_mime FROM users WHERE user_id=?");
            $stmt->bind_param("s", $targetId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if (!$row || !$row["profile_photo"]) { http_response_code(404); exit; }
            header("Content-Type: ".$row["profile_photo_mime"]);
            header("Cache-Control: max-age=3600");
            echo $row["profile_photo"]; exit;

        // ── BACKUP ────────────────────────────────────────────────────────────
        case "backup":
            $userId = requireAuth();
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        // ── RESTORE ───────────────────────────────────────────────────────────
        case "restore":
            $userId = requireAuth();
            requireFields($data, ["backup"]);
            if (!is_array($data["backup"])) jsonResponse(["success" => false, "error" => "Invalid backup payload."], 422);
            $backup = $data["backup"];
            $conn->begin_transaction();
            try {
                // Disable FK checks during bulk replace
                $conn->query("SET FOREIGN_KEY_CHECKS=0");

                replaceTableFromBackup($conn, "residents",
                    ["resident_id","full_name","address","household_id","zone_name","status","created_at"],
                    array_map(fn($r) => [
                        "resident_id"  => (string)($r["id"]       ?? ""),
                        "full_name"    => (string)($r["fullName"] ?? ""),
                        "address"      => (string)($r["address"]  ?? ""),
                        "household_id" => ($r["householdId"] ?? null) ? (string)$r["householdId"] : null,
                        "zone_name"    => (string)($r["zone"]     ?? "Zone 1"),
                        "status"       => (string)($r["status"]   ?? "Active"),
                        "created_at"   => (string)(($r["createdAt"] ?? date("Y-m-d"))." 00:00:00"),
                    ], array_filter($backup["residents"] ?? [], fn($r) => empty($r["archived"]))
                ));

                replaceTableFromBackup($conn, "households",
                    ["household_id","head_name","address","members"],
                    array_map(fn($r) => [
                        "household_id" => (string)($r["id"]      ?? ""),
                        "head_name"    => (string)($r["head"]    ?? ""),
                        "address"      => (string)($r["address"] ?? ""),
                        "members"      => (int)($r["members"]    ?? 1),
                    ], $backup["households"] ?? [])
                );

                replaceTableFromBackup($conn, "documents",
                    ["request_id","resident_name","document_type","date_requested","status"],
                    array_map(fn($r) => [
                        "request_id"     => (string)($r["id"]            ?? ""),
                        "resident_name"  => (string)($r["name"]          ?? ""),
                        "document_type"  => (string)($r["type"]          ?? ""),
                        "date_requested" => (string)($r["dateRequested"] ?? date("Y-m-d")),
                        "status"         => (string)($r["status"]        ?? "Pending"),
                    ], array_filter($backup["documents"] ?? [], fn($r) => empty($r["archived"]))
                ));

                if (isset($backup["settings"]) && is_array($backup["settings"]))
                    foreach ($backup["settings"] as $key => $val) setSetting($conn, (string)$key, $val);

                $conn->query("SET FOREIGN_KEY_CHECKS=1");
                $conn->commit();
            } catch (Throwable $e) {
                $conn->query("SET FOREIGN_KEY_CHECKS=1");
                $conn->rollback(); throw $e;
            }
            jsonResponse(["success" => true, "data" => bootstrapPayload($conn, $userId)]);

        default:
            jsonResponse(["success" => false, "error" => "Unknown resource."], 404);
    }

} catch (Throwable $exception) {
    jsonResponse(["success" => false, "error" => $exception->getMessage()], 500);
}
