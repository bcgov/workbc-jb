SELECT Count(*)
FROM "tvf_GetJobSeekersForDate"(@EndDate)
WHERE "AccountStatus" <> 99;
