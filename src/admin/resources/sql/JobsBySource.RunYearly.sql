WITH dimensions
AS (
  SELECT DISTINCT js."Id" AS "JobSourceId"
    ,js."GroupName" AS "Label"
    ,wp."FiscalYear"
  FROM "WeeklyPeriods" wp
    ,"JobSources" js
  WHERE wp."FiscalYear" >= @StartYear
    AND wp."FiscalYear" <= @EndYear
    AND wp."WeekStartDate" <= Now()
  )
  ,jobdata
AS (
  SELECT jr."JobSourceId"
    ,wp."FiscalYear"
    ,Sum(jr."PositionsAvailable") AS "Vacancies"
    ,Sum(jr."JobPostings") AS "Postings"
  FROM "JobStats" jr
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jr."WeeklyPeriodId"
  GROUP BY jr."JobSourceId"
    ,wp."FiscalYear"
  )
SELECT d."Label"
  ,d."FiscalYear"
  ,Coalesce(jd."Vacancies", 0) AS "Vacancies"
  ,Coalesce(jd."Postings", 0) AS "Postings"
FROM dimensions d
LEFT OUTER JOIN jobdata jd ON d."FiscalYear" = jd."FiscalYear"
  AND d."JobSourceId" = jd."JobSourceId"
ORDER BY d."Label"
  ,d."FiscalYear";
