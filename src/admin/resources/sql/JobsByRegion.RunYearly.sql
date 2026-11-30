WITH dimensions
AS (
  SELECT DISTINCT r."Id" AS "RegionId"
    ,r."Name" AS "Label"
    ,wp."FiscalYear"
    ,r."ListOrder" AS "SortOrder"
  FROM "WeeklyPeriods" wp
    ,"Regions" r
  WHERE wp."FiscalYear" >= @StartYear
    AND wp."FiscalYear" <= @EndYear
    AND wp."WeekStartDate" <= Now()
    AND (
      r."IsHidden" = false
      OR r."Id" IN (
        0
        ,- 4
        ,- 5
        )
      )
  )
  ,jobdata
AS (
  SELECT jr."RegionId"
    ,wp."FiscalYear"
    ,Sum(jr."PositionsAvailable") AS "Vacancies"
    ,Sum(jr."JobPostings") AS "Postings"
  FROM "JobStats" jr
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jr."WeeklyPeriodId"
  WHERE @JobSourceId = 0
    OR jr."JobSourceId" = @JobSourceId
  GROUP BY jr."RegionId"
    ,wp."FiscalYear"
  )
SELECT d."Label"
  ,d."FiscalYear"
  ,Coalesce(jd."Vacancies", 0) AS "Vacancies"
  ,Coalesce(jd."Postings", 0) AS "Postings"
  ,d."SortOrder"
FROM dimensions d
LEFT OUTER JOIN jobdata jd ON d."FiscalYear" = jd."FiscalYear"
  AND d."RegionId" = jd."RegionId"
ORDER BY d."Label"
  ,d."FiscalYear";
