WITH dimensions
AS (
  SELECT DISTINCT r."Key"
    ,r."Label"
    ,wp."FiscalYear"
    ,r."IsTotal"
  FROM "WeeklyPeriods" wp
    ,"JobSeekerStatLabels" r
  WHERE wp."FiscalYear" >= @StartYear
    AND wp."FiscalYear" <= @EndYear
    AND wp."WeekStartDate" <= Now()
  )
  ,jobseekerdata
AS (
  SELECT jss."LabelKey"
    ,wp."FiscalYear"
    ,Sum(jss."Value") AS "Value"
  FROM "JobSeekerStats" jss
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jss."WeeklyPeriodId"
  INNER JOIN "JobSeekerStatLabels" rm ON rm."Key" = jss."LabelKey"
  WHERE rm."IsTotal" = false
    AND (
      CAST (@RegionId AS INT4) IS NULL
      OR jss."RegionId" = @RegionId
      )
  GROUP BY jss."LabelKey"
    ,wp."FiscalYear"
  UNION
  SELECT jss."LabelKey"
    ,wp."FiscalYear"
    ,Sum(jss."Value") AS "Value"
  FROM "JobSeekerStats" jss
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jss."WeeklyPeriodId"
  INNER JOIN "JobSeekerStatLabels" rm ON rm."Key" = jss."LabelKey"
  WHERE rm."IsTotal" = true
    AND (
      wp."IsEndOfFiscalYear" = true
      OR wp."Id" = @CurrentPeriodId
      )
    AND (
      CAST (@RegionId AS INT4) IS NULL
      OR jss."RegionId" = @RegionId
      )
  GROUP BY jss."LabelKey"
    ,wp."FiscalYear"
  )
SELECT d."Key" AS "LabelKey"
  ,d."Label"
  ,d."IsTotal"
  ,d."FiscalYear"
  ,Coalesce(jd."Value", 0) AS "Value"
FROM dimensions d
LEFT OUTER JOIN jobseekerdata jd ON d."FiscalYear" = jd."FiscalYear"
  AND d."Key" = jd."LabelKey"
ORDER BY d."Label"
  ,d."FiscalYear";
