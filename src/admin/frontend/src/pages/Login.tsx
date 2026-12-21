import { LogIn, ShieldAlert } from 'lucide-react';
import { useEffect } from 'react';
import { Navigate, useSearchParams } from 'react-router-dom';
import { useAuth } from '../auth';
import { Alert, Button, Spinner } from '../components/ui';

/** Only same-site paths are accepted as a return target. */
// Same rule as AuthService::safeReturnPath on the server: a same-site relative path made of plain URL
// characters only, so a backslash or control character cannot turn it into an off-site destination.
const SAFE_PATH = /^\/(?!\/)[A-Za-z0-9/_\-?=&%.]*$/;
const safePath = (path: string | null) => (path && SAFE_PATH.test(path) && !path.startsWith('/login') ? path : '/');

export function Login() {
  const { loading, me } = useAuth();
  const [params] = useSearchParams();
  const returnTo = safePath(params.get('returnTo'));
  const error = params.get('error');
  useEffect(() => {
    document.title = 'Sign in – WorkBC Job Board Administration';
  }, []);

  if (loading) return <Spinner />;
  if (me?.user) return <Navigate to={returnTo} replace />;

  return (
    <div className="login">
      <div className="login-card">
        <h1>WorkBC Job Board</h1>
        <p className="muted">Administration</p>
        {error && <Alert kind="error">{error}</Alert>}
        <Button variant="primary" icon={<LogIn size={18} />} onClick={() => window.location.assign(`/account/login?returnTo=${encodeURIComponent(returnTo)}`)}>
          Sign in with IDIR
        </Button>
        <p className="muted" style={{ marginTop: '1rem', fontSize: '0.82rem' }}>
          Access is limited to authorized Government of British Columbia staff.
        </p>
      </div>
    </div>
  );
}

export function NotAuthorized() {
  const { logout } = useAuth();
  return (
    <div className="login">
      <div className="login-card">
        <ShieldAlert size={40} color="#c8102e" aria-hidden />
        <h1>Not authorized</h1>
        <p className="muted">Your IDIR is not set up as a Job Board administrator. Ask a super administrator to add your account.</p>
        <Button variant="primary" onClick={logout}>
          Sign out
        </Button>
      </div>
    </div>
  );
}
