<?php
declare(strict_types=1);

/**
 * SMA-Move — Patient Medical Document Model
 *
 * Provides authoritative persistence and query capabilities for patient medical records.
 * Enforces ownership boundaries and tamper-evident audit logging.
 */

namespace SmaMove\Models;

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/AuditLog.php';

use SmaMove\Config\Database;
use SmaMove\Models\AuditLog;
use PDO;
use PDOException;
use RuntimeException;
use InvalidArgumentException;

class PatientMedicalDocument
{
    public const ALLOWED_CATEGORIES = [
        'prescriptions',
        'lab_reports',
        'clinical_reports',
        'discharge_summaries',
        'imaging_reports',
        'other'
    ];

    public const ALLOWED_MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/jpg',
        'image/png'
    ];

    public const MAX_FILE_SIZE_BYTES = 10485760; // 10 MB

    /**
     * Create a new patient medical document record.
     */
    public static function create(int $patientUserId, array $data): array
    {
        $pdo = Database::getConnection();

        $title = trim($data['title'] ?? '');
        if ($title === '') {
            throw new InvalidArgumentException("Document title cannot be empty.");
        }

        $category = strtolower(trim($data['category'] ?? 'other'));
        if (!in_array($category, self::ALLOWED_CATEGORIES, true)) {
            $category = 'other';
        }

        $fileName = basename(trim($data['file_name'] ?? 'document.pdf'));
        if ($fileName === '' || $fileName === '.') {
            $fileName = 'document.pdf';
        }

        $mimeType = strtolower(trim($data['mime_type'] ?? 'application/pdf'));
        if (!in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            $mimeType = 'application/pdf';
        }

        $fileSizeBytes = max(0, (int)($data['file_size_bytes'] ?? 0));
        if ($fileSizeBytes > self::MAX_FILE_SIZE_BYTES) {
            throw new InvalidArgumentException("File size exceeds 10 MB limit.");
        }

        $documentDate = !empty($data['document_date']) ? trim($data['document_date']) : null;
        if ($documentDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $documentDate)) {
            $documentDate = null;
        }

        $notes = !empty($data['notes']) ? trim($data['notes']) : null;
        if ($notes !== null && mb_strlen($notes) > 2000) {
            $notes = mb_substr($notes, 0, 2000);
        }

        $sql = "INSERT INTO patient_medical_documents (
                    patient_user_id,
                    title,
                    category,
                    file_name,
                    mime_type,
                    file_size_bytes,
                    document_date,
                    notes,
                    ocr_status,
                    created_at,
                    updated_at
                ) VALUES (
                    :puid,
                    :title,
                    :category,
                    :file_name,
                    :mime_type,
                    :file_size,
                    :doc_date,
                    :notes,
                    'none',
                    NOW(),
                    NOW()
                )";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':puid' => $patientUserId,
            ':title' => $title,
            ':category' => $category,
            ':file_name' => $fileName,
            ':mime_type' => $mimeType,
            ':file_size' => $fileSizeBytes,
            ':doc_date' => $documentDate,
            ':notes' => $notes
        ]);

        $docId = (int)$pdo->lastInsertId();

        AuditLog::record(
            $patientUserId,
            'medical_records',
            $docId,
            'upload_document',
            "Uploaded {$category} document: '{$title}' ({$fileName}, {$fileSizeBytes} bytes)"
        );

        $doc = self::findById($docId);
        if (!$doc) {
            throw new RuntimeException("Failed to load newly created document.", 500);
        }

        return $doc;
    }

    /**
     * Retrieve document list for a specific patient with optional category filtering.
     */
    public static function listForPatient(int $patientUserId, ?string $category = null): array
    {
        $pdo = Database::getConnection();

        $params = [':puid' => $patientUserId];
        $whereCategory = '';

        if ($category !== null && $category !== '' && in_array(strtolower(trim($category)), self::ALLOWED_CATEGORIES, true)) {
            $whereCategory = "AND category = :category";
            $params[':category'] = strtolower(trim($category));
        }

        $sql = "SELECT id, patient_user_id, title, category, file_name, mime_type, file_size_bytes,
                       document_date, notes, ocr_status, created_at, updated_at
                FROM patient_medical_documents
                WHERE patient_user_id = :puid {$whereCategory}
                ORDER BY created_at DESC, id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $documents = [];

        foreach ($rows as $row) {
            $documents[] = self::formatRow($row);
        }

        return $documents;
    }

    /**
     * Find a document by its primary key ID.
     */
    public static function findById(int $documentId): ?array
    {
        $pdo = Database::getConnection();

        $sql = "SELECT id, patient_user_id, title, category, file_name, mime_type, file_size_bytes,
                       document_date, notes, ocr_status, created_at, updated_at
                FROM patient_medical_documents
                WHERE id = :id
                LIMIT 1";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([':id' => $documentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? self::formatRow($row) : null;
    }

    /**
     * Delete a medical document with strict patient ownership check.
     */
    public static function delete(int $documentId, int $patientUserId): bool
    {
        $pdo = Database::getConnection();

        $doc = self::findById($documentId);
        if (!$doc) {
            return false;
        }

        if ((int)$doc['patient_id'] !== $patientUserId) {
            throw new RuntimeException("Access denied. You do not own this document.", 403);
        }

        $stmt = $pdo->prepare("DELETE FROM patient_medical_documents WHERE id = :id AND patient_user_id = :puid");
        $res = $stmt->execute([':id' => $documentId, ':puid' => $patientUserId]);

        if ($res) {
            AuditLog::record(
                $patientUserId,
                'medical_records',
                $documentId,
                'delete_document',
                "Permanently deleted document: '{$doc['title']}' ({$doc['file_name']})"
            );
        }

        return $res;
    }

    /**
     * Format database row to Android MedicalDocumentDto specification.
     */
    private static function formatRow(array $row): array
    {
        return [
            'id' => (string)$row['id'],
            'patient_id' => (int)$row['patient_user_id'],
            'title' => (string)$row['title'],
            'category' => (string)$row['category'],
            'file_name' => (string)$row['file_name'],
            'mime_type' => (string)$row['mime_type'],
            'file_size_bytes' => (int)$row['file_size_bytes'],
            'uploaded_at' => (string)$row['created_at'],
            'document_date' => $row['document_date'] ?? null,
            'notes' => $row['notes'] ?? null,
            'download_url' => null,
            'ocr_status' => (string)($row['ocr_status'] ?? 'none')
        ];
    }
}
