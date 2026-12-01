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
    AND r."Id" NOT IN (
      0
      ,- 4
      ,- 5
      )
  )
  ,jobseekerdata
AS (
  SELECT jsl."RegionId"
    ,wp."FiscalYear"
    ,Sum(jsl."Value") AS "Value"
  FROM "JobSeekerStats" jsl
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jsl."WeeklyPeriodId"
  WHERE "LabelKey" = 'REGD'
  GROUP BY jsl."RegionId"
    ,wp."FiscalYear"
  )
SELECT d."Label"
  ,d."FiscalYear"
  ,Coalesce(jd."Value", 0) AS "Users"
  ,d."SortOrder"
FROM dimensions d
LEFT OUTER JOIN jobseekerdata jd ON d."FiscalYear" = jd."FiscalYear"
  AND d."RegionId" = jd."RegionId"
ORDER BY d."Label"
  ,d."FiscalYear";
