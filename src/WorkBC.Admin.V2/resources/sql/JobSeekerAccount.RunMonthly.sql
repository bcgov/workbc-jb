WITH dimensions
AS (
  SELECT DISTINCT r."Key"
    ,r."Label"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
    ,r."IsTotal"
  FROM "WeeklyPeriods" wp
    ,"JobSeekerStatLabels" r
  WHERE wp."WeekStartDate" >= @StartDate
    AND wp."WeekEndDate" <= @EndDate
    AND wp."WeekStartDate" <= Now()
  )
  ,jobseekerdata
AS (
  SELECT jss."LabelKey"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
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
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
  UNION
  SELECT jss."LabelKey"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
    ,Sum(jss."Value") AS "Value"
  FROM "JobSeekerStats" jss
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jss."WeeklyPeriodId"
  INNER JOIN "JobSeekerStatLabels" rm ON rm."Key" = jss."LabelKey"
  WHERE rm."IsTotal" = true
    AND (
      wp."IsEndOfMonth" = true
      OR wp."Id" = @CurrentPeriodId
      )
    AND (
      CAST (@RegionId AS INT4) IS NULL
      OR jss."RegionId" = @RegionId
      )
  GROUP BY jss."LabelKey"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
  )
SELECT d."Key" AS "LabelKey"
  ,d."Label"
  ,d."IsTotal"
  ,d."CalendarMonth"
  ,d."CalendarYear"
  ,Coalesce(jd."Value", 0) AS "Value"
FROM dimensions d
LEFT OUTER JOIN jobseekerdata jd ON d."CalendarMonth" = jd."CalendarMonth"
  AND d."CalendarYear" = jd."CalendarYear"
  AND d."Key" = jd."LabelKey"
ORDER BY d."Label"
  ,d."CalendarYear"
  ,d."CalendarMonth";
