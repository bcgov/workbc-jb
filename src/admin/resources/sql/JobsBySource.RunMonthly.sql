WITH dimensions
AS (
  SELECT DISTINCT js."Id" AS "JobSourceId"
    ,js."GroupName" AS "Label"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
  FROM "WeeklyPeriods" wp
    ,"JobSources" js
  WHERE wp."WeekStartDate" >= @StartDate
    AND wp."WeekEndDate" <= @EndDate
    AND wp."WeekStartDate" <= Now()
  )
  ,jobdata
AS (
  SELECT jr."JobSourceId"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
    ,Sum(jr."PositionsAvailable") AS "Vacancies"
    ,Sum(jr."JobPostings") AS "Postings"
  FROM "JobStats" jr
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jr."WeeklyPeriodId"
  GROUP BY jr."JobSourceId"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
  )
SELECT d."Label"
  ,d."CalendarMonth"
  ,d."CalendarYear"
  ,Coalesce(jd."Vacancies", 0) AS "Vacancies"
  ,Coalesce(jd."Postings", 0) AS "Postings"
FROM dimensions d
LEFT OUTER JOIN jobdata jd ON d."CalendarMonth" = jd."CalendarMonth"
  AND d."CalendarYear" = jd."CalendarYear"
  AND d."JobSourceId" = jd."JobSourceId"
ORDER BY d."Label"
  ,d."CalendarYear"
  ,d."CalendarMonth";
