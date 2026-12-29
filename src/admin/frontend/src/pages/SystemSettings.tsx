import { Pencil, RotateCcw, Search } from 'lucide-react';
import { useMemo, useState } from 'react';
import { api, ApiError } from '../api';
import { Alert, Badge, Button, Card, EmptyState, Field, IconButton, Modal, PageHeader, Segmented, Spinner, useToast } from '../components/ui';
import { formatDateTime } from '../format';
import { useLoad } from '../hooks';

interface Setting {
  name: string;
  value: string;
  description: string;
  fieldType: 'SingleLineText' | 'MultiLineText' | 'Number' | 'Boolean' | 'Html' | 'Unknown';
  defaultValue: string;
  dateUpdated: string | null;
  valueIsOptional: boolean;
  modifiedBy: string;
}

const GROUP_LABELS: Record<string, string> = {
  shared: 'Shared',
  jbSearch: 'Job search',
  jbAccount: 'Job seeker account',
  email: 'Email',
};

const groupOf = (name: string) => name.split('.')[0] || 'Other';
const groupLabel = (group: string) => GROUP_LABELS[group] ?? group;
const stripTags = (html: string) => html.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();

function preview(setting: Setting): string {
  if (setting.fieldType === 'Boolean') return setting.value === '1' ? 'Yes' : 'No';
  const text = setting.fieldType === 'Html' ? stripTags(setting.value) : setting.value;
  return text.length > 140 ? `${text.slice(0, 140)}…` : text;
}

/** HTML settings are rendered in a sandboxed frame, so nothing in them can run or reach this site. */
function HtmlPreview({ html }: { html: string }) {
  return <iframe className="html-preview" title="Preview" sandbox="" srcDoc={`<base target="_blank"><body style="font-family:sans-serif;font-size:14px;margin:12px">${html}</body>`} />;
}

function EditDialog({ setting, onClose, onSaved }: { setting: Setting; onClose: () => void; onSaved: (saved: Setting, cacheInvalidated: boolean) => void }) {
  const [value, setValue] = useState(setting.value);
  const [error, setError] = useState<string | undefined>();
  const [saving, setSaving] = useState(false);
  const [tab, setTab] = useState<'edit' | 'preview'>('edit');

  const save = async () => {
    setSaving(true);
    setError(undefined);
    try {
      const result = await api.put<{ setting: Setting; cacheInvalidated: boolean }>(`/api/system-settings/${encodeURIComponent(setting.name)}`, { value });
      onSaved(result.setting, result.cacheInvalidated);
      onClose();
    } catch (e) {
      setError(e instanceof ApiError ? (e.fieldErrors?.value ?? e.message) : (e as Error).message);
      setSaving(false);
    }
  };

  const label = setting.valueIsOptional ? 'Value (optional)' : 'Value';
  return (
    <Modal
      title={setting.name}
      wide
      onClose={onClose}
      footer={
        <>
          <Button variant="ghost" icon={<RotateCcw size={16} />} disabled={value === setting.defaultValue} onClick={() => setValue(setting.defaultValue)}>
            Reset to default
          </Button>
          <Button onClick={onClose}>Cancel</Button>
          <Button variant="primary" busy={saving} disabled={value === setting.value} onClick={save}>
            Save
          </Button>
        </>
      }
    >
      {setting.description && <p className="muted">{setting.description}</p>}
      {setting.fieldType === 'Html' && (
        <Segmented
          label="Editor mode"
          value={tab}
          onChange={setTab}
          options={[
            { value: 'edit', label: 'HTML' },
            { value: 'preview', label: 'Preview' },
          ]}
        />
      )}
      {setting.fieldType === 'Html' && tab === 'preview' ? (
        <HtmlPreview html={value} />
      ) : (
        <Field label={label} error={error} required={!setting.valueIsOptional}>
          {setting.fieldType === 'Boolean' ? (
            <select value={value} onChange={(e) => setValue(e.target.value)}>
              <option value="1">Yes</option>
              <option value="0">No</option>
            </select>
          ) : setting.fieldType === 'Number' ? (
            <input type="text" inputMode="decimal" value={value} onChange={(e) => setValue(e.target.value)} />
          ) : setting.fieldType === 'SingleLineText' ? (
            <input value={value} onChange={(e) => setValue(e.target.value)} />
          ) : (
            <textarea rows={setting.fieldType === 'Html' ? 14 : 6} className={setting.fieldType === 'Html' ? 'mono' : ''} value={value} onChange={(e) => setValue(e.target.value)} spellCheck={setting.fieldType !== 'Html'} />
          )}
        </Field>
      )}
      <p className="muted" style={{ fontSize: '0.82rem' }}>
        Last updated {formatDateTime(setting.dateUpdated)}
        {setting.modifiedBy && ` by ${setting.modifiedBy}`}
      </p>
    </Modal>
  );
}

export function SystemSettings() {
  const toast = useToast();
  const { data, loading, error, setData } = useLoad(() => api.get<Setting[]>('/api/system-settings'), []);
  const [search, setSearch] = useState('');
  const [group, setGroup] = useState('');
  const [editing, setEditing] = useState<Setting | null>(null);

  const groups = useMemo(() => [...new Set((data ?? []).map((s) => groupOf(s.name)))].sort(), [data]);
  const rows = useMemo(() => {
    const term = search.trim().toLowerCase();
    return (data ?? []).filter((s) => (!group || groupOf(s.name) === group) && (!term || `${s.name} ${s.description} ${s.value}`.toLowerCase().includes(term)));
  }, [data, search, group]);

  return (
    <>
      <PageHeader title="System Settings" subtitle="Text, limits and switches used by the job board. Changes apply to the public site within a few minutes." />
      <Card>
        <div className="toolbar">
          <div className="search grow">
            <Search size={16} aria-hidden />
            <input type="search" placeholder="Search settings by name, description or value" aria-label="Search settings" value={search} onChange={(e) => setSearch(e.target.value)} />
          </div>
          {groups.length > 1 && <Segmented label="Setting group" value={group} onChange={setGroup} options={[{ value: '', label: 'All' }, ...groups.map((g) => ({ value: g, label: groupLabel(g) }))]} />}
        </div>
        {error && <Alert kind="error">{error}</Alert>}
        {loading && !data ? (
          <Spinner />
        ) : rows.length === 0 ? (
          <EmptyState>No settings match your search.</EmptyState>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr>
                  <th>Setting</th>
                  <th>Value</th>
                  <th>Type</th>
                  <th>Last updated</th>
                  <th>
                    <span className="sr-only">Actions</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {rows.map((setting) => (
                  <tr key={setting.name}>
                    <td>
                      <div className="mono">{setting.name}</div>
                      {setting.description && <div className="muted">{setting.description}</div>}
                    </td>
                    <td style={{ maxWidth: '28rem', wordBreak: 'break-word' }}>
                      {preview(setting) || <span className="muted">(empty)</span>} {setting.value !== setting.defaultValue && <Badge tone="amber">Changed</Badge>}
                    </td>
                    <td>{setting.fieldType}</td>
                    <td style={{ whiteSpace: 'nowrap' }}>
                      {formatDateTime(setting.dateUpdated)}
                      {setting.modifiedBy && <div className="muted">{setting.modifiedBy}</div>}
                    </td>
                    <td className="actions">
                      <IconButton label={`Edit ${setting.name}`} onClick={() => setEditing(setting)}>
                        <Pencil size={16} />
                      </IconButton>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {editing && (
        <EditDialog
          setting={editing}
          onClose={() => setEditing(null)}
          onSaved={(saved, cacheInvalidated) => {
            setData((data ?? []).map((s) => (s.name === saved.name ? saved : s)));
            toast('success', cacheInvalidated ? 'Setting saved and the job board cache was refreshed' : 'Setting saved. The job board picks it up when its cache expires.');
          }}
        />
      )}
    </>
  );
}
