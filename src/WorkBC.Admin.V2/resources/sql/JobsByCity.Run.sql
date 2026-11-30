SELECT l."City"
	,Coalesce(r."Name", 'N/A') AS "Region"
	,Sum(j."PositionsAvailable") AS "Vacancies"
	,Count(*) AS "Postings"
FROM "tvf_GetJobsForDate"(@EndDate) j
INNER JOIN "Locations" l ON l."LocationId" = j."LocationId"
INNER JOIN "Regions" r ON r."Id" = l."RegionId"
WHERE j."DateFirstImported" >= @StartDate
	AND j."DateFirstImported" < @EndDate
	AND (
		@RegionId = 0
		OR l."RegionId" = @RegionId
		)
	AND (
		@JobSourceId = 0
		OR j."JobSourceId" = @JobSourceId
		)
GROUP BY l."City"
	,Coalesce(r."Name", 'N/A')
ORDER BY Sum(j."PositionsAvailable") DESC;
