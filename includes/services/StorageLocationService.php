<?php
declare(strict_types=1);

/**
 * JUDICIAL TRACK — Phase 16: Physical Storage Location Hierarchy Service
 * Manages Court -> Storage Section (RECORD_SECTION / STORE_ROOM) -> Room -> Rack -> Shelf -> Optional Position.
 * Supports shared shelves (multiple bundles when no exclusive position is specified) and exclusive positions.
 */

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit('Access denied.');
}

final class StorageLocationService
{
    public const STORAGE_SECTION_TYPES = ['RECORD_SECTION', 'STORE_ROOM'];
    public const SHARED_SHELF_POSITION_CODE = '__SHELF__';

    public static function isStorageSectionType(?string $typeCode): bool
    {
        return in_array(strtoupper(trim((string) ($typeCode ?? ''))), self::STORAGE_SECTION_TYPES, true);
    }

    /**
     * Resolve or auto-provision the shared shelf-level storage_locations row for a shelf.
     * Multiple bundles may occupy a shared shelf slot simultaneously.
     */
    public static function ensureSharedShelfLocation(PDO $pdo, int $shelfId): int
    {
        $sel = $pdo->prepare(
            'SELECT location_id FROM storage_locations WHERE shelf_id = :sid AND position_code = :pc LIMIT 1'
        );
        $sel->execute([':sid' => $shelfId, ':pc' => self::SHARED_SHELF_POSITION_CODE]);
        $existing = (int) $sel->fetchColumn();
        if ($existing > 0) {
            return $existing;
        }

        $teId = (int) $pdo->query(
            "INSERT INTO tracked_entities (entity_kind) VALUES ('STORAGE_LOCATION') RETURNING tracked_entity_id"
        )->fetchColumn();

        $ins = $pdo->prepare(
            "INSERT INTO storage_locations (tracked_entity_id, entity_kind, shelf_id, position_code, position_label, is_exclusive, is_active)
             VALUES (:teid, 'STORAGE_LOCATION', :sid, :pc, 'Shelf (Shared)', FALSE, TRUE)
             ON CONFLICT (shelf_id, position_code) DO UPDATE SET is_active = TRUE
             RETURNING location_id"
        );
        $ins->execute([':teid' => $teId, ':sid' => $shelfId, ':pc' => self::SHARED_SHELF_POSITION_CODE]);
        return (int) $ins->fetchColumn();
    }

    public static function createRoom(PDO $pdo, int $courtId, int $sectionId, string $roomCode, string $roomName, int $actorUserId, ?string $ip = null): int
    {
        $code = Validator::validateCode($roomCode, 'Room Code', 50);
        $name = Validator::requireNonEmpty($roomName, 'Room Name', 120);

        $secStmt = $pdo->prepare(
            "SELECT s.section_id, s.court_id, st.type_code FROM sections s JOIN section_types st ON st.section_type_id = s.section_type_id
             WHERE s.section_id = :sid AND s.is_active = TRUE LIMIT 1"
        );
        $secStmt->execute([':sid' => $sectionId]);
        $sec = $secStmt->fetch();
        if ($sec === false || !self::isStorageSectionType((string) $sec['type_code']) || (int) $sec['court_id'] !== $courtId) {
            throw new RuntimeException('Selected section must be an active Record Section or Store Room in the specified court.');
        }

        $dup = $pdo->prepare('SELECT 1 FROM storage_rooms WHERE room_code = :c LIMIT 1');
        $dup->execute([':c' => $code]);
        if ($dup->fetchColumn() !== false) {
            throw new InvalidArgumentException('A storage room with this code already exists.');
        }

        $st = $pdo->prepare(
            'INSERT INTO storage_rooms (court_id, section_id, room_code, room_name, is_active)
             VALUES (:cid, :sid, :code, :name, TRUE) RETURNING room_id'
        );
        $st->execute([':cid' => $courtId, ':sid' => $sectionId, ':code' => $code, ':name' => $name]);
        $roomId = (int) $st->fetchColumn();

        AuditService::log($pdo, $actorUserId, 'ORGANISATION', 'STORAGE_LOCATION_CREATED', 'storage_rooms', (string) $roomId, null, [
            'level' => 'ROOM', 'court_id' => $courtId, 'section_id' => $sectionId, 'code' => $code, 'name' => $name,
        ], $ip);
        return $roomId;
    }

    public static function createRack(PDO $pdo, int $roomId, string $rackCode, string $rackLabel, int $actorUserId, ?string $ip = null): int
    {
        $code = Validator::validateCode($rackCode, 'Rack Code', 50);
        $label = Validator::requireNonEmpty($rackLabel, 'Rack Label', 120);

        $rm = $pdo->prepare('SELECT room_id, court_id, section_id, is_active FROM storage_rooms WHERE room_id = :id LIMIT 1');
        $rm->execute([':id' => $roomId]);
        $rmRow = $rm->fetch();
        if ($rmRow === false || empty($rmRow['is_active'])) {
            throw new RuntimeException('Selected room does not exist or is inactive.');
        }

        $st = $pdo->prepare(
            'INSERT INTO storage_racks (room_id, rack_code, rack_label, is_active)
             VALUES (:rid, :code, :label, TRUE) RETURNING rack_id'
        );
        $st->execute([':rid' => $roomId, ':code' => $code, ':label' => $label]);
        $rackId = (int) $st->fetchColumn();

        AuditService::log($pdo, $actorUserId, 'ORGANISATION', 'STORAGE_LOCATION_CREATED', 'storage_racks', (string) $rackId, null, [
            'level' => 'RACK', 'room_id' => $roomId, 'code' => $code, 'label' => $label,
        ], $ip);
        return $rackId;
    }

    public static function createShelf(PDO $pdo, int $rackId, string $shelfCode, string $shelfLabel, int $actorUserId, ?string $ip = null): int
    {
        $code = Validator::validateCode($shelfCode, 'Shelf Code', 50);
        $label = Validator::requireNonEmpty($shelfLabel, 'Shelf Label', 120);

        $rk = $pdo->prepare('SELECT rack_id, room_id, is_active FROM storage_racks WHERE rack_id = :id LIMIT 1');
        $rk->execute([':id' => $rackId]);
        $rkRow = $rk->fetch();
        if ($rkRow === false || empty($rkRow['is_active'])) {
            throw new RuntimeException('Selected rack does not exist or is inactive.');
        }

        $st = $pdo->prepare(
            'INSERT INTO storage_shelves (rack_id, shelf_code, shelf_label, is_active)
             VALUES (:rkid, :code, :label, TRUE) RETURNING shelf_id'
        );
        $st->execute([':rkid' => $rackId, ':code' => $code, ':label' => $label]);
        $shelfId = (int) $st->fetchColumn();

        AuditService::log($pdo, $actorUserId, 'ORGANISATION', 'STORAGE_LOCATION_CREATED', 'storage_shelves', (string) $shelfId, null, [
            'level' => 'SHELF', 'rack_id' => $rackId, 'code' => $code, 'label' => $label,
        ], $ip);
        return $shelfId;
    }

    public static function createPosition(PDO $pdo, int $shelfId, string $posCode, string $posLabel, bool $isExclusive, int $actorUserId, ?string $ip = null): int
    {
        $code = Validator::validateCode($posCode, 'Position Code', 50);
        if ($code === self::SHARED_SHELF_POSITION_CODE) {
            throw new InvalidArgumentException('Reserved position code cannot be used.');
        }
        $label = Validator::cleanString($posLabel, 120);

        $sh = $pdo->prepare('SELECT shelf_id, is_active FROM storage_shelves WHERE shelf_id = :id LIMIT 1');
        $sh->execute([':id' => $shelfId]);
        $shRow = $sh->fetch();
        if ($shRow === false || empty($shRow['is_active'])) {
            throw new RuntimeException('Selected shelf does not exist or is inactive.');
        }

        $teId = (int) $pdo->query(
            "INSERT INTO tracked_entities (entity_kind) VALUES ('STORAGE_LOCATION') RETURNING tracked_entity_id"
        )->fetchColumn();

        $st = $pdo->prepare(
            "INSERT INTO storage_locations (tracked_entity_id, entity_kind, shelf_id, position_code, position_label, is_exclusive, is_active)
             VALUES (:teid, 'STORAGE_LOCATION', :sid, :code, :label, :excl, TRUE) RETURNING location_id"
        );
        $st->bindValue(':teid', $teId, PDO::PARAM_INT);
        $st->bindValue(':sid', $shelfId, PDO::PARAM_INT);
        $st->bindValue(':code', $code, PDO::PARAM_STR);
        $st->bindValue(':label', $label === '' ? $code : $label, PDO::PARAM_STR);
        $st->bindValue(':excl', $isExclusive, PDO::PARAM_BOOL);
        $st->execute();
        $locId = (int) $st->fetchColumn();

        AuditService::log($pdo, $actorUserId, 'ORGANISATION', 'STORAGE_LOCATION_CREATED', 'storage_locations', (string) $locId, null, [
            'level' => 'POSITION', 'shelf_id' => $shelfId, 'code' => $code, 'is_exclusive' => $isExclusive,
        ], $ip);
        return $locId;
    }

    public static function setLocationActive(PDO $pdo, string $level, int $id, bool $active, int $actorUserId, ?string $ip = null): void
    {
        if (!$active) {
            $occ = match ($level) {
                'ROOM' => (int) $pdo->query("SELECT COUNT(*) FROM storage_assignments sa JOIN storage_locations sl ON sl.location_id=sa.location_id JOIN storage_shelves sh ON sh.shelf_id=sl.shelf_id JOIN storage_racks rk ON rk.rack_id=sh.rack_id WHERE rk.room_id=$id AND sa.assignment_status IN ('STORED','RETRIEVED_PENDING_DISPATCH')")->fetchColumn(),
                'RACK' => (int) $pdo->query("SELECT COUNT(*) FROM storage_assignments sa JOIN storage_locations sl ON sl.location_id=sa.location_id JOIN storage_shelves sh ON sh.shelf_id=sl.shelf_id WHERE sh.rack_id=$id AND sa.assignment_status IN ('STORED','RETRIEVED_PENDING_DISPATCH')")->fetchColumn(),
                'SHELF' => (int) $pdo->query("SELECT COUNT(*) FROM storage_assignments sa JOIN storage_locations sl ON sl.location_id=sa.location_id WHERE sl.shelf_id=$id AND sa.assignment_status IN ('STORED','RETRIEVED_PENDING_DISPATCH')")->fetchColumn(),
                'POSITION' => (int) $pdo->query("SELECT COUNT(*) FROM storage_assignments WHERE location_id=$id AND assignment_status IN ('STORED','RETRIEVED_PENDING_DISPATCH')")->fetchColumn(),
                default => throw new InvalidArgumentException('Invalid location level.'),
            };
            if ($occ > 0) {
                throw new RuntimeException('Cannot deactivate an occupied storage location. Relocate or retrieve all stored bundles first.');
            }
        }

        $sql = match ($level) {
            'ROOM'     => 'UPDATE storage_rooms SET is_active = :act WHERE room_id = :id',
            'RACK'     => 'UPDATE storage_racks SET is_active = :act WHERE rack_id = :id',
            'SHELF'    => 'UPDATE storage_shelves SET is_active = :act WHERE shelf_id = :id',
            'POSITION' => 'UPDATE storage_locations SET is_active = :act WHERE location_id = :id',
            default    => throw new InvalidArgumentException('Invalid location level.'),
        };
        $st = $pdo->prepare($sql);
        $st->bindValue(':act', $active, PDO::PARAM_BOOL);
        $st->bindValue(':id', $id, PDO::PARAM_INT);
        $st->execute();

        AuditService::log($pdo, $actorUserId, 'ORGANISATION', $active ? 'STORAGE_LOCATION_UPDATED' : 'STORAGE_LOCATION_DEACTIVATED', 'storage_locations', $level . ':' . $id, null, [
            'level' => $level, 'is_active' => $active,
        ], $ip);
    }

    /**
     * Load complete hierarchical location options for a specific storage section (for dependent dropdowns).
     *
     * @return array{rooms: array<int, array<string, mixed>>, racks: array<int, array<string, mixed>>, shelves: array<int, array<string, mixed>>, positions: array<int, array<string, mixed>>}
     */
    public static function getHierarchyForSection(PDO $pdo, int $sectionId, bool $activeOnly = true): array
    {
        $aRm = $activeOnly ? ' AND rm.is_active = TRUE' : '';
        $aRk = $activeOnly ? ' AND rk.is_active = TRUE' : '';
        $aSh = $activeOnly ? ' AND sh.is_active = TRUE' : '';
        $aPos = $activeOnly ? ' AND sl.is_active = TRUE' : '';

        $rmStmt = $pdo->prepare("SELECT rm.* FROM storage_rooms rm WHERE rm.section_id = :sid$aRm ORDER BY rm.room_name ASC");
        $rmStmt->execute([':sid' => $sectionId]);
        $rooms = $rmStmt->fetchAll();

        $rkStmt = $pdo->prepare("SELECT rk.* FROM storage_racks rk JOIN storage_rooms rm ON rm.room_id = rk.room_id WHERE rm.section_id = :sid$aRm$aRk ORDER BY rk.rack_label ASC");
        $rkStmt->execute([':sid' => $sectionId]);
        $racks = $rkStmt->fetchAll();

        $shStmt = $pdo->prepare("SELECT sh.*, rk.room_id FROM storage_shelves sh JOIN storage_racks rk ON rk.rack_id = sh.rack_id JOIN storage_rooms rm ON rm.room_id = rk.room_id WHERE rm.section_id = :sid$aRm$aRk$aSh ORDER BY sh.shelf_label ASC");
        $shStmt->execute([':sid' => $sectionId]);
        $shelves = $shStmt->fetchAll();

        $posStmt = $pdo->prepare(
            "SELECT sl.*, sh.rack_id, rk.room_id,
                    (SELECT COUNT(*) FROM storage_assignments sa WHERE sa.location_id = sl.location_id AND sa.assignment_status IN ('STORED','RETRIEVED_PENDING_DISPATCH')) AS occupied_count
             FROM storage_locations sl
             JOIN storage_shelves sh ON sh.shelf_id = sl.shelf_id
             JOIN storage_racks rk ON rk.rack_id = sh.rack_id
             JOIN storage_rooms rm ON rm.room_id = rk.room_id
             WHERE rm.section_id = :sid AND sl.position_code <> :shared$aRm$aRk$aSh$aPos
             ORDER BY sl.position_code ASC"
        );
        $posStmt->execute([':sid' => $sectionId, ':shared' => self::SHARED_SHELF_POSITION_CODE]);
        $positions = $posStmt->fetchAll();

        return compact('rooms', 'racks', 'shelves', 'positions');
    }

    /**
     * Validate a Room/Rack/Shelf/(optional Position) tuple strictly belongs to the given active storage section
     * and resolve the exact location_id (using shared shelf slot when position_id is omitted).
     *
     * @return array{location_id: int, is_exclusive: bool, label: string}
     */
    public static function validateAndResolveLocation(
        PDO $pdo,
        int $sectionId,
        int $roomId,
        int $rackId,
        int $shelfId,
        ?int $positionId = null
    ): array {
        $stmt = $pdo->prepare(
            "SELECT rm.room_id, rm.room_name, rm.is_active AS rm_act,
                    rk.rack_id, rk.rack_label, rk.is_active AS rk_act,
                    sh.shelf_id, sh.shelf_label, sh.is_active AS sh_act
             FROM storage_shelves sh
             JOIN storage_racks rk ON rk.rack_id = sh.rack_id
             JOIN storage_rooms rm ON rm.room_id = rk.room_id
             WHERE sh.shelf_id = :shid AND rk.rack_id = :rkid AND rm.room_id = :rmid AND rm.section_id = :sid
             LIMIT 1"
        );
        $stmt->execute([':shid' => $shelfId, ':rkid' => $rackId, ':rmid' => $roomId, ':sid' => $sectionId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new InvalidArgumentException('Selected Room / Rack / Shelf combination is invalid or outside your storage section.');
        }
        if (empty($row['rm_act']) || empty($row['rk_act']) || empty($row['sh_act'])) {
            throw new RuntimeException('Selected storage Room, Rack, or Shelf is inactive.');
        }

        if ($positionId !== null && $positionId > 0) {
            $pStmt = $pdo->prepare(
                'SELECT location_id, position_code, position_label, is_exclusive, is_active
                 FROM storage_locations
                 WHERE location_id = :lid AND shelf_id = :shid LIMIT 1'
            );
            $pStmt->execute([':lid' => $positionId, ':shid' => $shelfId]);
            $pRow = $pStmt->fetch();
            if ($pRow === false || empty($pRow['is_active'])) {
                throw new InvalidArgumentException('Selected storage position is invalid, inactive, or does not belong to the chosen shelf.');
            }
            $posLbl = (string) ($pRow['position_label'] ?: $pRow['position_code']);
            return [
                'location_id'  => (int) $pRow['location_id'],
                'is_exclusive' => !empty($pRow['is_exclusive']),
                'label'        => sprintf('%s / %s / %s / %s', $row['room_name'], $row['rack_label'], $row['shelf_label'], $posLbl),
            ];
        }

        $sharedId = self::ensureSharedShelfLocation($pdo, $shelfId);
        return [
            'location_id'  => $sharedId,
            'is_exclusive' => false,
            'label'        => sprintf('%s / %s / %s', $row['room_name'], $row['rack_label'], $row['shelf_label']),
        ];
    }
}
