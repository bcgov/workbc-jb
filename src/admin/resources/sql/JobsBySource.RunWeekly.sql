WITH dimensions
AS (
  SELECT DISTINCT js."Id" AS "JobSourceId"
    ,js."GroupName" AS "Label"
    ,wp."WeekOfMonth"
    ,wp."Id" AS "WeeklyPeriodId"
    ,wp."CalendarMonth"
    ,wp."CalendarYear"
  FROM "WeeklyPeriods" wp
    ,"JobSources" js
  WHERE wp."CalendarYear" = @Year
    AND wp."CalendarMonth" = @Month
    AND wp."WeekStartDate" <= Now()
  )
  ,jobdata
AS (
  SELECT jr."JobSourceId"
    ,jr."WeeklyPeriodId"
    ,Sum(jr."PositionsAvailable") AS "Vacancies"
    ,Sum(jr."JobPostings") AS "Postings"
  FROM "JobStats" jr
  INNER JOIN "WeeklyPeriods" wp ON wp."Id" = jr."WeeklyPeriodId"
  GROUP BY jr."JobSourceId"
    ,jr."WeeklyPeriodId"
  )
SELECT d."Label"
  ,d."WeekOfMonth"
  ,d."CalendarMonth"
  ,d."CalendarYear"
  ,Coalesce(jd."Vacancies", 0) AS "Vacancies"
  ,Coalesce(jd."Postings", 0) AS "Postings"
FROM dimensions d
LEFT OUTER JOIN jobdata jd ON d."WeeklyPeriodId" = jd."WeeklyPeriodId"
  AND d."JobSourceId" = jd."JobSourceId"
ORDER BY d."Label"
  ,d."WeekOfMonth"
  ,d."CalendarMonth"
  ,d."CalendarYear";
