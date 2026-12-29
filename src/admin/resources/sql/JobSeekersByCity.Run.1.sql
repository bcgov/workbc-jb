SELECT Coalesce(l."City",'City not recorded') AS "City"
  ,Coalesce(r."Name",'N/A') AS "Region"
  ,Count(*) AS "Users"
FROM "AspNetUsers" u
LEFT OUTER JOIN "Locations" l ON l."LocationId" = u."LocationId"
LEFT OUTER JOIN "Regions" r ON r."Id" = l."RegionId"
WHERE u."AccountStatus" <> 99
  AND
    (@RegionId = 0
    OR l."RegionId" = @RegionId
  )
GROUP BY Coalesce(l."City",'City not recorded')
  ,Coalesce(r."Name",'N/A')
ORDER BY Count(*) DESC;
