import { Lock, Pencil, Search, Trash2, Unlock, UserPlus } from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';
import { api, ApiError } from '../api';
import { useAuth } from '../auth';
import { Alert, Badge, Button, Card, ConfirmDialog, EmptyState, Field, IconButton, Modal, PageHeader, SortHeader, Spinner, useToast } from '../components/ui';
import { formatDateTime } from '../format';
import { useLoad } from '../hooks';

interface AdminLock {
  dateLocked: string;
  lockedBy: string;
  byCurrentAdmin: boolean;
  continueEditing?: boolean;
}
interface Admin {
  id: number;
  samAccountName: string;
  displayName: string;
  guid: string;
  adminLevel: number;
  adminLevelLabel: string;
  deleted: boolean;
  dateCreated: string | null;
  dateUpdated: string | null;
  dateLastLogin: string | null;
  lock: AdminLock | null;
  readOnly?: boolean;
}
type SortColumn = 'displayName' | 'samAccountName' | 'adminLevel' | 'dateLastLogin' | 'dateCreated' | 'dateUpdated';

interface Level {
  id: number;
  name: string;
}

function LevelSelect({ levels, value, onChange, disabled }: { levels: Level[]; value: number | null; onChange: (level: number | null) => void; disabled?: boolean }) {
  return (
    <select value={value ?? ''} disabled={disabled} onChange={(e) => onChange(e.target.value === '' ? null : Number(e.target.value))}>
      <option value="">Select an account type</option>
      {levels.map((level) => (
        <option key={level.id} value={level.id}>
          {level.name}
        </option>
      ))}
    </select>
  );
}

function AddDialog({ levels, onClose, onSaved }: { levels: Level[]; onClose: () => void; onSaved: () => void }) {
  const [username, setUsername] = useState('');
  const [found, setFound] = useState<{ guid: string; samAccountName: string; displayName: string } | null>(null);
  const [level, setLevel] = useState<number | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [looking, setLooking] = useState(false);
  const [saving, setSaving] = useState(false);

  const lookup = async (event: FormEvent) => {
    event.preventDefault();
    setLooking(true);
    setErrors({});
    setFound(null);
    try {
      setFound(await api.post('/api/admin-accounts/lookup-idir', { username: username.trim() }));
    } catch (e) {
      setErrors({ samAccountName: (e as Error).message });
    } finally {
      setLooking(false);
    }
  };

  const save = async () => {
    setSaving(true);
    setErrors({});
    try {
      await api.post('/api/admin-accounts', { samAccountName: found?.samAccountName ?? username, displayName: found?.displayName ?? '', guid: found?.guid ?? '', adminLevel: level });
      onSaved();
      onClose();
    } catch (e) {
      setErrors(e instanceof ApiError && e.fieldErrors ? e.fieldErrors : { form: (e as Error).message });
      setSaving(false);
    }
  };

  return (
    <Modal
      title="Add admin account"
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" busy={saving} disabled={!found || level === null} onClick={save}>
            Add account
          </Button>
        </>
      }
    >
      {errors.form && <Alert kind="error">{errors.form}</Alert>}
      <form onSubmit={lookup}>
        <Field label="IDIR username" required error={errors.samAccountName} hint="Enter the IDIR username, then look it up in the government directory.">
          <div className="toolbar" style={{ marginBottom: 0 }}>
            <input
              className="grow"
              value={username}
              maxLength={20}
              autoFocus
              onChange={(e) => {
                setUsername(e.target.value);
                setFound(null);
              }}
            />
            <Button type="submit" busy={looking} disabled={!username.trim()} icon={<Search size={16} />}>
              Look up
            </Button>
          </div>
        </Field>
      </form>
      <Field label="Name" error={errors.displayName}>
        <input value={found?.displayName ?? ''} readOnly placeholder="Filled in by the IDIR lookup" />
      </Field>
      <Field label="Account type" required error={errors.adminLevel}>
        <LevelSelect levels={levels} value={level} onChange={setLevel} />
      </Field>
    </Modal>
  );
}

function EditDialog({ id, levels, onClose, onSaved }: { id: number; levels: Level[]; onClose: () => void; onSaved: () => void }) {
  const [admin, setAdmin] = useState<Admin | null>(null);
  const [level, setLevel] = useState<number | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const holdsLock = useRef(false);

  useEffect(() => {
    let cancelled = false;
    api
      .get<Admin>(`/api/admin-accounts/${id}`)
      .then((loaded) => {
        if (cancelled) return;
        setAdmin(loaded);
        setLevel(loaded.adminLevel);
        holdsLock.current = !loaded.readOnly;
      })
      .catch((e: Error) => !cancelled && setError(e.message));
    const release = () => {
      if (holdsLock.current) {
        holdsLock.current = false;
        api.beacon(`/api/admin-accounts/${id}/release`);
      }
    };
    window.addEventListener('pagehide', release);
    return () => {
      cancelled = true;
      window.removeEventListener('pagehide', release);
      release();
    };
  }, [id]);

  const save = async () => {
    setSaving(true);
    setError(null);
    try {
      await api.put(`/api/admin-accounts/${id}`, { adminLevel: level });
      holdsLock.current = false; // saving releases the lock on the server
      onSaved();
      onClose();
    } catch (e) {
      setError(e instanceof ApiError && e.fieldErrors?.adminLevel ? e.fieldErrors.adminLevel : (e as Error).message);
      setSaving(false);
    }
  };

  const readOnly = admin?.readOnly ?? true;
  return (
    <Modal
      title="Edit admin account"
      onClose={onClose}
      footer={
        <>
          <Button onClick={onClose}>{readOnly ? 'Close' : 'Cancel'}</Button>
          {!readOnly && (
            <Button variant="primary" busy={saving} disabled={level === null} onClick={save}>
              Save changes
            </Button>
          )}
        </>
      }
    >
      {error && <Alert kind="error">{error}</Alert>}
      {!admin ? (
        !error && <Spinner />
      ) : (
        <>
          {admin.lock && !admin.lock.byCurrentAdmin && (
            <Alert kind="warning">
              This account is being edited by {admin.lock.lockedBy} (since {formatDateTime(admin.lock.dateLocked)}), so it is shown read-only.
            </Alert>
          )}
          {admin.deleted && <Alert kind="warning">This account has been deleted.</Alert>}
          <Field label="IDIR username">
            <input value={admin.samAccountName} readOnly />
          </Field>
          <Field label="Name">
            <input value={admin.displayName} readOnly />
          </Field>
          <Field label="Account type" required>
            <LevelSelect levels={levels} value={level} onChange={setLevel} disabled={readOnly} />
          </Field>
        </>
      )}
    </Modal>
  );
}

export function AdminAccounts() {
  const { me } = useAuth();
  const toast = useToast();
  const lookups = useLoad(() => api.get<{ adminLevels: Level[] }>('/api/lookups'), []);
  const { data, loading, error, reload } = useLoad(() => api.get<Admin[]>('/api/admin-accounts'), []);
  const [adding, setAdding] = useState(false);
  const [editing, setEditing] = useState<number | null>(null);
  const [confirm, setConfirm] = useState<{ kind: 'delete' | 'unlock'; admin: Admin } | null>(null);
  const [showDeleted, setShowDeleted] = useState(false);

  const [search, setSearch] = useState('');
  const [sort, setSort] = useState<SortColumn>('displayName');
  const [dir, setDir] = useState<'asc' | 'desc'>('asc');

  const levels = lookups.data?.adminLevels ?? [];
  const term = search.trim().toLowerCase();
  const rows = (data ?? [])
    .filter((admin) => showDeleted || !admin.deleted)
    .filter((admin) => term === '' || admin.displayName.toLowerCase().includes(term) || admin.samAccountName.toLowerCase().includes(term))
    .sort((a, b) => {
      const [x, y] = [a[sort] ?? '', b[sort] ?? ''];
      const order = typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y), undefined, { sensitivity: 'base' });
      return dir === 'asc' ? order : -order;
    });
  const onSort = (column: string) => {
    setDir(sort === column && dir === 'asc' ? 'desc' : 'asc');
    setSort(column as SortColumn);
  };
  const header = (label: string, column: SortColumn) => <SortHeader label={label} column={column} sort={sort} dir={dir} onSort={onSort} />;
  const reset = () => {
    setSearch('');
    setShowDeleted(false);
    setSort('displayName');
    setDir('asc');
  };
  const tone = (level: number) => (level === Math.max(...levels.map((l) => l.id), 0) ? 'blue' : 'neutral');

  return (
    <>
      <PageHeader
        title="Admin Accounts"
        subtitle="IDIR accounts that can sign in to this administration site"
        actions={
          <Button variant="primary" icon={<UserPlus size={16} />} onClick={() => setAdding(true)}>
            Add admin account
          </Button>
        }
      />
      <Card>
        <div className="toolbar">
          <div className="search grow">
            <Search size={16} aria-hidden />
            <input type="search" placeholder="Search by name or IDIR" aria-label="Search admin accounts" value={search} onChange={(e) => setSearch(e.target.value)} />
          </div>
          <label className="check">
            <input type="checkbox" checked={showDeleted} onChange={(e) => setShowDeleted(e.target.checked)} /> Show deleted accounts
          </label>
          <Button variant="ghost" onClick={reset}>
            Reset search
          </Button>
        </div>
        {error && <Alert kind="error">{error}</Alert>}
        {loading && !data ? (
          <Spinner />
        ) : rows.length === 0 ? (
          <EmptyState>{term ? 'No admin accounts match your search.' : 'No admin accounts.'}</EmptyState>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  {header('Name', 'displayName')}
                  {header('IDIR username', 'samAccountName')}
                  {header('Account type', 'adminLevel')}
                  {header('Last sign-in', 'dateLastLogin')}
                  {header('Created', 'dateCreated')}
                  {header('Updated', 'dateUpdated')}
                  <th>
                    <span className="sr-only">Actions</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {rows.map((admin) => {
                  const lockedByOther = admin.lock && !admin.lock.byCurrentAdmin;
                  const isSelf = admin.id === me?.user?.id;
                  return (
                    <tr key={admin.id}>
                      <td>
                        {admin.displayName} {isSelf && <Badge tone="green">You</Badge>} {admin.deleted && <Badge tone="red">Deleted</Badge>}
                        {admin.lock && (
                          <div className="lock-note">
                            <Lock size={12} aria-hidden /> {admin.lock.byCurrentAdmin ? 'Being edited by you' : `Locked by ${admin.lock.lockedBy}`}
                          </div>
                        )}
                      </td>
                      <td className="mono">{admin.samAccountName}</td>
                      <td>
                        <Badge tone={tone(admin.adminLevel)}>{admin.adminLevelLabel}</Badge>
                      </td>
                      <td>{formatDateTime(admin.dateLastLogin)}</td>
                      <td>{formatDateTime(admin.dateCreated)}</td>
                      <td>{formatDateTime(admin.dateUpdated)}</td>
                      <td className="actions">
                        {!admin.deleted &&
                          (lockedByOther ? (
                            <IconButton label={`Unlock ${admin.displayName}`} onClick={() => setConfirm({ kind: 'unlock', admin })}>
                              <Unlock size={16} />
                            </IconButton>
                          ) : (
                            <IconButton label={`Edit ${admin.displayName}`} onClick={() => setEditing(admin.id)}>
                              <Pencil size={16} />
                            </IconButton>
                          ))}
                        {!admin.deleted && !isSelf && (
                          <IconButton label={`Delete ${admin.displayName}`} className="danger" onClick={() => setConfirm({ kind: 'delete', admin })}>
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
        )}
      </Card>

      {adding && (
        <AddDialog
          levels={levels}
          onClose={() => setAdding(false)}
          onSaved={() => {
            toast('success', 'Admin account added');
            reload();
          }}
        />
      )}
      {editing !== null && (
        <EditDialog
          id={editing}
          levels={levels}
          onClose={() => {
            setEditing(null);
            reload();
          }}
          onSaved={() => toast('success', 'Admin account updated')}
        />
      )}
      {confirm && (
        <ConfirmDialog
          title={confirm.kind === 'delete' ? 'Delete admin account' : 'Unlock admin account'}
          confirmLabel={confirm.kind === 'delete' ? 'Delete account' : 'Unlock'}
          danger={confirm.kind === 'delete'}
          onClose={() => setConfirm(null)}
          onConfirm={async () => {
            if (confirm.kind === 'delete') await api.delete(`/api/admin-accounts/${confirm.admin.id}`);
            else await api.post(`/api/admin-accounts/${confirm.admin.id}/unlock`);
            toast('success', confirm.kind === 'delete' ? 'Admin account deleted' : 'Admin account unlocked');
            reload();
          }}
        >
          <p>
            {confirm.kind === 'delete'
              ? `Delete the admin account of ${confirm.admin.displayName}? They will no longer be able to sign in to this site.`
              : `Unlock the account of ${confirm.admin.displayName}? Any unsaved changes of the administrator holding the lock are lost.`}
          </p>
        </ConfirmDialog>
      )}
    </>
  );
}
