import { ArrowLeft, History, Lock, Save } from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { api, ApiError } from '../api';
import { Alert, Badge, Button, Card, Field, PageHeader, Spinner, statusTone, useToast } from '../components/ui';
import { formatDateTime } from '../format';
import { useLoad } from '../hooks';
import type { LockInfo } from './JobSeekers';

const CANADA = 37;
const BC = 2;

interface Option {
  id: number;
  name: string;
}
interface City {
  id: number;
  city: string;
  isDuplicate: boolean;
}
interface Lookups {
  countries: Option[];
  securityQuestions: Option[];
}

const FLAGS = [
  ['isApprentice', 'Apprentice'],
  ['isIndigenousPerson', 'Indigenous person'],
  ['isMatureWorker', 'Mature worker'],
  ['isNewImmigrant', 'Newcomer to B.C.'],
  ['isPersonWithDisability', 'Person with a disability'],
  ['isStudent', 'Student'],
  ['isVeteran', 'Veteran of the Canadian Armed Forces'],
  ['isVisibleMinority', 'Visible minority'],
  ['isYouth', 'Youth'],
] as const;

type FlagKey = (typeof FLAGS)[number][0];

interface FormState {
  firstName: string;
  lastName: string;
  email: string;
  password: string;
  countryId: number | null;
  provinceId: number | null;
  locationId: number | null;
  city: string;
  regionId: number | null;
  securityQuestionId: number | null;
  securityAnswer: string;
  flags: Record<FlagKey, boolean>;
}

interface Profile extends FormState {
  id: string;
  isDuplicateLocation: boolean;
  accountStatus: string;
  accountStatusLabel: string;
  emailConfirmed: boolean;
  dateRegistered: string | null;
  lastModified: string | null;
  lastLogon: string | null;
  readOnly: boolean;
  lock: LockInfo | null;
}

const emptyFlags = () => Object.fromEntries(FLAGS.map(([key]) => [key, false])) as Record<FlagKey, boolean>;

const blank = (): FormState => ({
  firstName: '',
  lastName: '',
  email: '',
  password: '',
  countryId: CANADA,
  provinceId: BC,
  locationId: null,
  city: '',
  regionId: null,
  securityQuestionId: null,
  securityAnswer: '',
  flags: emptyFlags(),
});

const toId = (value: string) => (value === '' ? null : Number(value));

export function JobSeekerForm() {
  const { id } = useParams();
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const toast = useToast();
  const isNew = !id;
  const viewOnly = params.get('mode') === 'view';

  const lookups = useLoad(() => api.get<Lookups>('/api/lookups'), []);
  const cities = useLoad(() => api.get<City[]>('/api/lookups/cities'), []);
  const [profile, setProfile] = useState<Profile | null>(null);
  const [form, setForm] = useState<FormState>(blank);
  const [provinces, setProvinces] = useState<Option[]>([]);
  const [regions, setRegions] = useState<Option[]>([]);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const holdsLock = useRef(false);

  useEffect(() => {
    if (isNew) return;
    let cancelled = false;
    api
      .get<Profile>(`/api/job-seekers/${id}`, viewOnly ? { mode: 'view' } : {})
      .then((loaded) => {
        if (cancelled) return;
        setProfile(loaded);
        setForm({ ...blank(), ...loaded, password: '', flags: { ...emptyFlags(), ...loaded.flags } });
        holdsLock.current = !viewOnly && !loaded.readOnly;
      })
      .catch((e: Error) => !cancelled && setLoadError(e.message));
    return () => {
      cancelled = true;
    };
  }, [id, isNew, viewOnly]);

  // Give the record back when the admin leaves the edit screen (navigation or closing the tab).
  useEffect(() => {
    if (isNew || viewOnly) return;
    const release = () => {
      if (holdsLock.current) {
        holdsLock.current = false;
        api.beacon(`/api/job-seekers/${id}/release`);
      }
    };
    window.addEventListener('pagehide', release);
    return () => {
      window.removeEventListener('pagehide', release);
      release();
    };
  }, [id, isNew, viewOnly]);

  useEffect(() => {
    if (form.countryId !== CANADA) {
      setProvinces([]);
      return;
    }
    let cancelled = false;
    api
      .get<Option[]>('/api/lookups/provinces', { countryId: CANADA })
      .then((list) => !cancelled && setProvinces(list))
      .catch(() => undefined);
    return () => {
      cancelled = true;
    };
  }, [form.countryId]);

  const selectedCity = cities.data?.find((c) => c.id === form.locationId) ?? null;
  const needsRegion = form.provinceId === BC && (selectedCity?.isDuplicate ?? profile?.isDuplicateLocation ?? false);

  useEffect(() => {
    if (!needsRegion || form.locationId === null) {
      setRegions([]);
      return;
    }
    let cancelled = false;
    api
      .get<Option[]>(`/api/lookups/locations/${form.locationId}/regions`)
      .then((list) => !cancelled && setRegions(list))
      .catch(() => undefined);
    return () => {
      cancelled = true;
    };
  }, [needsRegion, form.locationId]);

  const readOnly = !isNew && (viewOnly || (profile?.readOnly ?? true));
  const set = <K extends keyof FormState>(key: K, value: FormState[K]) => setForm((current) => ({ ...current, [key]: value }));

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setSaving(true);
    setErrors({});
    setFormError(null);
    const body = { ...form, regionId: needsRegion ? form.regionId : null };
    try {
      if (isNew) {
        await api.post('/api/job-seekers', body);
        toast('success', 'Job seeker account created');
      } else {
        await api.put(`/api/job-seekers/${id}`, body);
        holdsLock.current = false; // saving releases the lock on the server
        toast('success', 'Job seeker updated');
      }
      navigate('/job-seekers');
    } catch (e) {
      if (e instanceof ApiError && e.fieldErrors) setErrors(e.fieldErrors);
      setFormError(e instanceof ApiError && e.fieldErrors ? 'Please correct the highlighted fields.' : (e as Error).message);
    } finally {
      setSaving(false);
    }
  };

  if (loadError) return <Alert kind="error">{loadError}</Alert>;
  if ((!isNew && !profile) || !lookups.data || !cities.data) return <Spinner />;

  const lockedByOther = profile?.lock && !profile.lock.byCurrentAdmin;
  const title = isNew ? 'Add job seeker' : readOnly ? 'Job seeker' : 'Edit job seeker';

  return (
    <>
      <PageHeader
        title={title}
        subtitle={
          <Link to="/job-seekers">
            <ArrowLeft size={14} aria-hidden /> Back to job seekers
          </Link>
        }
        actions={
          !isNew && (
            <Button icon={<History size={16} />} onClick={() => navigate(`/job-seekers/${id}/activity`)}>
              History &amp; comments
            </Button>
          )
        }
      />

      {lockedByOther && profile?.lock && (
        <Alert kind="warning">
          <Lock size={14} aria-hidden /> This record is being edited by {profile.lock.lockedBy} (since {formatDateTime(profile.lock.dateLocked)}), so it is shown read-only.
        </Alert>
      )}
      {profile?.accountStatus === 'Deleted' && <Alert kind="warning">This account has been deleted and can no longer be edited.</Alert>}
      {formError && <Alert kind="error">{formError}</Alert>}

      <form onSubmit={submit} noValidate>
        {profile && (
          <Card title="Account">
            <div className="report-meta">
              <span>
                Status: <Badge tone={statusTone(profile.accountStatus)}>{profile.accountStatusLabel || profile.accountStatus}</Badge>
              </span>
              <span>Email confirmed: {profile.emailConfirmed ? 'Yes' : 'No'}</span>
              <span>Registered: {formatDateTime(profile.dateRegistered)}</span>
              <span>Last updated: {formatDateTime(profile.lastModified)}</span>
              <span>Last sign-in: {formatDateTime(profile.lastLogon)}</span>
            </div>
          </Card>
        )}

        <Card title="Personal information">
          <fieldset disabled={readOnly} style={{ border: 0, padding: 0, margin: 0 }}>
            <div className="form-grid">
              <Field label="First name" required error={errors.firstName}>
                <input value={form.firstName} maxLength={50} onChange={(e) => set('firstName', e.target.value)} autoComplete="off" />
              </Field>
              <Field label="Last name" required error={errors.lastName}>
                <input value={form.lastName} maxLength={50} onChange={(e) => set('lastName', e.target.value)} autoComplete="off" />
              </Field>
              <Field label="Email" required error={errors.email} hint="The email address is also the job seeker's sign-in name.">
                <input type="email" value={form.email} maxLength={256} onChange={(e) => set('email', e.target.value)} autoComplete="off" />
              </Field>
              {isNew && (
                <Field label="Password" required error={errors.password} hint="At least 6 characters.">
                  <input type="password" value={form.password} onChange={(e) => set('password', e.target.value)} autoComplete="new-password" />
                </Field>
              )}
            </div>
          </fieldset>
        </Card>

        <Card title="Location">
          <fieldset disabled={readOnly} style={{ border: 0, padding: 0, margin: 0 }}>
            <div className="form-grid">
              <Field label="Country">
                <select
                  value={form.countryId ?? ''}
                  onChange={(e) => {
                    const countryId = toId(e.target.value);
                    setForm((c) => ({ ...c, countryId, provinceId: countryId === CANADA ? BC : null, locationId: null, regionId: null }));
                  }}
                >
                  <option value="">Select a country</option>
                  {lookups.data.countries.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </Field>
              {form.countryId === CANADA && (
                <Field label="Province">
                  <select value={form.provinceId ?? ''} onChange={(e) => setForm((c) => ({ ...c, provinceId: toId(e.target.value), locationId: null, regionId: null }))}>
                    <option value="">Select a province</option>
                    {provinces.map((p) => (
                      <option key={p.id} value={p.id}>
                        {p.name}
                      </option>
                    ))}
                  </select>
                </Field>
              )}
              {form.countryId === CANADA && form.provinceId === BC && (
                <Field label="City" required error={errors.locationId}>
                  <select value={form.locationId ?? ''} onChange={(e) => setForm((c) => ({ ...c, locationId: toId(e.target.value), regionId: null }))}>
                    <option value="">Select a city</option>
                    {cities.data.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.city}
                      </option>
                    ))}
                  </select>
                </Field>
              )}
              {form.countryId === CANADA && needsRegion && (
                <Field label="Region" required error={errors.regionId} hint="More than one B.C. community has this name.">
                  <select value={form.regionId ?? ''} onChange={(e) => set('regionId', toId(e.target.value))}>
                    <option value="">Select a region</option>
                    {regions.map((r) => (
                      <option key={r.id} value={r.id}>
                        {r.name}
                      </option>
                    ))}
                  </select>
                </Field>
              )}
            </div>
          </fieldset>
        </Card>

        <Card title="Security question">
          <fieldset disabled={readOnly} style={{ border: 0, padding: 0, margin: 0 }}>
            <div className="form-grid">
              <Field label="Question">
                <select value={form.securityQuestionId ?? ''} onChange={(e) => set('securityQuestionId', toId(e.target.value))}>
                  <option value="">Select a question</option>
                  {lookups.data.securityQuestions.map((q) => (
                    <option key={q.id} value={q.id}>
                      {q.name}
                    </option>
                  ))}
                </select>
              </Field>
              <Field label="Answer" error={errors.securityAnswer}>
                <input value={form.securityAnswer} maxLength={50} onChange={(e) => set('securityAnswer', e.target.value)} autoComplete="off" />
              </Field>
            </div>
          </fieldset>
        </Card>

        <Card title="Employment groups">
          <fieldset disabled={readOnly} style={{ border: 0, padding: 0, margin: 0 }}>
            <legend className="sr-only">Employment groups the job seeker identifies with</legend>
            <div className="checks">
              {FLAGS.map(([key, label]) => (
                <label className="check" key={key}>
                  <input type="checkbox" checked={form.flags[key]} onChange={(e) => set('flags', { ...form.flags, [key]: e.target.checked })} />
                  {label}
                </label>
              ))}
            </div>
          </fieldset>
        </Card>

        <div className="form-actions">
          <Button type="button" onClick={() => navigate('/job-seekers')}>
            {readOnly ? 'Back' : 'Cancel'}
          </Button>
          {!readOnly && (
            <Button type="submit" variant="primary" busy={saving} icon={<Save size={16} />}>
              {isNew ? 'Create account' : 'Save changes'}
            </Button>
          )}
        </div>
      </form>
    </>
  );
}
