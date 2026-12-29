import { ExternalLink, History, Search, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { api } from '../api';
import { Alert, Badge, Button, Card, ConfirmDialog, DEFAULT_PAGE_SIZE, EmptyState, IconButton, Modal, PageHeader, Pagination, Segmented, SortHeader, Spinner, useToast } from '../components/ui';
import { formatDate, formatDateTime } from '../format';
import { useDebounced, useLoad } from '../hooks';

interface Job {
  jobId: string;
  title: string;
  employer: string;
  location: string;
  datePosted: string | null;
  expireDate: string | null;
  lastUpdated: string | null;
  jobSourceId: number;
  jobSource: string;
  originalSource: string;
  url: string | null;
}
interface JobHistory {
  jobId: string;
  title: string;
  city: string;
  items: { activity: string; date: string; editor: string; from: string | null; to: string | null }[];
}

function HistoryModal({ job, onClose }: { job: Job; onClose: () => void }) {
  const { data, loading, error } = useLoad(() => api.get<JobHistory>(`/api/jobs/${encodeURIComponent(job.jobId)}/history`), [job.jobId]);
  return (
    <Modal title={`History – ${job.title || job.jobId}`} onClose={onClose} wide>
      {error && <Alert kind="error">{error}</Alert>}
      {loading ? (
        <Spinner />
      ) : !data || data.items.length === 0 ? (
        <EmptyState>No recorded changes for this job.</EmptyState>
      ) : (
        <div className="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Date</th>
                <th>Activity</th>
                <th>From</th>
                <th>To</th>
                <th>Changed by</th>
              </tr>
            </thead>
            <tbody>
              {data.items.map((item, i) => (
                <tr key={i}>
                  <td style={{ whiteSpace: 'nowrap' }}>{formatDateTime(item.date)}</td>
                  <td>{item.activity}</td>
                  <td>{item.from ?? ''}</td>
                  <td>{item.to ?? ''}</td>
                  <td>{item.editor}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </Modal>
  );
}

export function Jobs() {
  const [params, setParams] = useSearchParams();
  const toast = useToast();
  const [search, setSearch] = useState(params.get('search') ?? '');
  const debounced = useDebounced(search);
  const filter = params.get('filter') ?? '';
  const sort = params.get('sort') ?? 'datePosted';
  const dir = (params.get('dir') ?? 'desc') as 'asc' | 'desc';
  const page = Number(params.get('page') ?? 1);
  const pageSize = Number(params.get('pageSize') ?? DEFAULT_PAGE_SIZE);
  const [historyFor, setHistoryFor] = useState<Job | null>(null);
  const [deleting, setDeleting] = useState<Job | null>(null);

  const update = (changes: Record<string, string | number>) => {
    const next = new URLSearchParams(params);
    for (const [key, value] of Object.entries(changes)) {
      if (value === '') next.delete(key);
      else next.set(key, String(value));
    }
    setParams(next, { replace: true });
  };

  const { data, loading, error, reload } = useLoad(
    () => api.get<{ total: number; data: Job[] }>('/api/jobs', { search: debounced, filter, sort, dir, page, pageSize }),
    [debounced, filter, sort, dir, page, pageSize],
  );

  const reset = () => {
    setSearch('');
    setParams(params.has('pageSize') ? { pageSize: params.get('pageSize')! } : {}, { replace: true });
  };

  const onSort = (column: string) => update({ sort: column, dir: sort === column && dir === 'asc' ? 'desc' : 'asc', page: 1 });
  const header = (label: string, column: string) => <SortHeader label={label} column={column} sort={sort} dir={dir} onSort={onSort} />;

  return (
    <>
      <PageHeader title="Job Postings" subtitle="Search active postings, review their history and remove postings from the job board" />
      <Card>
        <div className="toolbar">
          <div className="search grow">
            <Search size={16} aria-hidden />
            <input
              type="search"
              placeholder="Search by job title, job ID, job posting URL, employer or city"
              aria-label="Search job postings"
              value={search}
              onChange={(e) => {
                setSearch(e.target.value);
                update({ search: e.target.value, page: 1 });
              }}
            />
          </div>
          <Segmented
            label="Job source"
            value={filter}
            onChange={(value) => update({ filter: value, page: 1 })}
            options={[
              { value: '', label: 'All' },
              { value: 'federal', label: 'National Job Bank' },
              { value: 'external', label: 'External' },
            ]}
          />
          <Button variant="ghost" onClick={reset}>
            Reset search
          </Button>
        </div>

        {error && <Alert kind="error">{error}</Alert>}
        {loading && !data ? (
          <Spinner />
        ) : data && data.data.length === 0 ? (
          <EmptyState>No job postings match your search.</EmptyState>
        ) : (
          data && (
            <>
              <div className="table-wrap" style={{ opacity: loading ? 0.6 : 1 }}>
                <table>
                  <thead>
                    <tr>
                      {header('Job title', 'title')}
                      {header('Job ID', 'jobId')}
                      {header('Location', 'location')}
                      {header('Posted', 'datePosted')}
                      {header('Expires', 'expireDate')}
                      {header('Last updated', 'lastUpdated')}
                      {header('Source', 'jobSource')}
                      {header('Original source', 'originalSource')}
                      <th>
                        <span className="sr-only">Actions</span>
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.data.map((job) => (
                      <tr key={job.jobId}>
                        <td>
                          {job.url ? (
                            <a href={job.url} target="_blank" rel="noreferrer">
                              {job.title || '(untitled)'} <ExternalLink size={12} aria-label="opens in a new tab" />
                            </a>
                          ) : (
                            job.title || '(untitled)'
                          )}
                          {job.employer && <div className="muted">{job.employer}</div>}
                        </td>
                        <td className="mono">{job.jobId}</td>
                        <td>{job.location}</td>
                        <td>{formatDate(job.datePosted)}</td>
                        <td>{formatDate(job.expireDate)}</td>
                        <td>{formatDate(job.lastUpdated)}</td>
                        <td>
                          <Badge tone={job.jobSourceId === 1 ? 'blue' : 'amber'}>{job.jobSource}</Badge>
                        </td>
                        <td>{job.originalSource}</td>
                        <td className="actions">
                          <IconButton label={`History of ${job.title || job.jobId}`} onClick={() => setHistoryFor(job)}>
                            <History size={16} />
                          </IconButton>
                          {/* National Job Bank postings come back with the next import, so only external ones can be removed. */}
                          {job.jobSourceId !== 1 && (
                            <IconButton label={`Delete ${job.title || job.jobId}`} className="danger" onClick={() => setDeleting(job)}>
                              <Trash2 size={16} />
                            </IconButton>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <Pagination page={page} pageSize={pageSize} total={data.total} onPage={(p) => update({ page: p })} onPageSize={(size) => update({ pageSize: size, page: 1 })} />
            </>
          )
        )}
      </Card>

      {historyFor && <HistoryModal job={historyFor} onClose={() => setHistoryFor(null)} />}
      {deleting && (
        <ConfirmDialog
          title="Delete job posting"
          confirmLabel="Delete posting"
          danger
          onClose={() => setDeleting(null)}
          onConfirm={async () => {
            await api.delete(`/api/jobs/${encodeURIComponent(deleting.jobId)}`);
            toast('success', 'Job posting deleted');
            reload();
          }}
        >
          <p>
            Remove <strong>{deleting.title || deleting.jobId}</strong> ({deleting.jobId}) from the job board? It is taken out of search right away and will not be re-imported.
          </p>
        </ConfirmDialog>
      )}
    </>
  );
}
