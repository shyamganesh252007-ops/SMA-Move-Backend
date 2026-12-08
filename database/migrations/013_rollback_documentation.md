# Migration 013 — Rollback Documentation

**Migration:** `013_movetrack_metric_neutrality.sql`  
**Applied database:** `sma_move_db`  
**Table affected:** `movetrack_sessions`  
**Column affected:** `tracking_quality_summary VARCHAR(100) NOT NULL`

---

## What the migration does

```sql
ALTER TABLE `movetrack_sessions`
    MODIFY COLUMN `tracking_quality_summary` VARCHAR(100) NOT NULL DEFAULT 'Not assessed';
```

This changes the **column DEFAULT** from `'Satisfactory Alignment'` to `'Not assessed'`.

**It does NOT update any existing rows.** Historical session records that were inserted with the
old default of `'Satisfactory Alignment'` retain that value in storage. The Android application
handles this at display time: `MoveTrackSessionData.displayTrackingQuality` sanitizes any value
of `'Satisfactory Alignment'` to `'Not assessed'` before it is shown to the patient.

---

## Impact of this migration

| Concern | Impact |
|---------|--------|
| Existing patient session rows | **No change** — only the column DEFAULT is altered |
| New sessions inserted after migration | DEFAULT is now `'Not assessed'` |
| Android display layer | `displayTrackingQuality` sanitizes both old and new values to `'Not assessed'` |
| PHP API responses | Historical rows may still return `'Satisfactory Alignment'`; Android sanitizes at display |
| Routine migration execution | Cannot restore `'Satisfactory Alignment'` as DEFAULT — it has been permanently replaced |

---

## Rollback SQL

> **WARNING: Execute only in a controlled environment with a confirmed backup.**  
> **Do NOT execute during routine migration runs.**  
> **Do NOT execute from the migration runner (migrate.php).**  
> This SQL is documented here for disaster-recovery reference only.

```sql
-- ============================================================
-- ROLLBACK for 013_movetrack_metric_neutrality.sql
-- ============================================================
-- Restores the column DEFAULT to the pre-migration value.
-- This does NOT affect existing rows — it only changes the
-- DEFAULT used for future INSERT statements.
--
-- After rollback, the Android display-layer fix in
-- MoveTrackSessionData.displayTrackingQuality must also be
-- reverted if clinical-phrasing suppression is no longer needed.
-- ============================================================

ALTER TABLE `movetrack_sessions`
    MODIFY COLUMN `tracking_quality_summary` VARCHAR(100) NOT NULL DEFAULT 'Satisfactory Alignment';
```

### Post-rollback checklist

- [ ] Verify that `SHOW COLUMNS FROM movetrack_sessions LIKE 'tracking_quality_summary';` shows `Default: Satisfactory Alignment`
- [ ] Review the Android `displayTrackingQuality` sanitization in `MoveTrackDto.kt` — if rolling back the DB, the Android suppression of `'Satisfactory Alignment'` should also be re-evaluated.
- [ ] Document the rollback in the migration log.
- [ ] Do NOT modify any existing session rows as part of a DEFAULT rollback.

---

## Migration runner safety

The existing `migrate.php` runner tracks applied migrations in the `schema_migrations` table using
the migration filename as the unique key. It will not re-execute `013_movetrack_metric_neutrality.sql`
in future runs regardless of DEFAULT value, so routine execution **cannot** accidentally restore the
old `'Satisfactory Alignment'` default.

The rollback SQL above must be executed **manually** outside of the migration runner if ever needed.
