-- The job snapshot is the same one "tvf_GetJobsForDate"(@EndDate) returns (each job's latest version
-- in effect on @EndDate), written out so that the date range is applied while reading "JobVersions".
-- The function builds the snapshot of every job first and filters afterwards, which takes ~30 seconds.
SELECT l."City"
	,Coalesce(r."Name", 'N/A') AS "Region"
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
INNER JOIN "Locations" l ON l."LocationId" = j."LocationId"
INNER JOIN "Regions" r ON r."Id" = l."RegionId"
WHERE j."DateFirstImported" >= @StartDate
	AND j."DateFirstImported" < @EndDate
	AND (
		@RegionId = 0
		OR l."RegionId" = @RegionId
		)
	AND (
		@JobSourceId = 0
		OR j."JobSourceId" = @JobSourceId
		)
GROUP BY l."City"
	,Coalesce(r."Name", 'N/A')
ORDER BY Sum(j."PositionsAvailable") DESC;
