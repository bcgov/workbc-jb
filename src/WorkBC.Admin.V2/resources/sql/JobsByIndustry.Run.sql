WITH jobdata
AS (
  SELECT j."IndustryId"
    ,Sum(j."PositionsAvailable") AS "Vacancies"
    ,Count(*) AS "Postings"
  FROM "tvf_GetJobsForDate"(@EndDate) j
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
