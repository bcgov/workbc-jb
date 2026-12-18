using System.Threading.Tasks;
using Newtonsoft.Json;
using Newtonsoft.Json.Linq;
using WorkBC.ElasticSearch.Models.Filters;
using WorkBC.ElasticSearch.Search.Queries;
using WorkBC.Tests.FakeServices;
using Xunit;

namespace WorkBC.Tests
{
    public class DateFilterQueryTests
    {
        [Theory]
        [InlineData("1", "now/d", "now+1d/d", null)]
        [InlineData("2", "now-3d/d", null, "now")]
        public async Task PresetDateFiltersUseFixedBcOffset(string selection, string expectedGte, string expectedLt, string expectedLte)
        {
            var filters = new JobSearchFilters
            {
                Page = 1,
                PageSize = 20,
                SearchDateSelection = selection
            };

            var query = new JobSearchQuery(new FakeGeocodingService(null), null, filters);
            string json = await query.ToJson(null, "jobsearch_main.json");

            JObject range = ExtractDatePostedRange(json);
            Assert.Equal(expectedGte, (string)range["gte"]);
            Assert.Equal("-07:00", (string)range["time_zone"]);

            if (expectedLt != null)
            {
                Assert.Equal(expectedLt, (string)range["lt"]);
            }

            if (expectedLte != null)
            {
                Assert.Equal(expectedLte, (string)range["lte"]);
            }
        }

        [Fact]
        public async Task CustomDateRangeUsesFixedBcOffset()
        {
            var filters = new JobSearchFilters
            {
                Page = 1,
                PageSize = 20,
                SearchDateSelection = "3",
                StartDate = new DateField { Year = 2026, Month = 12, Day = 18 },
                EndDate = new DateField { Year = 2026, Month = 12, Day = 18 }
            };

            var query = new JobSearchQuery(new FakeGeocodingService(null), null, filters);
            string json = await query.ToJson(null, "jobsearch_main.json");

            JObject range = ExtractDatePostedRange(json);
            Assert.Equal("2026-12-18T00:00:00.000", (string)range["gte"]);
            Assert.Equal("2026-12-18T23:59:59.999", (string)range["lte"]);
            Assert.Equal("-07:00", (string)range["time_zone"]);
        }

        private static JObject ExtractDatePostedRange(string json)
        {
            // keep dates as the literal strings sent to OpenSearch (JObject.Parse would turn
            // them into DateTimes and print them back in the current culture)
            var root = JsonConvert.DeserializeObject<JObject>(json,
                new JsonSerializerSettings { DateParseHandling = DateParseHandling.None });
            var must = (JArray)root["query"]["bool"]["must"];
            foreach (JToken group in must)
            {
                JToken should = group["bool"]?["should"];
                if (should is JArray arr && arr.Count > 0 && arr[0]["range"]?["DatePosted"] is JObject range)
                {
                    return range;
                }
            }

            Assert.True(false, "Expected DatePosted range filter in query JSON.");
            return null;
        }
    }
}

