using System;
using System.Collections.Generic;
using WorkBC.ElasticSearch.Models.JobAttributes;

namespace WorkBC.Web.Helpers
{
    /// <summary>
    ///     Converts the UTC dates stored in OpenSearch to B.C. wall-clock time before they are shown.
    /// </summary>
    /// <remarks>
    ///     OpenSearch stores DatePosted / LastUpdated as UTC, and the "Date Posted" filters count
    ///     B.C. days (fixed -07:00, see JobSearchQuery). Without this, Innovibe dates (stored
    ///     without an offset) were displayed as the UTC calendar date, so a job posted at 5 pm
    ///     Pacific showed "tomorrow" and the "Today" count did not match the list.
    ///     A fixed offset is used because B.C. stays on UTC-7 year-round and the bundled zone
    ///     databases (.NET image, OpenSearch, older browsers) may still apply UTC-8 in winter.
    ///     The result has no offset, so the browser displays it as-is.
    /// </remarks>
    public static class BcTime
    {
        private static readonly TimeSpan Offset = TimeSpan.FromHours(-7);

        public static DateTime FromUtc(DateTime value)
        {
            // Values parsed with an offset ("+00:00", federal) arrive as Local kind;
            // values without one (Innovibe) arrive as Unspecified and are already UTC.
            DateTime utc = value.Kind == DateTimeKind.Local
                ? value.ToUniversalTime()
                : DateTime.SpecifyKind(value, DateTimeKind.Utc);

            // bad data within 7 hours of DateTime.MinValue can't be shifted: show it as-is
            // instead of throwing and failing the whole search page
            if (utc < DateTime.MinValue - Offset)
            {
                return value;
            }

            return DateTime.SpecifyKind(utc + Offset, DateTimeKind.Unspecified);
        }

        /// <summary>
        ///     Converts DatePosted and LastUpdated of OpenSearch jobs to B.C. time (in place).
        ///     ExpireDate is left alone: federal expiry is a date-only value.
        /// </summary>
        public static void ConvertJobDates(IEnumerable<Source> jobs)
        {
            if (jobs == null)
            {
                return;
            }

            foreach (Source job in jobs)
            {
                if (job == null)
                {
                    continue;
                }

                if (job.DatePosted.HasValue)
                {
                    job.DatePosted = FromUtc(job.DatePosted.Value);
                }

                if (job.LastUpdated != default)
                {
                    job.LastUpdated = FromUtc(job.LastUpdated);
                }
            }
        }
    }
}
