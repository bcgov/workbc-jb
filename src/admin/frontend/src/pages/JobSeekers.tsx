import { Eye, History, Lock, LogIn, Pencil, Search, Trash2, Unlock, UserCheck, UserPlus, UserX } from 'lucide-react';
import { useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { api } from '../api';
import { Alert, Badge, Button, Card, ConfirmDialog, DEFAULT_PAGE_SIZE, EmptyState, IconButton, PageHeader, Pagination, Segmented, SortHeader, Spinner, statusTone, useToast } from '../components/ui';
import { formatDate } from '../format';
import { useDebounced, useLoad } from '../hooks';

export interface LockInfo {
  dateLocked: string;
  lockedBy: string;
  byCurrentAdmin: boolean;
}

interface Row {
  id: string;
  firstName: string;
  lastName: string;
  email: string;
  accountStatus: string;
  city: string;
  province: string;
  country: string;
  lastModified: string;
  dateRegistered: string;
  lock: LockInfo | null;
}

interface Result {
  total: number;
  counts: { all: number; active: number; deactivated: number; pending: number; deleted: number };
  data: Row[];
}

type Action = { kind: 'activate' | 'deactivate' | 'delete' | 'unlock' | 'impersonate'; row: Row };

const ACTIONS: Record<Action['kind'], { title: string; confirm: string; danger?: boolean; done: string; text: (name: string) => string }> = {
  activate: { title: 'Activate account', confirm: 'Activate', done: 'Account activated', text: (n) => `Activate the account of ${n}? They will be able to sign in to the job board.` },
  deactivate: { title: 'Deactivate account', confirm: 'Deactivate', danger: true, done: 'Account deactivated', text: (n) => `Deactivate the account of ${n}? They will no longer be able to sign in.` },
  delete: { title: 'Delete account', confirm: 'Delete account', danger: true, done: 'Account deleted', text: (n) => `Delete the account of ${n}? The account is closed for good and cannot be reactivated.` },
  unlock: { title: 'Unlock record', confirm: 'Unlock', done: 'Record unlocked', text: (n) => `Unlock the record of ${n}? Any unsaved changes of the administrator holding the lock are lost.` },
  impersonate: { title: 'Log in as job seeker', confirm: 'Log in', done: 'Opening the job board…', text: (n) => `You will be signed in to the job board as ${n}. Everything you do there is recorded in the account history.` },
};

export function JobSeekers() {
  const [params, setParams] = useSearchParams();
  const navigate = useNavigate();
  const toast = useToast();
  const [search, setSearch] = useState(params.get('search') ?? '');
  const debounced = useDebounced(search);
  const status = params.get('status') ?? '';
  const sort = params.get('sort') ?? 'lastName';
  const dir = (params.get('dir') ?? 'asc') as 'asc' | 'desc';
  const page = Number(params.get('page') ?? 1);
  const pageSize = Number(params.get('pageSize') ?? DEFAULT_PAGE_SIZE);
  const [action, setAction] = useState<Action | null>(null);

  const update = (changes: Record<string, string | number>) => {
    const next = new URLSearchParams(params);
    for (const [key, value] of Object.entries(changes)) {
      if (value === '' || value === null) next.delete(key);
      else next.set(key, String(value));
    }
    setParams(next, { replace: true });
  };

  const { data, loading, error, reload } = useLoad(
    () => api.get<Result>('/api/job-seekers', { search: debounced, status, sort, dir, page, pageSize }),
    [debounced, status, sort, dir, page, pageSize],
  );

  const onSort = (column: string) => update({ sort: column, dir: sort === column && dir === 'asc' ? 'desc' : 'asc', page: 1 });
  const header = (label: string, column: string) => <SortHeader label={label} column={column} sort={sort} dir={dir} onSort={onSort} />;

  const run = async ({ kind, row }: Action) => {
    if (kind === 'impersonate') {
      const { url } = await api.post<{ url: string }>(`/api/job-seekers/${row.id}/impersonate`);
      window.location.assign(url);
      return;
    }
    if (kind === 'delete') await api.delete(`/api/job-seekers/${row.id}`);
    else await api.post(`/api/job-seekers/${row.id}/${kind}`);
    toast('success', ACTIONS[kind].done);
    reload();
  };

  const counts = data?.counts;
  const reset = () => {
    setSearch('');
    setParams(params.has('pageSize') ? { pageSize: params.get('pageSize')! } : {}, { replace: true });
  };
  const tab = (label: string, count: number | null | undefined) => (
    <>
      {label} {count !== null && count !== undefined && <span className="count">{count.toLocaleString()}</span>}
    </>
  );

  return (
    <>
      <PageHeader
        title="Job Seekers"
        subtitle="Search, edit and manage job seeker accounts"
        actions={
          <Button variant="primary" icon={<UserPlus size={16} />} onClick={() => navigate('/job-seekers/new')}>
            Add job seeker
          </Button>
        }
      />
      <Card>
        <div className="toolbar">
          <div className="search grow">
            <Search size={16} aria-hidden />
            <input
              type="search"
              placeholder="Search by first name, last name or email"
              aria-label="Search job seekers"
              value={search}
              onChange={(e) => {
                setSearch(e.target.value);
                update({ search: e.target.value, page: 1 });
              }}
            />
          </div>
          <Segmented
            label="Account status"
            value={status}
            onChange={(value) => update({ status: value, page: 1 })}
            options={[
              { value: '', label: tab('All', counts?.all) },
              { value: 'Active', label: tab('Active', counts?.active) },
              { value: 'Pending', label: tab('Pending', counts?.pending) },
              { value: 'Deactivated', label: tab('Deactivated', counts?.deactivated) },
              { value: 'Deleted', label: tab('Deleted', counts?.deleted) },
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
          <EmptyState>No job seekers match your search.</EmptyState>
        ) : (
          data && (
            <>
              <div className="table-wrap" style={{ opacity: loading ? 0.6 : 1 }}>
                <table>
                  <thead>
                    <tr>
                      {header('Last name', 'lastName')}
                      {header('First name', 'firstName')}
                      {header('Email', 'email')}
                      {header('Status', 'accountStatus')}
                      {header('City', 'city')}
                      {header('Registered', 'dateRegistered')}
                      {header('Last updated', 'lastModified')}
                      <th>
                        <span className="sr-only">Actions</span>
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.data.map((row) => {
                      const name = `${row.firstName} ${row.lastName}`.trim() || row.email;
                      const deleted = row.accountStatus === 'Deleted';
                      const lockedByOther = row.lock && !row.lock.byCurrentAdmin;
                      return (
                        <tr key={row.id}>
                          <td>
                            <Link to={`/job-seekers/${row.id}${deleted || lockedByOther ? '?mode=view' : ''}`}>{row.lastName || '—'}</Link>
                            {row.lock && (
                              <div className="lock-note" title={`Locked ${row.lock.dateLocked}`}>
                                <Lock size={12} aria-hidden /> {row.lock.byCurrentAdmin ? 'Being edited by you' : `Locked by ${row.lock.lockedBy}`}
                              </div>
                            )}
                          </td>
                          <td>{row.firstName}</td>
                          <td>{row.email}</td>
                          <td>
                            <Badge tone={statusTone(row.accountStatus)}>{row.accountStatus}</Badge>
                          </td>
                          <td>{[row.city, row.province !== 'British Columbia' ? row.province : '', row.country !== 'Canada' ? row.country : ''].filter(Boolean).join(', ')}</td>
                          <td>{formatDate(row.dateRegistered)}</td>
                          <td>{formatDate(row.lastModified)}</td>
                          <td className="actions">
                            {lockedByOther ? (
                              <IconButton label={`Unlock ${name}`} onClick={() => setAction({ kind: 'unlock', row })}>
                                <Unlock size={16} />
                              </IconButton>
                            ) : (
                              !deleted && (
                                <IconButton label={`Edit ${name}`} onClick={() => navigate(`/job-seekers/${row.id}`)}>
                                  <Pencil size={16} />
                                </IconButton>
                              )
                            )}
                            <IconButton label={`View ${name}`} onClick={() => navigate(`/job-seekers/${row.id}?mode=view`)}>
                              <Eye size={16} />
                            </IconButton>
                            <IconButton label={`History and comments for ${name}`} onClick={() => navigate(`/job-seekers/${row.id}/activity`)}>
                              <History size={16} />
                            </IconButton>
                            {row.accountStatus === 'Active' && (
                              <IconButton label={`Log in as ${name}`} onClick={() => setAction({ kind: 'impersonate', row })}>
                                <LogIn size={16} />
                              </IconButton>
                            )}
                            {row.accountStatus === 'Active' && (
                              <IconButton label={`Deactivate ${name}`} onClick={() => setAction({ kind: 'deactivate', row })}>
                                <UserX size={16} />
                              </IconButton>
                            )}
                            {(row.accountStatus === 'Deactivated' || row.accountStatus === 'Pending') && (
                              <IconButton label={`Activate ${name}`} onClick={() => setAction({ kind: 'activate', row })}>
                                <UserCheck size={16} />
                              </IconButton>
                            )}
                            {!deleted && (
                              <IconButton label={`Delete ${name}`} className="danger" onClick={() => setAction({ kind: 'delete', row })}>
                                <Trash2 size={16} />
                              </IconButton>
                            )}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
              <Pagination page={page} pageSize={pageSize} total={data.total} onPage={(p) => update({ page: p })} onPageSize={(size) => update({ pageSize: size, page: 1 })} />
            </>
          )
        )}
      </Card>

      {action && (
        <ConfirmDialog title={ACTIONS[action.kind].title} confirmLabel={ACTIONS[action.kind].confirm} danger={ACTIONS[action.kind].danger} onConfirm={() => run(action)} onClose={() => setAction(null)}>
          <p>{ACTIONS[action.kind].text(`${action.row.firstName} ${action.row.lastName}`.trim() || action.row.email)}</p>
        </ConfirmDialog>
      )}
    </>
  );
}
