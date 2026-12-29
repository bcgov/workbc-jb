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
    ,jr."WeeklyPeriodId"
    ,Sum(jr."PositionsAvailable") AS "Vacancies"
    ,Sum(jr."JobPostings") AS "Postings"
  FROM "JobStats" jr
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jr."WeeklyPeriodId"
  WHERE @JobSourceId = 0
    OR jr."JobSourceId" = @JobSourceId
  GROUP BY jr."RegionId"
    ,jr."WeeklyPeriodId"
  )
SELECT d."Label"
  ,d."WeekOfMonth"
  ,d."CalendarMonth"
  ,d."CalendarYear"
  ,Coalesce(jd."Vacancies", 0) AS "Vacancies"
  ,Coalesce(jd."Postings", 0) AS "Postings"
  ,d."SortOrder"
FROM dimensions d
LEFT OUTER JOIN jobdata jd ON d."WeeklyPeriodId" = jd."WeeklyPeriodId"
  AND d."RegionId" = jd."RegionId"
ORDER BY d."Label"
  ,d."WeekOfMonth"
  ,d."CalendarMonth"
  ,d."CalendarYear";
