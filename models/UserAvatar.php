<?php
declare(strict_types=1);

/**
 * SMA-Move — User Avatar Model
 *
 * Manages database persistence of profile picture metadata:
 * - Authenticated user foreign key with cascade deletion
 * - Strict role tracking (patient, caregiver, professional)
 * - Safe internal storage references (no client-controlled paths)
 * - Image dimensions, MIME type, byte size, and SHA-256 integrity hash
 * - Concurrency-safe monotonic revision counter for multi-device sync conflict resolution
 */

namespace SmaMove\Models;

require_once dirname(__DIR__) . '/config/database.php';

use SmaMove\Config\Database;
use PDO;
use RuntimeException;

class UserAvatar
{
    /**
     * Find active avatar metadata by user ID.
     */
    public static function findByUserId(int $userId, ?PDO $pdo = null): ?array
    {
        $conn = $pdo ?? Database::getConnection();
        $stmt = $conn->prepare("
            SELECT id, user_id, role, storage_name, file_path, mime_type, file_size,
                   width, height, sha256_hash, revision, created_at, updated_at
            FROM user_avatars
            WHERE user_id = :user_id
            LIMIT 1
        ");

        try {
            $stmt->execute([':user_id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            // Fallback query if migration 015 (revision column) has not yet been executed
            $stmt = $conn->prepare("
                SELECT id, user_id, role, storage_name, file_path, mime_type, file_size,
                       width, height, sha256_hash, created_at, updated_at
                FROM user_avatars
                WHERE user_id = :user_id
                LIMIT 1
            ");
            $stmt->execute([':user_id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row['revision'] = 1;
            }
        }

        if ($row) {
            $row['revision'] = isset($row['revision']) ? (int)$row['revision'] : 1;
        }

        return $row ?: null;
    }

    /**
     * Concurrency-safe atomic insert or update within a transaction.
     * Enforces revision checking to prevent multi-device race conditions.
     *
     * @param PDO $pdo Active PDO connection with an active transaction
     * @param int $userId Authenticated user ID
     * @param string $role Account role
     * @param string $storageName Safe random storage filename
     * @param string $filePath Relative storage path
     * @param string $mimeType Validated MIME type
     * @param int $fileSize Validated file size in bytes
     * @param int|null $width Image width in pixels
     * @param int|null $height Image height in pixels
     * @param string|null $hash SHA-256 integrity hash
     * @param int|null $expectedRevision Client's expected revision (null for blind update)
     * @param bool $force When true, bypasses conflict check to overwrite
     * @return array Array containing new 'revision' and 'previous_storage_name'
     */
    public static function saveAvatarWithRevision(
        PDO $pdo,
        int $userId,
        string $role,
        string $storageName,
        string $filePath,
        string $mimeType,
        int $fileSize,
        ?int $width = null,
        ?int $height = null,
        ?string $hash = null,
        ?int $expectedRevision = null,
        bool $force = false
    ): array {
        // Lock row exclusively for this user during update
        try {
            $lockStmt = $pdo->prepare("
                SELECT id, storage_name, revision
                FROM user_avatars
                WHERE user_id = :user_id
                FOR UPDATE
            ");
            $lockStmt->execute([':user_id' => $userId]);
            $existing = $lockStmt->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            // Fallback if revision column does not exist yet
            $lockStmt = $pdo->prepare("
                SELECT id, storage_name
                FROM user_avatars
                WHERE user_id = :user_id
                FOR UPDATE
            ");
            $lockStmt->execute([':user_id' => $userId]);
            $existing = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $existing['revision'] = 1;
            }
        }

        if ($existing === false || $existing === null) {
            // Case 1: First-time avatar upload for this user
            if ($expectedRevision !== null && $expectedRevision > 0 && !$force) {
                throw new \SmaMove\Services\AvatarConflictException(
                    "Avatar conflict: Server has no active avatar, but client expected revision {$expectedRevision}.",
                    0,
                    $expectedRevision
                );
            }

            try {
                $insertStmt = $pdo->prepare("
                    INSERT INTO user_avatars (
                        user_id, role, storage_name, file_path, mime_type, file_size,
                        width, height, sha256_hash, revision
                    ) VALUES (
                        :user_id, :role, :storage_name, :file_path, :mime_type, :file_size,
                        :width, :height, :sha256_hash, 1
                    )
                ");
                $insertStmt->execute([
                    ':user_id' => $userId,
                    ':role' => $role,
                    ':storage_name' => $storageName,
                    ':file_path' => $filePath,
                    ':mime_type' => $mimeType,
                    ':file_size' => $fileSize,
                    ':width' => $width,
                    ':height' => $height,
                    ':sha256_hash' => $hash,
                ]);
            } catch (\PDOException $e) {
                // Fallback insert without revision column if not yet migrated
                $insertStmt = $pdo->prepare("
                    INSERT INTO user_avatars (
                        user_id, role, storage_name, file_path, mime_type, file_size,
                        width, height, sha256_hash
                    ) VALUES (
                        :user_id, :role, :storage_name, :file_path, :mime_type, :file_size,
                        :width, :height, :sha256_hash
                    )
                ");
                $insertStmt->execute([
                    ':user_id' => $userId,
                    ':role' => $role,
                    ':storage_name' => $storageName,
                    ':file_path' => $filePath,
                    ':mime_type' => $mimeType,
                    ':file_size' => $fileSize,
                    ':width' => $width,
                    ':height' => $height,
                    ':sha256_hash' => $hash,
                ]);
            }

            return [
                'revision' => 1,
                'previous_storage_name' => null
            ];
        }

        // Case 2: Replacement upload for existing avatar
        $serverRevision = isset($existing['revision']) ? (int)$existing['revision'] : 1;

        if ($expectedRevision !== null && $expectedRevision !== $serverRevision && !$force) {
            throw new \SmaMove\Services\AvatarConflictException(
                "Avatar synchronization conflict: Profile picture was updated on another device (server revision {$serverRevision}, client expected {$expectedRevision}).",
                $serverRevision,
                $expectedRevision
            );
        }

        $newRevision = $serverRevision + 1;

        try {
            $updateStmt = $pdo->prepare("
                UPDATE user_avatars SET
                    role = :role,
                    storage_name = :storage_name,
                    file_path = :file_path,
                    mime_type = :mime_type,
                    file_size = :file_size,
                    width = :width,
                    height = :height,
                    sha256_hash = :sha256_hash,
                    revision = :new_revision,
                    updated_at = CURRENT_TIMESTAMP
                WHERE user_id = :user_id
            ");
            $updateStmt->execute([
                ':user_id' => $userId,
                ':role' => $role,
                ':storage_name' => $storageName,
                ':file_path' => $filePath,
                ':mime_type' => $mimeType,
                ':file_size' => $fileSize,
                ':width' => $width,
                ':height' => $height,
                ':sha256_hash' => $hash,
                ':new_revision' => $newRevision,
            ]);
        } catch (\PDOException $e) {
            // Fallback update without revision column if not yet migrated
            $updateStmt = $pdo->prepare("
                UPDATE user_avatars SET
                    role = :role,
                    storage_name = :storage_name,
                    file_path = :file_path,
                    mime_type = :mime_type,
                    file_size = :file_size,
                    width = :width,
                    height = :height,
                    sha256_hash = :sha256_hash,
                    updated_at = CURRENT_TIMESTAMP
                WHERE user_id = :user_id
            ");
            $updateStmt->execute([
                ':user_id' => $userId,
                ':role' => $role,
                ':storage_name' => $storageName,
                ':file_path' => $filePath,
                ':mime_type' => $mimeType,
                ':file_size' => $fileSize,
                ':width' => $width,
                ':height' => $height,
                ':sha256_hash' => $hash,
            ]);
        }

        return [
            'revision' => $newRevision,
            'previous_storage_name' => $existing['storage_name']
        ];
    }

    /**
     * Legacy saveAvatar method for backward compatibility.
     */
    public static function saveAvatar(
        int $userId,
        string $role,
        string $storageName,
        string $filePath,
        string $mimeType,
        int $fileSize,
        ?int $width = null,
        ?int $height = null,
        ?string $hash = null
    ): bool {
        $pdo = Database::getConnection();
        try {
            $pdo->beginTransaction();
            self::saveAvatarWithRevision(
                $pdo, $userId, $role, $storageName, $filePath, $mimeType,
                $fileSize, $width, $height, $hash, null, true
            );
            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return false;
        }
    }

    /**
     * Delete avatar record by user ID within an optional transaction.
     * Returns the previous record for post-commit disk cleanup.
     */
    public static function deleteByUserId(int $userId, ?PDO $pdo = null): ?array
    {
        $conn = $pdo ?? Database::getConnection();
        $existing = self::findByUserId($userId, $conn);
        if ($existing === null) {
            return null;
        }

        $stmt = $conn->prepare("DELETE FROM user_avatars WHERE user_id = :user_id");
        $stmt->execute([':user_id' => $userId]);

        return $existing;
    }
}
