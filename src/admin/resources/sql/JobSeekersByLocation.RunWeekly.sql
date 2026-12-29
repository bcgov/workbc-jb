WITH dimensions
AS (
  SELECT DISTINCT r."Id" AS "RegionId"
    ,r."Name" AS "Label"
    ,wp."WeekOfMonth"
    ,wp."Id" AS "WeeklyPeriodId"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
    ,r."ListOrder" AS "SortOrder"
  FROM "WeeklyPeriods" wp
    ,"Regions" r
  WHERE wp."CalendarYear" = @Year
    AND wp."CalendarMonth" = @Month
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
    ,jsl."WeeklyPeriodId"
    ,jsl."Value"
  FROM "JobSeekerStats" jsl
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jsl."WeeklyPeriodId"
  WHERE "LabelKey" = 'REGD'
  )
SELECT d."Label"
  ,d."WeekOfMonth"
  ,d."CalendarMonth"
  ,d."CalendarYear"
  ,Coalesce(jd."Value", 0) AS "Users"
  ,d."SortOrder"
FROM dimensions d
LEFT OUTER JOIN jobseekerdata jd ON d."WeeklyPeriodId" = jd."WeeklyPeriodId"
  AND d."RegionId" = jd."RegionId"
ORDER BY d."Label"
  ,d."WeekOfMonth"
  ,d."CalendarMonth"
  ,d."CalendarYear";
