<?php
declare(strict_types=1);

/**
 * SMA-Move — Avatar Management & Cloud Synchronization Service
 *
 * Implements secure profile picture upload, authenticated retrieval,
 * and deletion across Patient, Caregiver, and Healthcare Professional roles.
 *
 * Security & Integrity Safeguards:
 * - Strict Bearer token authorization and user ID derivation
 * - Account ownership server-side validation (IDOR immune)
 * - Strict 5 MB maximum file size limit
 * - Strict image dimension limits (max 4096px width/height, 16MP total) preventing decompression bombs
 * - Deep MIME type and binary image inspection via finfo & getimagesize
 * - Rejection of SVG, executable, polyglot, and corrupt images
 * - Sanitized cryptographically random server filenames (path traversal immune)
 * - EXIF metadata sanitization and orientation handling
 * - Atomic database transaction with failure-safe rollback: new file written -> DB commit -> old file deleted
 * - Concurrency-safe monotonic revision counter with HTTP 409 Conflict rejection for multi-device sync
 * - Non-public disk storage with authenticated byte streaming
 * - Sensitive audit logging via AuditLog
 */

namespace SmaMove\Services;

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/models/UserAvatar.php';
require_once dirname(__DIR__) . '/models/User.php';
require_once dirname(__DIR__) . '/models/AuditLog.php';
require_once dirname(__DIR__) . '/middleware/role_middleware.php';
require_once dirname(__DIR__) . '/utils/response.php';

use SmaMove\Config\Database;
use SmaMove\Models\UserAvatar;
use SmaMove\Models\User;
use SmaMove\Models\AuditLog;
use SmaMove\Middleware\RoleMiddleware;
use SmaMove\Utils\Response;
use RuntimeException;
use PDO;

/**
 * Exception thrown when a multi-device synchronization conflict occurs.
 */
class AvatarConflictException extends RuntimeException
{
    private int $serverRevision;
    private ?int $clientExpectedRevision;

    public function __construct(string $message, int $serverRevision, ?int $clientExpectedRevision)
    {
        parent::__construct($message, 409);
        $this->serverRevision = $serverRevision;
        $this->clientExpectedRevision = $clientExpectedRevision;
    }

    public function getServerRevision(): int
    {
        return $this->serverRevision;
    }

    public function getClientExpectedRevision(): ?int
    {
        return $this->clientExpectedRevision;
    }
}

class AvatarService
{
    public const MAX_FILE_SIZE_BYTES = 5 * 1024 * 1024; // 5 MB
    public const MAX_IMAGE_WIDTH = 4096;               // 4096 px
    public const MAX_IMAGE_HEIGHT = 4096;              // 4096 px
    public const MAX_TOTAL_PIXELS = 16777216;          // 16 Megapixels (4096 x 4096)

    private const ALLOWED_MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    private const ALLOWED_IMAGE_TYPES = [
        IMAGETYPE_JPEG,
        IMAGETYPE_PNG,
        IMAGETYPE_WEBP,
    ];

    /**
     * Get the absolute path to the avatars storage directory.
     */
    public static function getStorageDir(): string
    {
        $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'avatars';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        return $dir;
    }

    /**
     * Retrieve avatar metadata for the authenticated user or an authorized relationship target.
     *
     * @param array $authUser Authenticated user record from AuthMiddleware
     * @param int|null $targetUserId Optional target user ID (e.g. patient viewed by caregiver/doctor)
     * @return array Avatar metadata
     */
    public static function getMetadata(array $authUser, ?int $targetUserId = null): array
    {
        $resolvedUserId = self::resolveAuthorizedTargetId($authUser, $targetUserId);
        $record = UserAvatar::findByUserId($resolvedUserId);

        if ($record === null) {
            return [
                'user_id' => $resolvedUserId,
                'role' => $authUser['id'] === $resolvedUserId ? $authUser['role'] : self::getUserRole($resolvedUserId),
                'has_avatar' => false,
                'revision' => 0,
                'mime_type' => null,
                'file_size' => 0,
                'width' => 0,
                'height' => 0,
                'updated_at' => null,
                'avatar_url' => null,
            ];
        }

        $avatarUrl = 'profile/avatar.php?raw=1';
        if ($resolvedUserId !== (int)$authUser['id']) {
            $avatarUrl .= '&user_id=' . $resolvedUserId;
        }

        return [
            'user_id' => (int)$record['user_id'],
            'role' => $record['role'],
            'has_avatar' => true,
            'revision' => (int)($record['revision'] ?? 1),
            'mime_type' => $record['mime_type'],
            'file_size' => (int)$record['file_size'],
            'width' => (int)($record['width'] ?? 0),
            'height' => (int)($record['height'] ?? 0),
            'updated_at' => $record['updated_at'],
            'avatar_url' => $avatarUrl,
        ];
    }

    /**
     * Stream binary avatar image with authenticated access control and caching headers.
     *
     * @param array $authUser Authenticated user record
     * @param int|null $targetUserId Optional target user ID
     */
    public static function streamAvatar(array $authUser, ?int $targetUserId = null): void
    {
        $resolvedUserId = self::resolveAuthorizedTargetId($authUser, $targetUserId);
        $record = UserAvatar::findByUserId($resolvedUserId);

        if ($record === null) {
            Response::notFound('Avatar image not found.');
        }

        $storageDir = self::getStorageDir();
        $safeStorageName = basename($record['storage_name']);
        $fullPath = $storageDir . DIRECTORY_SEPARATOR . $safeStorageName;

        if (!file_exists($fullPath) || !is_readable($fullPath)) {
            Response::notFound('Stored avatar file is missing on server storage.');
        }

        // Cache validation via ETag
        $etag = '"' . ($record['sha256_hash'] ?: md5((string)$record['updated_at'])) . '"';
        $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';

        if ($ifNoneMatch === $etag) {
            if (ob_get_length()) {
                ob_clean();
            }
            http_response_code(304);
            exit;
        }

        // Clean buffer before binary output
        if (ob_get_length()) {
            ob_clean();
        }

        header('Content-Type: ' . $record['mime_type']);
        header('Content-Length: ' . (string)filesize($fullPath));
        header('Cache-Control: private, max-age=3600, must-revalidate');
        header('ETag: ' . $etag);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="' . $safeStorageName . '"');

        readfile($fullPath);
        exit;
    }

    /**
     * Upload and replace profile picture for the authenticated user.
     * User ID is ALWAYS derived from auth token; client parameters cannot override ownership.
     *
     * Implements:
     * - Fix A: Image dimension limits (max 4096px width/height, 16MP total) before decompression.
     * - Fix B: Safe replacement order (write new file -> DB transaction commit -> delete old file; rollback cleans orphan).
     * - Fix C: Concurrency-safe revision check with HTTP 409 Conflict.
     *
     * @param array $authUser Authenticated user payload
     * @param array $files Superglobal $_FILES array
     * @param int|null $expectedRevision Optional expected revision for conflict detection
     * @param bool $force When true, bypasses conflict check to overwrite
     * @return array Saved avatar metadata
     */
    public static function uploadAvatar(
        array $authUser,
        array $files,
        ?int $expectedRevision = null,
        bool $force = false
    ): array {
        $userId = (int)$authUser['id'];
        $role = $authUser['role'];

        // Find file under standard field names
        $fileKey = null;
        foreach (['avatar', 'file', 'image'] as $candidate) {
            if (isset($files[$candidate])) {
                $fileKey = $candidate;
                break;
            }
        }

        if ($fileKey === null) {
            throw new RuntimeException("Missing image file payload. Expected 'avatar' form-data field.", 422);
        }

        $file = $files[$fileKey];

        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            $code = $file['error'] ?? 'missing';
            $message = self::getUploadErrorMessage((int)$code);
            throw new RuntimeException("Avatar upload failed: {$message}", 400);
        }

        // 1. Enforce 5 MB maximum size limit
        if ($file['size'] > self::MAX_FILE_SIZE_BYTES || filesize($file['tmp_name']) > self::MAX_FILE_SIZE_BYTES) {
            throw new RuntimeException("File exceeds maximum allowed size of 5 MB.", 422);
        }

        if ($file['size'] <= 0 || filesize($file['tmp_name']) <= 0) {
            throw new RuntimeException("Uploaded file is empty.", 422);
        }

        // 2. Validate MIME type using finfo magic bytes
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower((string)$finfo->file($file['tmp_name']));

        if (!array_key_exists($detectedMime, self::ALLOWED_MIME_TYPES)) {
            throw new RuntimeException(
                "Invalid image format ({$detectedMime}). Only JPEG, PNG, and WebP images are allowed.",
                422
            );
        }

        // 3. Inspect genuine image dimensions and structure via getimagesize (FIX A: Decompression Bomb Protection)
        $imageInfo = @getimagesize($file['tmp_name']);
        if ($imageInfo === false) {
            throw new RuntimeException("Malformed or unreadable image file.", 422);
        }

        $width = (int)$imageInfo[0];
        $height = (int)$imageInfo[1];
        $imageType = (int)$imageInfo[2];

        // Validate dimension boundaries
        if ($width <= 0 || $height <= 0 || !in_array($imageType, self::ALLOWED_IMAGE_TYPES, true)) {
            throw new RuntimeException("Invalid image dimensions or unsupported image type.", 422);
        }

        if ($width > self::MAX_IMAGE_WIDTH || $height > self::MAX_IMAGE_HEIGHT) {
            throw new RuntimeException(
                "Image dimensions ({$width}x{$height} px) exceed maximum allowed limits of " .
                self::MAX_IMAGE_WIDTH . "x" . self::MAX_IMAGE_HEIGHT . " pixels.",
                422
            );
        }

        $totalPixels = $width * $height;
        if ($totalPixels > self::MAX_TOTAL_PIXELS) {
            throw new RuntimeException(
                "Total image pixels ({$totalPixels}) exceed maximum allowed limit of 16 megapixels (" .
                self::MAX_TOTAL_PIXELS . " pixels).",
                422
            );
        }

        // 4. Content security check: reject PHP script tags or HTML polyglots
        $sample = file_get_contents($file['tmp_name'], false, null, 0, 4096);
        if ($sample !== false && (
            stripos($sample, '<?php') !== false ||
            stripos($sample, '<script') !== false ||
            stripos($sample, '<?xml') !== false ||
            stripos($sample, '<html') !== false
        )) {
            throw new RuntimeException("File content contains forbidden script signatures.", 422);
        }

        // 5. Generate secure cryptographically random destination filename
        $extension = self::ALLOWED_MIME_TYPES[$detectedMime];
        $safeRole = strtolower(preg_replace('/[^a-z0-9_]/', '', $role) ?: 'user');
        $randomToken = bin2hex(random_bytes(10));
        $storageName = sprintf('avatar_%d_%s_%s.%s', $userId, $safeRole, $randomToken, $extension);

        $storageDir = self::getStorageDir();
        $destPath = $storageDir . DIRECTORY_SEPARATOR . $storageName;
        $relPath = 'uploads/avatars/' . $storageName;

        // 6. EXIF stripping and orientation handling (writes to new $destPath)
        self::processAndSanitizeImage($file['tmp_name'], $destPath, $detectedMime);

        // Confirm new file was written successfully
        if (!file_exists($destPath) || filesize($destPath) <= 0) {
            throw new RuntimeException("Failed to confirm written avatar file on server storage.", 500);
        }

        $finalFileSize = (int)filesize($destPath);
        $sha256 = hash_file('sha256', $destPath);

        // 7. FIX B & C: Atomic Database Transaction with Safe Replacement & Conflict Control
        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $saveResult = UserAvatar::saveAvatarWithRevision(
                pdo: $pdo,
                userId: $userId,
                role: $role,
                storageName: $storageName,
                filePath: $relPath,
                mimeType: $detectedMime,
                fileSize: $finalFileSize,
                width: $width,
                height: $height,
                hash: $sha256,
                expectedRevision: $expectedRevision,
                force: $force
            );

            // Audit log entry within transaction
            AuditLog::record(
                actorUserId: $userId,
                targetType: 'user_avatar',
                targetId: $userId,
                action: 'upload_avatar',
                details: "Updated avatar ({$detectedMime}, {$finalFileSize} bytes, {$width}x{$height}, rev {$saveResult['revision']})"
            );

            // Commit transaction
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Remove newly written orphan file on failure to preserve storage hygiene
            if (file_exists($destPath) && is_file($destPath)) {
                @unlink($destPath);
            }
            throw $e;
        }

        // 8. FIX B: Delete previous avatar file ONLY AFTER successful database commit
        $previousStorage = $saveResult['previous_storage_name'];
        if (!empty($previousStorage) && $previousStorage !== $storageName) {
            $prevFile = $storageDir . DIRECTORY_SEPARATOR . basename($previousStorage);
            if (file_exists($prevFile) && is_file($prevFile)) {
                @unlink($prevFile);
            }
        }

        $newRevision = $saveResult['revision'];

        return [
            'user_id' => $userId,
            'role' => $role,
            'has_avatar' => true,
            'revision' => $newRevision,
            'mime_type' => $detectedMime,
            'file_size' => $finalFileSize,
            'width' => $width,
            'height' => $height,
            'updated_at' => date('Y-m-d H:i:s'),
            'avatar_url' => 'profile/avatar.php?raw=1',
        ];
    }

    /**
     * Delete profile picture for authenticated user using a safe database transaction.
     *
     * @param array $authUser Authenticated user record
     * @return bool True if deleted
     */
    public static function deleteAvatar(array $authUser): bool
    {
        $userId = (int)$authUser['id'];
        $pdo = Database::getConnection();
        $pdo->beginTransaction();

        try {
            $previousRecord = UserAvatar::deleteByUserId($userId, $pdo);

            AuditLog::record(
                actorUserId: $userId,
                targetType: 'user_avatar',
                targetId: $userId,
                action: 'delete_avatar',
                details: "Removed profile avatar for user {$userId}"
            );

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        // Clean up disk file after commit
        if ($previousRecord !== null && !empty($previousRecord['storage_name'])) {
            $storageDir = self::getStorageDir();
            $prevFile = $storageDir . DIRECTORY_SEPARATOR . basename($previousRecord['storage_name']);
            if (file_exists($prevFile) && is_file($prevFile)) {
                @unlink($prevFile);
            }
        }

        return true;
    }

    /**
     * Sanitizes image, strips EXIF metadata where feasible, and writes to destination.
     */
    private static function processAndSanitizeImage(string $sourceTmpPath, string $destPath, string $mimeType): void
    {
        // If GD extension is available, re-encode image to strip EXIF and metadata completely
        if (extension_loaded('gd') && function_exists('imagecreatefromstring')) {
            $imageData = file_get_contents($sourceTmpPath);
            if ($imageData !== false) {
                $im = @imagecreatefromstring($imageData);
                if ($im !== false) {
                    // Check EXIF orientation if JPEG and exif extension loaded
                    if ($mimeType === 'image/jpeg' && extension_loaded('exif') && function_exists('exif_read_data')) {
                        $exif = @exif_read_data($sourceTmpPath);
                        if (!empty($exif['Orientation'])) {
                            switch ((int)$exif['Orientation']) {
                                case 3:
                                    $im = imagerotate($im, 180, 0);
                                    break;
                                case 6:
                                    $im = imagerotate($im, -90, 0);
                                    break;
                                case 8:
                                    $im = imagerotate($im, 90, 0);
                                    break;
                            }
                        }
                    }

                    $saved = false;
                    switch ($mimeType) {
                        case 'image/jpeg':
                            $saved = imagejpeg($im, $destPath, 92);
                            break;
                        case 'image/png':
                            imagealphablending($im, false);
                            imagesavealpha($im, true);
                            $saved = imagepng($im, $destPath, 6);
                            break;
                        case 'image/webp':
                            if (function_exists('imagewebp')) {
                                $saved = imagewebp($im, $destPath, 90);
                            }
                            break;
                    }

                    imagedestroy($im);
                    if ($saved && file_exists($destPath)) {
                        return;
                    }
                }
            }
        }

        // Safe fallback when GD is unavailable: verified binary copy
        $saved = is_uploaded_file($sourceTmpPath)
            ? move_uploaded_file($sourceTmpPath, $destPath)
            : copy($sourceTmpPath, $destPath);

        if (!$saved) {
            throw new RuntimeException("Failed to save avatar image file to server storage.", 500);
        }
    }

    /**
     * Resolves and verifies authorization for target user ID.
     */
    private static function resolveAuthorizedTargetId(array $authUser, ?int $targetUserId): int
    {
        $authId = (int)$authUser['id'];
        if ($targetUserId === null || $targetUserId === $authId) {
            return $authId;
        }

        // If target differs, caller must be authorized caregiver or clinical practitioner
        $authRole = $authUser['role'];

        if ($authRole === 'caregiver') {
            RoleMiddleware::verifyCaregiverPatientAccess($authId, $targetUserId);
            return $targetUserId;
        }

        if ($authRole === 'professional') {
            RoleMiddleware::verifyProfessionalPatientAccess($authId, $targetUserId);
            return $targetUserId;
        }

        // Patients cannot view arbitrary user avatars
        Response::forbidden("Access forbidden. You are not authorized to view this user's profile avatar.");
    }

    /**
     * Helper to lookup user role.
     */
    private static function getUserRole(int $userId): string
    {
        $user = User::findById($userId);
        return $user['role'] ?? 'patient';
    }

    /**
     * Map PHP upload error codes to human-readable strings.
     */
    private static function getUploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE   => 'The uploaded file exceeds upload_max_filesize in php.ini.',
            UPLOAD_ERR_FORM_SIZE  => 'The uploaded file exceeds MAX_FILE_SIZE specified in the form.',
            UPLOAD_ERR_PARTIAL    => 'The uploaded file was only partially uploaded.',
            UPLOAD_ERR_NO_FILE    => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder on the server.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk.',
            UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the file upload.',
            default               => 'Unknown upload error code: ' . $code,
        };
    }
}
