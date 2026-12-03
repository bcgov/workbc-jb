import { Area, AreaChart, Bar, BarChart, CartesianGrid, Cell, Legend, Line, LineChart, Pie, PieChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { compactNumber, formatNumber } from '../format';

// The first colour follows the theme (navy is unreadable on a dark card).
export const PALETTE = ['var(--chart-1)', '#fcba19', '#2e8540', '#5b8def', '#d8292f', '#7b4fc4', '#00a3a3', '#e3780c', '#a05195', '#5b6b7b'];

export interface Series {
  key: string;
  label: string;
}
type Point = Record<string, string | number>;

function ChartTooltip({ active, payload, label }: { active?: boolean; payload?: { name: string; value: number; color: string; payload: Point }[]; label?: string }) {
  if (!active || !payload?.length) return null;
  const detail = payload[0].payload.detail;
  return (
    <div className="chart-tooltip">
      <strong>
        {label ?? payload[0].name}
        {detail ? ` – ${detail}` : ''}
      </strong>
      {payload.map((entry) => (
        <div className="row" key={entry.name}>
          <span>
            <span className="dot" style={{ background: entry.color }} />
            {entry.name}
          </span>
          <b>{formatNumber(entry.value)}</b>
        </div>
      ))}
    </div>
  );
}

const axis = { tick: { fontSize: 12, fill: 'var(--muted)' }, tickLine: false, axisLine: { stroke: 'var(--border)' } };
const truncate = (text: string, max = 22) => (text.length > max ? `${text.slice(0, max - 1)}…` : text);

/** Time series: one line/area per series. */
export function TrendChart({ data, series, xKey = 'name', area }: { data: Point[]; series: Series[]; xKey?: string; area?: boolean }) {
  const Chart = area ? AreaChart : LineChart;
  return (
    <div className="chart">
      <ResponsiveContainer>
        <Chart data={data} margin={{ top: 8, right: 16, left: 0, bottom: 0 }}>
          <defs>
            {series.map((s, i) => (
              <linearGradient key={s.key} id={`fill-${s.key}`} x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" stopColor={PALETTE[i % PALETTE.length]} stopOpacity={0.35} />
                <stop offset="100%" stopColor={PALETTE[i % PALETTE.length]} stopOpacity={0.02} />
              </linearGradient>
            ))}
          </defs>
          <CartesianGrid strokeDasharray="3 3" stroke="var(--chart-grid)" vertical={false} />
          <XAxis dataKey={xKey} {...axis} minTickGap={18} />
          <YAxis {...axis} axisLine={false} tickFormatter={compactNumber} width={48} allowDecimals={false} />
          <Tooltip content={<ChartTooltip />} />
          {series.length > 1 && <Legend iconType="circle" wrapperStyle={{ fontSize: 12 }} />}
          {series.map((s, i) =>
            area ? (
              <Area key={s.key} type="monotone" dataKey={s.key} name={s.label} stroke={PALETTE[i % PALETTE.length]} strokeWidth={2.5} fill={`url(#fill-${s.key})`} />
            ) : (
              <Line key={s.key} type="monotone" dataKey={s.key} name={s.label} stroke={PALETTE[i % PALETTE.length]} strokeWidth={2.5} dot={{ r: 3 }} activeDot={{ r: 5 }} />
            ),
          )}
        </Chart>
      </ResponsiveContainer>
    </div>
  );
}

/** Vertical bars; `stacked` piles the series on top of each other. */
export function ColumnChart({ data, series, xKey = 'name', stacked }: { data: Point[]; series: Series[]; xKey?: string; stacked?: boolean }) {
  return (
    <div className="chart">
      <ResponsiveContainer>
        <BarChart data={data} margin={{ top: 8, right: 16, left: 0, bottom: 0 }}>
          <CartesianGrid strokeDasharray="3 3" stroke="var(--chart-grid)" vertical={false} />
          <XAxis dataKey={xKey} {...axis} minTickGap={12} />
          <YAxis {...axis} axisLine={false} tickFormatter={compactNumber} width={48} allowDecimals={false} />
          <Tooltip content={<ChartTooltip />} cursor={{ fill: 'var(--chart-cursor)' }} />
          {series.length > 1 && <Legend iconType="circle" wrapperStyle={{ fontSize: 12 }} />}
          {series.map((s, i) => (
            <Bar key={s.key} dataKey={s.key} name={s.label} stackId={stacked ? 'stack' : undefined} fill={PALETTE[i % PALETTE.length]} radius={stacked ? 0 : [4, 4, 0, 0]} maxBarSize={46} />
          ))}
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}

/** Horizontal ranking bars (top cities, industries, NOC codes…). */
export function RankChart({ data, series, yKey = 'name' }: { data: Point[]; series: Series[]; yKey?: string }) {
  return (
    <div className="chart" style={{ height: Math.max(220, data.length * (series.length > 1 ? 36 : 28) + 60) }}>
      <ResponsiveContainer>
        <BarChart data={data} layout="vertical" margin={{ top: 4, right: 24, left: 8, bottom: 0 }}>
          <CartesianGrid strokeDasharray="3 3" stroke="var(--chart-grid)" horizontal={false} />
          <XAxis type="number" {...axis} axisLine={false} tickFormatter={compactNumber} allowDecimals={false} />
          <YAxis type="category" dataKey={yKey} {...axis} width={150} tickFormatter={(v: string) => truncate(String(v))} interval={0} />
          <Tooltip content={<ChartTooltip />} cursor={{ fill: 'var(--chart-cursor)' }} />
          {series.length > 1 && <Legend iconType="circle" wrapperStyle={{ fontSize: 12 }} />}
          {series.map((s, i) => (
            <Bar key={s.key} dataKey={s.key} name={s.label} fill={PALETTE[i % PALETTE.length]} radius={[0, 4, 4, 0]} maxBarSize={18} />
          ))}
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}

export function DonutChart({ data, nameKey, valueKey }: { data: Point[]; nameKey: string; valueKey: string }) {
  const total = data.reduce((sum, point) => sum + Number(point[valueKey] ?? 0), 0);
  return (
    <div className="chart">
      <ResponsiveContainer>
        <PieChart>
          <Pie data={data} dataKey={valueKey} nameKey={nameKey} innerRadius="58%" outerRadius="85%" paddingAngle={2} stroke="none">
            {data.map((_, i) => (
              <Cell key={i} fill={PALETTE[i % PALETTE.length]} />
            ))}
          </Pie>
          <Tooltip content={<ChartTooltip />} />
          <Legend iconType="circle" wrapperStyle={{ fontSize: 12 }} />
          <text x="50%" y="44%" textAnchor="middle" dominantBaseline="middle" style={{ fontSize: 22, fontWeight: 700, fill: 'var(--text)' }}>
            {compactNumber(total)}
          </text>
          <text x="50%" y="53%" textAnchor="middle" dominantBaseline="middle" style={{ fontSize: 11, fill: 'var(--muted)' }}>
            total
          </text>
        </PieChart>
      </ResponsiveContainer>
    </div>
  );
}
