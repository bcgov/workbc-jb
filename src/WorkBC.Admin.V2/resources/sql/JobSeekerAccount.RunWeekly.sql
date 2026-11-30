WITH dimensions
AS (
  SELECT DISTINCT r."Key"
    ,r."Label"
    ,wp."WeekOfMonth"
    ,wp."Id" AS "WeeklyPeriodId"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
    ,r."IsTotal"
  FROM "WeeklyPeriods" wp
    ,"JobSeekerStatLabels" r
  WHERE wp."CalendarYear" = @Year
    AND wp."CalendarMonth" = @Month
    AND wp."WeekStartDate" <= Now()
  )
  ,jobseekerdata
AS (
  SELECT jss."LabelKey"
    ,jss."WeeklyPeriodId"
    ,SUM(jss."Value") AS "Value"
  FROM "JobSeekerStats" jss
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jss."WeeklyPeriodId"
  WHERE CAST (@RegionId AS INT4) IS NULL
    OR jss."RegionId" = @RegionId
  GROUP BY jss."LabelKey"
    ,jss."WeeklyPeriodId"
  )
SELECT d."Key" AS "LabelKey"
  ,d."Label"
  ,d."IsTotal"
  ,d."WeekOfMonth"
  ,d."CalendarMonth"
  ,d."CalendarYear"
  ,Coalesce(jd."Value", 0) AS "Value"
FROM dimensions d
LEFT OUTER JOIN jobseekerdata jd ON d."WeeklyPeriodId" = jd."WeeklyPeriodId"
  AND d."Key" = jd."LabelKey"
ORDER BY d."Label"
  ,d."WeekOfMonth"
  ,d."CalendarMonth"
  ,d."CalendarYear";
