-- The job snapshot is the same one "tvf_GetJobsForDate"(@EndDate) returns (each job's latest version
-- in effect on @EndDate), written out so that the date range is applied while reading "JobVersions".
-- The function builds the snapshot of every job first and filters afterwards, which takes ~30 seconds.
WITH jobdata
AS (
  SELECT j."IndustryId"
    ,Sum(j."PositionsAvailable") AS "Vacancies"
    ,Count(*) AS "Postings"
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
  INNER JOIN "Locations" ll ON ll."LocationId" = j."LocationId"
  WHERE j."DateFirstImported" >= @StartDate
    AND j."DateFirstImported" < @EndDate
    AND (
      @RegionId = 0
      OR ll."RegionId" = @RegionId
      )
    AND j."JobSourceId" = 1
  GROUP BY j."IndustryId"
  )
SELECT i."Id"
  ,i."Title" AS "Industry"
  ,Coalesce("Vacancies", 0) AS "Vacancies"
  ,Coalesce("Postings", 0) AS "Postings"
FROM "Industries" i
LEFT OUTER JOIN jobdata j ON j."IndustryId" = i."Id"
WHERE i."Id" NOT IN (
    38
    ,33
    )
ORDER BY "Vacancies" DESC
  ,"Postings" DESC
  ,"Title";
