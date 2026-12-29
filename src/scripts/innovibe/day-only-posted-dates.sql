-- Innovibe jobs whose postedDate is a day only: store that day.
--
-- Run once per environment, right after the importer and indexer images that
-- treat a day-only postedDate as a calendar day are deployed (not before: the
-- old importer writes the old value back and the old indexer uses up the
-- reindex flags). Safe to run again: a second run changes no Jobs or
-- JobVersions row.
--
-- For about 4 in 10 external jobs Innovibe sends postedDate as a day only,
-- "YYYY-MM-DDT00:00:00.000Z". The importer used to convert that instant to
-- Pacific time, which stored 5 pm (4 pm in winter) of the day before. It now
-- stores the day itself. A job is only mapped again when the feed changes it,
-- so the rows that are already there are corrected here:
--
--   1. Jobs: DatePosted and ActualDatePosted become the day the feed sent.
--   2. JobVersions: the same for the current version, and for every earlier
--      version that holds the old form of that same day, so the job history
--      in the admin does not gain a "Date refreshed updated" line.
--   3. Every external job is flagged for the wanted indexer. Its next run
--      (the scheduled one, or one started by hand, without -r) rewrites
--      DatePosted and LastUpdated in OpenSearch.

BEGIN;

CREATE TEMP TABLE day_only ON COMMIT DROP AS
SELECT "JobId",
       left("JobPostEnglish"::json->>'postedDate', 10)::timestamp AS posted
FROM "ImportedJobsWanted"
WHERE "IsFederalOrWorkBc" = FALSE
  AND "JobPostEnglish"::json->>'postedDate' ~ '^\d{4}-\d{2}-\d{2}T00:00:00(\.0+)?Z$';

UPDATE "Jobs" j
SET "DatePosted" = d.posted,
    "ActualDatePosted" = d.posted
FROM day_only d
WHERE j."JobId" = d."JobId"
  AND (j."DatePosted" <> d.posted OR j."ActualDatePosted" <> d.posted);

UPDATE "JobVersions" v
SET "DatePosted" = d.posted,
    "ActualDatePosted" = d.posted
FROM day_only d
WHERE v."JobId" = d."JobId"
  AND (v."DatePosted" IN (d.posted - interval '7 hours', d.posted - interval '8 hours')
       OR (v."IsCurrentVersion"
           AND (v."DatePosted" <> d.posted OR v."ActualDatePosted" <> d.posted)));

UPDATE "ImportedJobsWanted"
SET "ReIndexNeeded" = TRUE
WHERE "IsFederalOrWorkBc" = FALSE
  AND "ReIndexNeeded" = FALSE;

COMMIT;
