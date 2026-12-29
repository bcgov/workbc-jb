WITH dimensions
AS (
  SELECT DISTINCT r."Id" AS "RegionId"
    ,r."Name" AS "Label"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
    ,r."ListOrder" AS "SortOrder"
  FROM "WeeklyPeriods" wp
    ,"Regions" r
  WHERE wp."WeekStartDate" >= @StartDate
    AND wp."WeekEndDate" <= @EndDate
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
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
    ,Sum(jsl."Value") AS "Value"
  FROM "JobSeekerStats" jsl
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jsl."WeeklyPeriodId"
  WHERE "LabelKey" = 'REGD'
  GROUP BY jsl."RegionId"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
  )
SELECT d."Label"
  ,d."CalendarMonth"
  ,d."CalendarYear"
  ,Coalesce(jd."Value", 0) AS "Users"
  ,d."SortOrder"
FROM dimensions d
LEFT OUTER JOIN jobseekerdata jd ON d."CalendarMonth" = jd."CalendarMonth"
  AND d."CalendarYear" = jd."CalendarYear"
  AND d."RegionId" = jd."RegionId"
ORDER BY d."Label"
  ,d."CalendarYear"
  ,d."CalendarMonth";
