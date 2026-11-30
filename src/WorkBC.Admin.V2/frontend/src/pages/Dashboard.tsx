import { Briefcase, ClipboardList, RefreshCw, UserCheck, UserPlus, Users } from 'lucide-react';
import { ReactNode, useRef } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../api';
import { useAuth } from '../auth';
import { ColumnChart, DonutChart, RankChart, TrendChart } from '../components/Charts';
import { Alert, Button, Card, EmptyState, PageHeader, Spinner } from '../components/ui';
import { formatDateTime, formatNumber } from '../format';
import { useLoad } from '../hooks';

interface DashboardData {
  generatedAt: string;
  jobSeekersByStatus: { status: string; count: number }[];
  registrationsByMonth: { month: string; label: string; count: number }[];
  registrationsByDay: { date: string; label: string; count: number }[];
  jobsBySource: { source: string; postings: number; vacancies: number }[];
  jobsImportedByDay: { date: string; label: string; federal: number; external: number }[];
  jobsByRegion: { region: string; postings: number; vacancies: number }[];
  topCities: { city: string; postings: number; vacancies: number }[];
  topIndustries: { industry: string; postings: number; vacancies: number }[];
  employmentGroups: { group: string; count: number }[];
  recentActivity: { jobSeekerId: string; jobSeeker: string; field: string; date: string; editor: string }[];
}

function Kpi({ icon, tone = '', value, label }: { icon: ReactNode; tone?: string; value: number | null; label: string }) {
  return (
    <div className="kpi">
      <div className={`kpi-icon ${tone}`}>{icon}</div>
      <div>
        <div className="kpi-value">{formatNumber(value)}</div>
        <div className="kpi-label">{label}</div>
      </div>
    </div>
  );
}

function Section({ title, empty, children, actions }: { title: string; empty: boolean; children: ReactNode; actions?: ReactNode }) {
  return (
    <Card title={title} actions={actions}>
      {empty ? <EmptyState>No data available.</EmptyState> : children}
    </Card>
  );
}

const sum = <T,>(rows: T[], pick: (row: T) => number) => rows.reduce((total, row) => total + pick(row), 0);

export function Dashboard() {
  const { can, me } = useAuth();
  // The server keeps the figures for ten minutes; the Refresh button asks for a recount.
  const recount = useRef(false);
  const { data, loading, error, reload } = useLoad(() => {
    const query = recount.current ? { refresh: 1 } : undefined;
    recount.current = false;
    return api.get<DashboardData>('/api/dashboard', query);
  }, []);
  const refresh = () => {
    recount.current = true;
    reload();
  };

  if (loading && !data) return <Spinner label="Loading dashboard…" />;
  if (error || !data) return <Alert kind="error">{error ?? 'The dashboard could not be loaded.'}</Alert>;

  const status = (name: string) => data.jobSeekersByStatus.find((s) => s.status === name)?.count ?? (data.jobSeekersByStatus.length ? 0 : null);
  const hasJobs = data.jobsBySource.length > 0;
  const postings = hasJobs ? sum(data.jobsBySource, (r) => r.postings) : null;
  const vacancies = hasJobs ? sum(data.jobsBySource, (r) => r.vacancies) : null;
  const registrations30 = data.registrationsByDay.length ? sum(data.registrationsByDay, (r) => r.count) : null;
  const imported30 = data.jobsImportedByDay.length ? sum(data.jobsImportedByDay, (r) => r.federal + r.external) : null;

  return (
    <>
      <PageHeader
        title={`Welcome${me?.user?.givenName ? `, ${me.user.givenName}` : ''}`}
        subtitle={`Job board at a glance · as of ${data.generatedAt}`}
        actions={
          <Button icon={<RefreshCw size={16} />} busy={loading} onClick={refresh}>
            Refresh
          </Button>
        }
      />

      <div className="kpis">
        <Kpi icon={<UserCheck size={22} />} tone="green" value={status('Active')} label="Active job seekers" />
        <Kpi icon={<Users size={22} />} tone="gold" value={status('Pending')} label="Pending activation" />
        <Kpi icon={<UserPlus size={22} />} value={registrations30} label="New registrations (30 days)" />
        <Kpi icon={<Briefcase size={22} />} value={postings} label="Active job postings" />
        <Kpi icon={<ClipboardList size={22} />} tone="green" value={vacancies} label="Open positions" />
        <Kpi icon={<Briefcase size={22} />} tone="gold" value={imported30} label="Jobs imported (30 days)" />
      </div>

      <div className="grid grid-21">
        <Section title="Job seeker registrations – last 12 months" empty={!data.registrationsByMonth.length}>
          <TrendChart area data={data.registrationsByMonth} xKey="label" series={[{ key: 'count', label: 'Registrations' }]} />
        </Section>
        <Section title="Active postings by source" empty={!hasJobs}>
          <DonutChart data={data.jobsBySource} nameKey="source" valueKey="postings" />
        </Section>
      </div>

      <div className="grid grid-2">
        <Section title="New jobs imported per day – last 30 days" empty={!data.jobsImportedByDay.length}>
          <ColumnChart
            stacked
            data={data.jobsImportedByDay}
            xKey="label"
            series={[
              { key: 'federal', label: 'National Job Bank' },
              { key: 'external', label: 'External' },
            ]}
          />
        </Section>
        <Section title="Registrations per day – last 30 days" empty={!data.registrationsByDay.length}>
          <ColumnChart data={data.registrationsByDay} xKey="label" series={[{ key: 'count', label: 'Registrations' }]} />
        </Section>
      </div>

      <div className="grid grid-2">
        <Section title="Active jobs by region" empty={!data.jobsByRegion.length}>
          <RankChart
            data={data.jobsByRegion}
            yKey="region"
            series={[
              { key: 'vacancies', label: 'Open positions' },
              { key: 'postings', label: 'Postings' },
            ]}
          />
        </Section>
        <Section title="Top 10 cities by active postings" empty={!data.topCities.length}>
          <RankChart
            data={data.topCities}
            yKey="city"
            series={[
              { key: 'vacancies', label: 'Open positions' },
              { key: 'postings', label: 'Postings' },
            ]}
          />
        </Section>
      </div>

      <div className="grid grid-2">
        <Section title="Active job seekers by employment group" empty={!data.employmentGroups.length}>
          <RankChart data={data.employmentGroups} yKey="group" series={[{ key: 'count', label: 'Job seekers' }]} />
        </Section>
        <Section title="Top industries (National Job Bank postings)" empty={!data.topIndustries.length}>
          <RankChart data={data.topIndustries} yKey="industry" series={[{ key: 'postings', label: 'Postings' }]} />
        </Section>
      </div>

      {can('Admin') && (
        <Section title="Recent job seeker changes" empty={!data.recentActivity.length} actions={<Link to="/job-seekers">All job seekers</Link>}>
          <ul className="timeline">
            {data.recentActivity.map((item, i) => (
              <li key={i}>
                <span className="when">{formatDateTime(item.date)}</span>
                <span>
                  <Link to={`/job-seekers/${item.jobSeekerId}/activity`}>{item.jobSeeker || 'Job seeker'}</Link> – {item.field}{' '}
                  <span className="muted">by {item.editor}</span>
                </span>
              </li>
            ))}
          </ul>
        </Section>
      )}
    </>
  );
}
