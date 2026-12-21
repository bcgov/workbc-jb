-- The job snapshot is the same one "tvf_GetJobsForDate"(@EndDate) returns (each job's latest version
-- in effect on @EndDate), written out so that the date range is applied while reading "JobVersions".
-- The function builds the snapshot of every job first and filters afterwards, which takes ~30 seconds.
--
-- The CTE must not share its name with the jobs table: a quoted reference in the join then resolves to
-- the table itself, which made this report ignore the date range and the job source.
WITH period_jobs (
  "JobId"
  ,"PositionsAvailable"
  ,"NocCodeId2021"
  ,"JobSourceId"
  )
AS (
  SELECT j."JobId"
    ,j."PositionsAvailable" AS "Vacancies"
    ,j."NocCodeId2021"
    ,j."JobSourceId"
  FROM (
    SELECT jv."JobId"
      ,jv."JobSourceId"
      ,jv."LocationId"
      ,jv."NocCodeId2021"
      ,jv."IndustryId"
      ,jv."DateFirstImported"
      ,jv."PositionsAvailable"
    FROM "JobVersions" jv
    WHERE jv."DateVersionStart" < @EndDate
      AND (
        jv."DateVersionEnd" IS NULL
        OR jv."DateVersionEnd" >= @EndDate
        )
      AND jv."DateFirstImported" >= @StartDate
      AND jv."DateFirstImported" < @EndDate
      AND NOT EXISTS (
        SELECT 1
        FROM "JobVersions" later
        WHERE later."JobId" = jv."JobId"
          AND later."VersionNumber" > jv."VersionNumber"
          AND later."DateVersionStart" < @EndDate
          AND (
            later."DateVersionEnd" IS NULL
            OR later."DateVersionEnd" >= @EndDate
            )
        )
    ) j
  WHERE j."DateFirstImported" >= @StartDate
    AND j."DateFirstImported" < @EndDate
    AND (
      @JobSourceId = 0
      OR j."JobSourceId" = @JobSourceId
      )
  )
SELECT nc."Code" AS "NocCode2021"
  ,nc."Title" AS "NocTitle"
  ,Coalesce(Sum(j."PositionsAvailable"), 0) AS "Vacancies"
  ,Count(j."JobId") AS "Postings"
FROM "NocCodes2021" nc
LEFT OUTER JOIN period_jobs j ON j."NocCodeId2021" = nc."Id"
{categoryPredicate}
GROUP BY nc."Code"
  ,nc."Title"
-- Coalesce: Postgres sorts NULL first in descending order, which put every NOC code without jobs on top.
ORDER BY Coalesce(Sum(j."PositionsAvailable"), 0) DESC
  ,Count(j."JobId") DESC
  ,nc."Code";
