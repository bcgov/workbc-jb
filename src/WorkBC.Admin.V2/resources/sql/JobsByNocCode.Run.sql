WITH Jobs (
  "JobId"
  ,"PositionsAvailable"
  ,"NocCodeId2021"
  ,"JobSourceId"
  )
AS (
  SELECT j."JobId"
    ,j."PositionsAvailable" AS "Vacancies"
    ,j."NocCodeId2021"
    ,j."JobSourceId"
  FROM "tvf_GetJobsForDate"(@EndDate) j
  WHERE j."DateFirstImported" >= @StartDate
    AND j."DateFirstImported" < @EndDate
    AND (
      @JobSourceId = 0
      OR j."JobSourceId" = @JobSourceId
      )
  )
SELECT nc."Code" AS "NocCode2021"
  ,nc."Title" AS "NocTitle"
  ,Coalesce(Sum(j."PositionsAvailable"), 0) AS "Vacancies"
  ,Count(j."JobId") AS "Postings"
FROM "NocCodes2021" nc
LEFT OUTER JOIN "Jobs" j ON j."NocCodeId2021" = nc."Id"
{categoryPredicate}
GROUP BY nc."Code"
  ,nc."Title"
ORDER BY Sum(j."PositionsAvailable") DESC
  ,Count(j."JobId") DESC
  ,nc."Code";
