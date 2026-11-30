SELECT COUNT(*)
FROM "AspNetUsers" u
WHERE (
    CAST(@StartDate AS DATE) IS NULL
    OR u."DateRegistered" >= @StartDate
    )
  AND (
    CAST(@EndDate AS DATE) IS NULL
    OR u."DateRegistered" <= @EndDate
    );
