import { ArrowLeft, Copy, Download, FileSpreadsheet, Play, Printer } from 'lucide-react';
import { FormEvent, useEffect, useMemo, useState } from 'react';
import { Link, Navigate, useParams } from 'react-router-dom';
import { api, ApiError, saveBlob } from '../api';
import { ColumnChart, RankChart, Series, TrendChart } from '../components/Charts';
import { Alert, Button, Card, EmptyState, Field, PageHeader, Segmented, SortHeader, Spinner, useToast } from '../components/ui';
import { formatNumber, isoDate, MONTHS } from '../format';
import { useLoad } from '../hooks';
import { REPORTS } from './ReportsHome';

type Cell = string | number | null;

interface ReportTable {
  title: string | null;
  columns: { label: string; align: 'left' | 'right' }[];
  rows: Cell[][];
  footer: Cell[] | null;
}
interface ReportChart {
  title: string;
  type: 'line' | 'bar' | 'stacked' | 'hbar';
  series: Series[];
  data: Record<string, string | number>[];
}
interface Report {
  title: string;
  headerLines: { label: string; value: string }[];
  tables: ReportTable[];
  charts: ReportChart[];
  notes: string[];
  rowCount: number | null;
  totalCount: number | null;
  warning: string | null;
  fullExport: boolean;
}
interface Option {
  id: number | string;
  name: string;
}
interface Lookups {
  regions: Option[];
  regionsIncludingHidden: Option[];
  nocCategories: Record<'broad' | 'major' | 'subMajor' | 'minor' | 'unit', Option[]>;
  jobYears: number[];
  jobSeekerYears: number[];
}

type Params = Record<string, string>;
type Period = 'matrix' | 'range' | 'optionalRange';

interface Definition {
  period: Period;
  years: 'jobYears' | 'jobSeekerYears';
  jobSource?: boolean;
  region?: 'optional' | 'city';
  /** Also offer the regions that are hidden on the job board (Outside BC, Virtual Jobs, …). */
  hiddenRegions?: boolean;
  accountType?: boolean;
  cityType?: boolean;
  noc?: boolean;
}

const DEFINITIONS: Record<string, Definition> = {
  'job-seeker-account': { period: 'matrix', years: 'jobSeekerYears', region: 'optional', hiddenRegions: true, accountType: true },
  'job-seeker-detail': { period: 'optionalRange', years: 'jobSeekerYears' },
  'job-seekers-by-city': { period: 'optionalRange', years: 'jobSeekerYears', cityType: true, region: 'city' },
  'job-seekers-by-location': { period: 'matrix', years: 'jobSeekerYears' },
  'jobs-by-city': { period: 'range', years: 'jobYears', cityType: true, region: 'city', jobSource: true },
  'jobs-by-industry': { period: 'range', years: 'jobYears', region: 'optional' },
  'jobs-by-region': { period: 'matrix', years: 'jobYears', jobSource: true },
  'jobs-by-source': { period: 'matrix', years: 'jobYears' },
  'noc-code-summary': { period: 'range', years: 'jobYears', noc: true, jobSource: true },
  'top-20-noc-codes': { period: 'range', years: 'jobYears', jobSource: true },
};

const fiscalYear = (date: Date) => (date.getMonth() <= 2 ? date.getFullYear() : date.getFullYear() + 1);

/** Start/end month of the monthly presets, as [startYear, startMonth, endYear, endMonth] (months 1–12). */
function monthlyPreset(type: string, now = new Date()): [number, number, number, number] | null {
  const year = now.getFullYear();
  const month = now.getMonth() + 1;
  const fy = fiscalYear(now);
  switch (type) {
    case 'p12': {
      const start = new Date(year, now.getMonth() - 11, 1);
      return [start.getFullYear(), start.getMonth() + 1, year, month];
    }
    case 'ty':
      return [year, 1, year, month];
    case 'ly':
      return [year - 1, 1, year - 1, 12];
    case 'tfy':
      return [fy - 1, 4, fy, 3];
    case 'lfy':
      return [fy - 2, 4, fy - 1, 3];
    default:
      return null;
  }
}

/** Start/end date of the date-range presets, as ISO dates. */
function datePreset(type: string, now = new Date()): [string, string] | null {
  const year = now.getFullYear();
  const month = now.getMonth();
  const day = now.getDate();
  const range = (start: Date, end: Date = now): [string, string] => [isoDate(start), isoDate(end)];
  // Fiscal years run April to March; this is the calendar year the current one started in.
  const fiscalStart = month <= 2 ? year - 1 : year;
  switch (type) {
    case 'p30':
      return range(new Date(year, month, day - 29));
    case 'tw':
      return range(new Date(year, month, day - now.getDay()));
    case 'lw':
      return range(new Date(year, month, day - now.getDay() - 7), new Date(year, month, day - now.getDay() - 1));
    case 'tm':
      return range(new Date(year, month, 1));
    case 'lm':
      return range(new Date(year, month - 1, 1), new Date(year, month, 0));
    case 'ty':
      return range(new Date(year, 0, 1));
    case 'ly':
      return range(new Date(year - 1, 0, 1), new Date(year - 1, 11, 31));
    case 'tfy':
      return range(new Date(fiscalStart, 3, 1));
    case 'lfy':
      return range(new Date(fiscalStart - 1, 3, 1), new Date(fiscalStart, 2, 31));
    default:
      return null;
  }
}

/** Reports whose result tables can be re-sorted by clicking a column heading. */
const SORTABLE = new Set(['jobs-by-city', 'job-seekers-by-city', 'jobs-by-industry', 'noc-code-summary', 'top-20-noc-codes']);

function defaults(definition: Definition): Params {
  const now = new Date();
  const params: Params = {};
  if (definition.period === 'matrix') {
    const [startYear, startMonth, endYear, endMonth] = monthlyPreset('p12', now)!;
    Object.assign(params, {
      dateType: 'monthly',
      monthlyRangeType: 'p12',
      monthlyStartYear: String(startYear),
      monthlyStartMonth: String(startMonth),
      monthlyEndYear: String(endYear),
      monthlyEndMonth: String(endMonth),
      fiscalYearFrom: String(fiscalYear(now)),
      fiscalYearTo: String(fiscalYear(now)),
      weeklyYear: String(now.getFullYear()),
      weeklyMonth: String(now.getMonth() + 1),
    });
  } else {
    const [startDate, endDate] = datePreset('p30', now)!;
    Object.assign(params, { dateRangeType: 'p30', startDate, endDate });
    if (definition.period === 'optionalRange') params.dateType = 'any';
  }
  if (definition.jobSource) params.jobSourceId = '0';
  if (definition.accountType) params.reportType = 'ALL';
  if (definition.cityType) params.reportType = 'top20';
  if (definition.region) params.regionId = '';
  if (definition.noc) Object.assign(params, { nocCategoryLevel: 'all', nocCode: '', showZeroes: '' });
  return params;
}

/** Only the parameters that apply to the chosen period type are sent. */
function toQuery(definition: Definition, params: Params): Params {
  const query = { ...params };
  const drop = (...keys: string[]) => keys.forEach((key) => delete query[key]);
  drop('dateRangeType');
  if (definition.period === 'matrix') {
    if (params.dateType !== 'yearly') drop('fiscalYearFrom', 'fiscalYearTo');
    if (params.dateType !== 'weekly') drop('weeklyYear', 'weeklyMonth');
    if (params.dateType !== 'monthly') drop('monthlyRangeType', 'monthlyStartYear', 'monthlyStartMonth', 'monthlyEndYear', 'monthlyEndMonth');
  }
  if (definition.period === 'optionalRange' && params.dateType !== 'period') drop('startDate', 'endDate');
  if (definition.region === 'city' && params.reportType !== 'region') drop('regionId');
  if (definition.noc && params.nocCategoryLevel === 'all') drop('nocCode');
  return query;
}

function yearOptions(years: number[], extra: string[]): number[] {
  const now = new Date().getFullYear();
  const all = new Set<number>([...years, now, now + 1, ...extra.map(Number).filter(Boolean)]);
  return [...all].sort((a, b) => b - a);
}

function YearSelect({ value, onChange, years, format }: { value: string; onChange: (value: string) => void; years: number[]; format?: (year: number) => string }) {
  return (
    <select value={value} onChange={(e) => onChange(e.target.value)}>
      {years.map((year) => (
        <option key={year} value={year}>
          {format ? format(year) : year}
        </option>
      ))}
    </select>
  );
}

function MonthSelect({ value, onChange }: { value: string; onChange: (value: string) => void }) {
  return (
    <select value={value} onChange={(e) => onChange(e.target.value)}>
      {MONTHS.map((name, i) => (
        <option key={name} value={i + 1}>
          {name}
        </option>
      ))}
    </select>
  );
}

function ParameterForm({ definition, lookups, params, setParams, errors }: { definition: Definition; lookups: Lookups; params: Params; setParams: (params: Params) => void; errors: Record<string, string> }) {
  const set = (changes: Params) => setParams({ ...params, ...changes });
  const years = yearOptions(lookups[definition.years], [params.fiscalYearFrom, params.fiscalYearTo, params.weeklyYear, params.monthlyStartYear, params.monthlyEndYear]);
  const fiscalLabel = (year: number) => `${year - 1}/${String(year).slice(2)}`;
  const showDates = definition.period === 'range' || (definition.period === 'optionalRange' && params.dateType === 'period');
  const regionNeeded = definition.region === 'city' && params.reportType === 'region';

  const setDateRangeType = (type: string) => {
    const preset = datePreset(type);
    set(preset ? { dateRangeType: type, startDate: preset[0], endDate: preset[1] } : { dateRangeType: type });
  };

  const setRangeType = (type: string) => {
    const preset = monthlyPreset(type);
    set(
      preset
        ? { monthlyRangeType: type, monthlyStartYear: String(preset[0]), monthlyStartMonth: String(preset[1]), monthlyEndYear: String(preset[2]), monthlyEndMonth: String(preset[3]) }
        : { monthlyRangeType: type },
    );
  };

  return (
    <div className="params">
      {definition.accountType && (
        <Field label="Report type">
          <select value={params.reportType} onChange={(e) => set({ reportType: e.target.value })}>
            <option value="ALL">All sections</option>
            <option value="STATUS">Accounts by status</option>
            <option value="GROUPS">Job seeker employment groups</option>
            <option value="ACTIVITY">Account activity</option>
          </select>
        </Field>
      )}

      {definition.cityType && (
        <Field label="Report type">
          <select value={params.reportType} onChange={(e) => set({ reportType: e.target.value })}>
            <option value="top20">Top 20 cities</option>
            <option value="all">All cities</option>
            <option value="region">All cities in a region</option>
            <option value="top10byRegion">Top 10 cities in each region</option>
          </select>
        </Field>
      )}

      {definition.region === 'optional' && (
        <Field label="Region" error={errors.regionId}>
          <select value={params.regionId} onChange={(e) => set({ regionId: e.target.value })}>
            <option value="">All regions</option>
            {(definition.hiddenRegions ? lookups.regionsIncludingHidden : lookups.regions).map((r) => (
              <option key={r.id} value={r.id}>
                {r.name}
              </option>
            ))}
          </select>
        </Field>
      )}
      {regionNeeded && (
        <Field label="Region" required error={errors.regionId}>
          <select value={params.regionId} onChange={(e) => set({ regionId: e.target.value })}>
            <option value="">Select a region</option>
            {lookups.regions.map((r) => (
              <option key={r.id} value={r.id}>
                {r.name}
              </option>
            ))}
          </select>
        </Field>
      )}

      {definition.jobSource && (
        <Field label="Job source">
          <select value={params.jobSourceId} onChange={(e) => set({ jobSourceId: e.target.value })}>
            <option value="0">All sources</option>
            <option value="1">National Job Bank</option>
            <option value="2">External</option>
          </select>
        </Field>
      )}

      {definition.noc && (
        <>
          <Field label="NOC category level">
            <select value={params.nocCategoryLevel} onChange={(e) => set({ nocCategoryLevel: e.target.value, nocCode: '' })}>
              <option value="all">All NOC codes</option>
              <option value="broad">Broad category (1 digit)</option>
              <option value="major">Major group (2 digits)</option>
              <option value="subMajor">Sub-major group (3 digits)</option>
              <option value="minor">Minor group (4 digits)</option>
              <option value="unit">Unit group (5 digits)</option>
            </select>
          </Field>
          {params.nocCategoryLevel !== 'all' && (
            <Field label="NOC category" required error={errors.nocCode}>
              <select value={params.nocCode} onChange={(e) => set({ nocCode: e.target.value })}>
                <option value="">Select an option</option>
                {(lookups.nocCategories[params.nocCategoryLevel as keyof Lookups['nocCategories']] ?? []).map((c) => (
                  <option key={c.id} value={c.id}>
                    {c.name}
                  </option>
                ))}
              </select>
            </Field>
          )}
          <Field label="Rows">
            <label className="check">
              <input type="checkbox" checked={params.showZeroes === '1'} onChange={(e) => set({ showZeroes: e.target.checked ? '1' : '' })} /> Include NOC codes with no jobs
            </label>
          </Field>
        </>
      )}

      {definition.period === 'optionalRange' && (
        <Field label="Registration date">
          <Segmented
            label="Registration date"
            value={params.dateType}
            onChange={(value) => set({ dateType: value })}
            options={[
              { value: 'any', label: 'Any date' },
              { value: 'period', label: 'Date range' },
            ]}
          />
        </Field>
      )}
      {showDates && (
        <>
          <Field label="Date range">
            <select value={params.dateRangeType} onChange={(e) => setDateRangeType(e.target.value)}>
              <option value="p30">Past 30 days</option>
              <option value="tw">This week</option>
              <option value="lw">Last week</option>
              <option value="tm">This month</option>
              <option value="lm">Last month</option>
              <option value="ty">This calendar year</option>
              <option value="ly">Last calendar year</option>
              <option value="tfy">This fiscal year</option>
              <option value="lfy">Last fiscal year</option>
              <option value="custom">Custom range</option>
            </select>
          </Field>
          <Field label="From" required error={errors.startDate}>
            <input type="date" value={params.startDate} max={isoDate(new Date())} onChange={(e) => set({ dateRangeType: 'custom', startDate: e.target.value })} />
          </Field>
          <Field label="To" required error={errors.endDate}>
            <input type="date" value={params.endDate} max={isoDate(new Date())} onChange={(e) => set({ dateRangeType: 'custom', endDate: e.target.value })} />
          </Field>
        </>
      )}

      {definition.period === 'matrix' && (
        <>
          <Field label="Reporting period">
            <Segmented
              label="Reporting period"
              value={params.dateType}
              onChange={(value) => set({ dateType: value })}
              options={[
                { value: 'yearly', label: 'Fiscal year' },
                { value: 'monthly', label: 'Monthly' },
                { value: 'weekly', label: 'Weekly' },
              ]}
            />
          </Field>
          {params.dateType === 'yearly' && (
            <>
              <Field label="From fiscal year" error={errors.fiscalYearFrom}>
                <YearSelect years={years} value={params.fiscalYearFrom} onChange={(v) => set({ fiscalYearFrom: v })} format={fiscalLabel} />
              </Field>
              <Field label="To fiscal year">
                <YearSelect years={years} value={params.fiscalYearTo} onChange={(v) => set({ fiscalYearTo: v })} format={fiscalLabel} />
              </Field>
            </>
          )}
          {params.dateType === 'monthly' && (
            <>
              <Field label="Range" error={errors.monthlyStartMonth}>
                <select value={params.monthlyRangeType} onChange={(e) => setRangeType(e.target.value)}>
                  <option value="p12">Past 12 months</option>
                  <option value="ty">This calendar year</option>
                  <option value="ly">Last calendar year</option>
                  <option value="tfy">This fiscal year</option>
                  <option value="lfy">Last fiscal year</option>
                  <option value="custom">Custom (up to 12 months)</option>
                </select>
              </Field>
              {params.monthlyRangeType === 'custom' && (
                <>
                  <Field label="From month">
                    <div className="toolbar" style={{ marginBottom: 0 }}>
                      <MonthSelect value={params.monthlyStartMonth} onChange={(v) => set({ monthlyStartMonth: v })} />
                      <YearSelect years={years} value={params.monthlyStartYear} onChange={(v) => set({ monthlyStartYear: v })} />
                    </div>
                  </Field>
                  <Field label="To month">
                    <div className="toolbar" style={{ marginBottom: 0 }}>
                      <MonthSelect value={params.monthlyEndMonth} onChange={(v) => set({ monthlyEndMonth: v })} />
                      <YearSelect years={years} value={params.monthlyEndYear} onChange={(v) => set({ monthlyEndYear: v })} />
                    </div>
                  </Field>
                </>
              )}
            </>
          )}
          {params.dateType === 'weekly' && (
            <Field label="Month" error={errors.weeklyMonth}>
              <div className="toolbar" style={{ marginBottom: 0 }}>
                <MonthSelect value={params.weeklyMonth} onChange={(v) => set({ weeklyMonth: v })} />
                <YearSelect years={years} value={params.weeklyYear} onChange={(v) => set({ weeklyYear: v })} />
              </div>
            </Field>
          )}
        </>
      )}
    </div>
  );
}

// ------------------------------------------------------------------ export

/** The report as a flat grid (header lines, then each table), plus which rows are headings/totals. */
function toGrid(report: Report): { rows: Cell[][]; boldRows: number[] } {
  const rows: Cell[][] = [[report.title]];
  const boldRows = [0];
  for (const line of report.headerLines) rows.push([`${line.label}: ${line.value}`]);
  for (const table of report.tables) {
    rows.push([]);
    if (table.title) {
      boldRows.push(rows.length);
      rows.push([table.title]);
    }
    boldRows.push(rows.length);
    rows.push(table.columns.map((c) => c.label));
    rows.push(...table.rows);
    if (table.footer) {
      boldRows.push(rows.length);
      rows.push(table.footer);
    }
  }
  for (const note of report.notes) rows.push([], [note]);
  return { rows, boldRows };
}

/** Text cells that a spreadsheet would run as a formula are prefixed so they stay text. */
const csvCell = (cell: Cell) => {
  if (cell === null) return '';
  if (typeof cell === 'number') return String(cell);
  const text = /^[=+\-@\t\r]/.test(cell) ? `'${cell}` : cell;
  return /[",\n\r]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
};

const fileStem = (slug: string) => `${slug}-${isoDate(new Date())}`;

function ChartBlock({ chart }: { chart: ReportChart }) {
  if (chart.type === 'line') return <TrendChart data={chart.data} series={chart.series} />;
  if (chart.type === 'hbar') return <RankChart data={chart.data} series={chart.series} />;
  return <ColumnChart data={chart.data} series={chart.series} stacked={chart.type === 'stacked'} />;
}

const cellText = (cell: Cell) => (typeof cell === 'number' ? formatNumber(cell) : (cell ?? ''));

function compareCells(a: Cell, b: Cell): number {
  if (typeof a === 'number' && typeof b === 'number') return a - b;
  if (a === null || a === '') return b === null || b === '' ? 0 : -1;
  if (b === null || b === '') return 1;
  return String(a).localeCompare(String(b), undefined, { numeric: true, sensitivity: 'base' });
}

function ReportTableView({ table, sortable }: { table: ReportTable; sortable: boolean }) {
  // Unsorted, the rows keep the order the report produced them in.
  const [sort, setSort] = useState<{ column: number; dir: 'asc' | 'desc' } | null>(null);
  useEffect(() => setSort(null), [table]);

  const rows = useMemo(() => {
    if (!sort) return table.rows;
    const sign = sort.dir === 'asc' ? 1 : -1;
    return [...table.rows].sort((a, b) => sign * compareCells(a[sort.column], b[sort.column]));
  }, [table, sort]);

  // Text columns start A–Z, number columns start with the largest.
  const onSort = (key: string) => {
    const column = Number(key);
    const first = table.columns[column]?.align === 'right' ? 'desc' : 'asc';
    setSort((current) => (current?.column === column ? { column, dir: current.dir === 'asc' ? 'desc' : 'asc' } : { column, dir: first }));
  };

  return (
    <Card title={table.title ?? undefined}>
      <div className="table-wrap">
        <table>
          <thead>
            <tr>
              {table.columns.map((column, c) =>
                sortable ? (
                  <SortHeader key={c} label={column.label} column={String(c)} sort={String(sort?.column ?? '')} dir={sort?.dir ?? 'asc'} onSort={onSort} align={column.align === 'right' ? 'right' : undefined} />
                ) : (
                  <th key={c} className={column.align === 'right' ? 'num' : ''}>
                    {column.label}
                  </th>
                ),
              )}
            </tr>
          </thead>
          <tbody>
            {rows.map((row, r) => (
              <tr key={r}>
                {row.map((cell, c) => (
                  <td key={c} className={table.columns[c]?.align === 'right' ? 'num' : ''}>
                    {cellText(cell)}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
          {table.footer && (
            <tfoot>
              <tr>
                {table.footer.map((cell, c) => (
                  <th key={c} className={table.columns[c]?.align === 'right' ? 'num' : ''}>
                    {cellText(cell)}
                  </th>
                ))}
              </tr>
            </tfoot>
          )}
        </table>
      </div>
    </Card>
  );
}

function ReportView({ report, sortable }: { report: Report; sortable: boolean }) {
  const hasRows = report.tables.some((t) => t.rows.length > 0);
  return (
    <>
      <Card>
        <div className="report-meta">
          {report.headerLines.map((line) => (
            <span key={line.label}>
              <strong>{line.label}:</strong> {line.value}
            </span>
          ))}
          {report.rowCount !== null && report.totalCount !== null && report.rowCount < report.totalCount && (
            <span>
              <strong>Showing:</strong> {formatNumber(report.rowCount)} of {formatNumber(report.totalCount)} rows
            </span>
          )}
        </div>
        {report.warning && <Alert kind="warning">{report.warning}</Alert>}
        {report.notes.map((note) => (
          <p key={note} className="muted">
            {note}
          </p>
        ))}
      </Card>

      {report.charts.length > 0 && (
        <div className={`grid ${report.charts.length > 1 ? 'grid-2' : ''} no-print`}>
          {report.charts.map((chart) => (
            <Card key={chart.title} title={chart.title}>
              {chart.data.length ? <ChartBlock chart={chart} /> : <EmptyState>No data to chart.</EmptyState>}
            </Card>
          ))}
        </div>
      )}

      {!hasRows ? (
        <Card>
          <EmptyState>No results for the selected parameters.</EmptyState>
        </Card>
      ) : (
        report.tables.map((table, t) => <ReportTableView key={t} table={table} sortable={sortable} />)
      )}
    </>
  );
}

export function ReportPage() {
  const { slug = '' } = useParams();
  const toast = useToast();
  const definition = DEFINITIONS[slug];
  const meta = REPORTS.find((r) => r.slug === slug);
  const lookups = useLoad(() => api.get<Lookups>('/api/lookups'), []);
  const initial = useMemo(() => (definition ? defaults(definition) : {}), [definition]);
  const [params, setParams] = useState<Params>(initial);
  const [report, setReport] = useState<Report | null>(null);
  const [ranWith, setRanWith] = useState<Params | null>(null);
  const [running, setRunning] = useState(false);
  const [exporting, setExporting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});

  const run = async (values: Params) => {
    if (!definition) return;
    const query = toQuery(definition, values);
    setRunning(true);
    setError(null);
    setErrors({});
    try {
      setReport(await api.get<Report>(`/api/reports/${slug}`, query));
      setRanWith(query);
    } catch (e) {
      if (e instanceof ApiError && e.fieldErrors) setErrors(e.fieldErrors);
      else setError((e as Error).message);
    } finally {
      setRunning(false);
    }
  };

  // A new report starts from its own defaults. The detail report can be very large, so it only runs on request.
  useEffect(() => {
    setParams(initial);
    setReport(null);
    setRanWith(null);
    setError(null);
    setErrors({});
    if (definition && slug !== 'job-seeker-detail') void run(initial);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [slug]);

  // Covers bookmarks from the .NET admin such as /reports/Home.
  if (!definition || !meta) return <Navigate to="/reports" replace />;

  const guard = async (work: () => Promise<void>) => {
    setExporting(true);
    try {
      await work();
    } catch (e) {
      toast('error', (e as Error).message);
    } finally {
      setExporting(false);
    }
  };

  const exportExcel = () =>
    guard(async () => {
      if (!report) return;
      if (report.fullExport && ranWith) {
        await api.download(`/api/reports/${slug}/excel`, ranWith);
        return;
      }
      const { rows, boldRows } = toGrid(report);
      await api.downloadPost('/api/export/xlsx', { filename: `${fileStem(slug)}.xlsx`, sheetName: report.title, rows, boldRows }, `${fileStem(slug)}.xlsx`);
    });

  const exportCsv = () => {
    if (!report) return;
    const csv = toGrid(report)
      .rows.map((row) => row.map(csvCell).join(','))
      .join('\r\n');
    saveBlob(new Blob(['﻿', csv], { type: 'text/csv;charset=utf-8' }), `${fileStem(slug)}.csv`);
  };

  const copy = () =>
    guard(async () => {
      if (!report) return;
      await navigator.clipboard.writeText(
        toGrid(report)
          .rows.map((row) => row.map((cell) => String(cell ?? '').replace(/[\t\r\n]+/g, ' ')).join('\t'))
          .join('\n'),
      );
      toast('success', 'Report copied – paste it into a spreadsheet');
    });

  const submit = (event: FormEvent) => {
    event.preventDefault();
    void run(params);
  };

  return (
    <>
      <PageHeader
        title={meta.title}
        subtitle={
          <Link to="/reports" className="no-print">
            <ArrowLeft size={14} aria-hidden /> All reports
          </Link>
        }
        actions={
          report && (
            <>
              <Button icon={<FileSpreadsheet size={16} />} busy={exporting} onClick={exportExcel}>
                {report.fullExport ? 'Excel (all rows)' : 'Excel'}
              </Button>
              <Button icon={<Download size={16} />} onClick={exportCsv}>
                CSV
              </Button>
              <Button icon={<Copy size={16} />} onClick={copy}>
                Copy
              </Button>
              <Button icon={<Printer size={16} />} onClick={() => window.print()}>
                Print
              </Button>
            </>
          )
        }
      />

      <Card title="Parameters" className="no-print">
        {lookups.error && <Alert kind="error">{lookups.error}</Alert>}
        {!lookups.data ? (
          !lookups.error && <Spinner />
        ) : (
          <form onSubmit={submit}>
            <ParameterForm definition={definition} lookups={lookups.data} params={params} setParams={setParams} errors={errors} />
            <div className="form-actions">
              <Button type="button" onClick={() => setParams(initial)}>
                Reset
              </Button>
              <Button type="submit" variant="primary" busy={running} icon={<Play size={16} />}>
                Run report
              </Button>
            </div>
          </form>
        )}
      </Card>

      {error && <Alert kind="error">{error}</Alert>}
      {running && !report ? <Spinner label="Running report…" /> : report ? <div style={{ opacity: running ? 0.6 : 1 }}><ReportView report={report} sortable={SORTABLE.has(slug)} /></div> : !error && slug === 'job-seeker-detail' && (
        <Card>
          <EmptyState>Choose the registration dates and run the report. The screen shows the first rows; the Excel export contains them all.</EmptyState>
        </Card>
      )}
    </>
  );
}
