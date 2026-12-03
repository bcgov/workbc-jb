import { BarChart3, Building2, FileSpreadsheet, Hash, MapPin, Map, Radio, Trophy, UserCog, Users } from 'lucide-react';
import { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { PageHeader } from '../components/ui';

export const REPORTS: { slug: string; title: string; description: string; icon: ReactNode; group: 'Job seekers' | 'Jobs' }[] = [
  { slug: 'job-seeker-account', title: 'Job Seeker Account Report', description: 'Accounts by status, employment group and activity over time.', icon: <UserCog size={22} />, group: 'Job seekers' },
  { slug: 'job-seeker-detail', title: 'Job Seeker Detail Report', description: 'One row per job seeker with profile details, for export to Excel.', icon: <FileSpreadsheet size={22} />, group: 'Job seekers' },
  { slug: 'job-seekers-by-city', title: 'Job Seekers by City', description: 'Where registered job seekers live, by city and region.', icon: <MapPin size={22} />, group: 'Job seekers' },
  { slug: 'job-seekers-by-location', title: 'Job Seekers by Location', description: 'Registrations by region, province and country over time.', icon: <Users size={22} />, group: 'Job seekers' },
  { slug: 'jobs-by-city', title: 'Jobs by City', description: 'Postings and vacancies by city.', icon: <Building2 size={22} />, group: 'Jobs' },
  { slug: 'jobs-by-industry', title: 'Jobs by Industry', description: 'Postings and vacancies by industry.', icon: <BarChart3 size={22} />, group: 'Jobs' },
  { slug: 'jobs-by-region', title: 'Jobs by Region', description: 'Postings and vacancies by region over time.', icon: <Map size={22} />, group: 'Jobs' },
  { slug: 'jobs-by-source', title: 'Jobs by Source', description: 'Postings and vacancies by job source over time.', icon: <Radio size={22} />, group: 'Jobs' },
  { slug: 'noc-code-summary', title: 'NOC Code Summary', description: 'Postings and vacancies by NOC 2021 code or category.', icon: <Hash size={22} />, group: 'Jobs' },
  { slug: 'top-20-noc-codes', title: 'Top 20 NOC Codes', description: 'The occupations with the most postings.', icon: <Trophy size={22} />, group: 'Jobs' },
];

export function ReportsHome() {
  return (
    <>
      <PageHeader title="Reports" subtitle="Job board statistics with charts, and export to Excel or CSV" />
      {(['Job seekers', 'Jobs'] as const).map((group) => (
        <section key={group}>
          <h2 className="report-table-title">{group}</h2>
          <div className="report-tiles">
            {REPORTS.filter((r) => r.group === group).map((report) => (
              <Link key={report.slug} to={`/reports/${report.slug}`} className="tile">
                <span className="kpi-icon">{report.icon}</span>
                <span>
                  <strong>{report.title}</strong>
                  <span className="muted">{report.description}</span>
                </span>
              </Link>
            ))}
          </div>
        </section>
      ))}
    </>
  );
}
