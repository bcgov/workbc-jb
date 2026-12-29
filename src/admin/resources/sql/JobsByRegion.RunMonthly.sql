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
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
    ,Sum(jr."PositionsAvailable") AS "Vacancies"
    ,Sum(jr."JobPostings") AS "Postings"
  FROM "JobStats" jr
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jr."WeeklyPeriodId"
  WHERE @JobSourceId = 0
    OR jr."JobSourceId" = @JobSourceId
  GROUP BY jr."RegionId"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
  )
SELECT d."Label"
  ,d."CalendarMonth"
  ,d."CalendarYear"
  ,Coalesce(jd."Vacancies", 0) AS "Vacancies"
  ,Coalesce(jd."Postings", 0) AS "Postings"
  ,d."SortOrder"
FROM dimensions d
LEFT OUTER JOIN jobdata jd ON d."CalendarMonth" = jd."CalendarMonth"
  AND d."CalendarYear" = jd."CalendarYear"
  AND d."RegionId" = jd."RegionId"
ORDER BY d."Label"
  ,d."CalendarYear"
  ,d."CalendarMonth";
