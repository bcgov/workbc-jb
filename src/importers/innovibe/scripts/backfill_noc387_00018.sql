-- ============================================================================
-- NOC-387 backfill: set NocCodeId2021 = 00018 on already-imported Innovibe jobs
-- whose top-scored nocMatch is one of the granular senior-manager codes
-- 00011-00015, but which were imported BEFORE the remap fix and so are NULL.
--
-- WHY THIS IS NEEDED (not solvable by --bulk): the Innovibe API only returns a
-- bounded set of active jobs (includeExpired=false; --bulk only drops the
-- postedFrom filter). Verified 2026-06-17: these rows were last seen 2026-05-13
-- and are no longer returned by the API, so the importer can never re-map them.
-- This replays the importer's exact resolution (highest score -> 00011-00015
-- -> 00018) directly in SQL.
--
-- SAFETY:
--   * Idempotent  - reruns are no-ops (only touches NocCodeId2021 IS NULL rows).
--   * Transactional - wrapped in BEGIN/COMMIT; review the SELECT before COMMIT.
--   * Scoped      - JobSourceId=2 (Wanted/Innovibe) AND has an ImportedJobsWanted
--                   staging row AND top-scored code in 00011-00015.
--   * Mirrors JobImportService.php::map() NOC-387 remap + XmlParsingServiceFederal.cs.
--
-- USAGE (prod):
--   psql "$PROD_CONN" -v ON_ERROR_STOP=1 -f backfill_noc387_00018.sql
-- Then run the Wanted indexer to push the corrected docs to OpenSearch.
-- ============================================================================

\set ON_ERROR_STOP on

BEGIN;

-- Resolve the importer's top-scored NOC for every NULL-NOC Innovibe job, and
-- keep only those that map into the consolidated 00018 family.
CREATE TEMP TABLE _noc387_targets ON COMMIT DROP AS
SELECT j."JobId"
FROM "Jobs" j
JOIN "ImportedJobsWanted" ij ON ij."JobId" = j."JobId"
WHERE j."JobSourceId" = 2
  AND j."NocCodeId2021" IS NULL
  AND (
        SELECT (m->>'code')
        FROM jsonb_array_elements(ij."JobPostEnglish"::jsonb -> 'nocMatches') m
        ORDER BY (m->>'score')::numeric DESC NULLS LAST
        LIMIT 1
      ) IN ('00011','00012','00013','00014','00015');

-- Preview exactly what will change (review this before committing).
SELECT COUNT(*) AS rows_to_backfill FROM _noc387_targets;

-- 1) Fix the canonical Jobs rows.
UPDATE "Jobs" j
SET "NocCodeId2021" = 18,
    "LastUpdated"   = NOW()
FROM _noc387_targets t
WHERE j."JobId" = t."JobId";

-- 2) Mirror the NOC onto the CURRENT JobVersions row so version history agrees
--    (importer keeps NocCodeId2021 on the active version).
UPDATE "JobVersions" v
SET "NocCodeId2021" = 18
FROM _noc387_targets t
WHERE v."JobId" = t."JobId"
  AND v."IsCurrentVersion" = TRUE;

-- 3) Flag staging so the next indexer run republishes these docs to OpenSearch.
UPDATE "ImportedJobsWanted" ij
SET "ReIndexNeeded" = TRUE
FROM _noc387_targets t
WHERE ij."JobId" = t."JobId";

-- Post-change verification: these should be 0 / >0 as expected.
SELECT
  (SELECT COUNT(*) FROM "Jobs" j JOIN _noc387_targets t ON t."JobId"=j."JobId"
     WHERE j."NocCodeId2021" IS NULL)            AS remaining_null_in_target,
  (SELECT COUNT(*) FROM "Jobs" j JOIN _noc387_targets t ON t."JobId"=j."JobId"
     WHERE j."NocCodeId2021" = 18)               AS now_set_to_18;

-- Review the two result sets above, then:
COMMIT;
-- (use ROLLBACK; instead if anything looks wrong)
