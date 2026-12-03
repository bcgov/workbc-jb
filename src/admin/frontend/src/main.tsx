import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, Navigate, Route, Routes, useLocation, useSearchParams } from 'react-router-dom';
import { AuthProvider, Role, useAuth } from './auth';
import { Layout } from './components/Layout';
import { Alert, Spinner, ToastProvider } from './components/ui';
import { AdminAccounts } from './pages/AdminAccounts';
import { Dashboard } from './pages/Dashboard';
import { JobSeekerActivity } from './pages/JobSeekerActivity';
import { JobSeekerForm } from './pages/JobSeekerForm';
import { JobSeekers } from './pages/JobSeekers';
import { Jobs } from './pages/Jobs';
import { Login, NotAuthorized } from './pages/Login';
import { ReportPage } from './pages/ReportPage';
import { ReportsHome } from './pages/ReportsHome';
import { SystemSettings } from './pages/SystemSettings';
import { initTheme } from './theme';
import './styles.css';

initTheme();

function Protected() {
  const { loading, error, me } = useAuth();
  const location = useLocation();
  if (loading) return <Spinner />;
  if (error) return <Alert kind="error">The administration service could not be reached: {error}</Alert>;
  if (me?.notAuthorized) return <Navigate to="/not-authorized" replace />;
  if (!me?.user) return <Navigate to={`/login?returnTo=${encodeURIComponent(location.pathname + location.search)}`} replace />;
  return <Layout />;
}

function Requires({ role, children }: { role: Role; children: JSX.Element }) {
  const { can } = useAuth();
  return can(role) ? children : <Alert kind="warning">You do not have access to this area.</Alert>;
}

/** Where the job board sends an admin back to after "log in as job seeker" (old EditUser?userid= link). */
function ImpersonationReturn() {
  const [params] = useSearchParams();
  const id = params.get('userid');
  return <Navigate to={id ? `/job-seekers/${encodeURIComponent(id)}` : '/job-seekers'} replace />;
}

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <BrowserRouter>
      <AuthProvider>
        <ToastProvider>
          <Routes>
            <Route path="/login" element={<Login />} />
            <Route path="/not-authorized" element={<NotAuthorized />} />
            <Route element={<Protected />}>
              <Route index element={<Dashboard />} />
              <Route path="job-seekers" element={<Requires role="Admin"><JobSeekers /></Requires>} />
              <Route path="job-seekers/new" element={<Requires role="Admin"><JobSeekerForm /></Requires>} />
              <Route path="job-seekers/edit" element={<ImpersonationReturn />} />
              <Route path="job-seekers/:id" element={<Requires role="Admin"><JobSeekerForm /></Requires>} />
              <Route path="job-seekers/:id/activity" element={<Requires role="Admin"><JobSeekerActivity /></Requires>} />
              <Route path="jobs" element={<Requires role="Admin"><Jobs /></Requires>} />
              <Route path="reports" element={<ReportsHome />} />
              <Route path="reports/:slug" element={<ReportPage />} />
              <Route path="admin-accounts" element={<Requires role="SuperAdmin"><AdminAccounts /></Requires>} />
              <Route path="system-settings" element={<Requires role="SuperAdmin"><SystemSettings /></Requires>} />
              <Route path="*" element={<Alert kind="warning">Page not found.</Alert>} />
            </Route>
          </Routes>
        </ToastProvider>
      </AuthProvider>
    </BrowserRouter>
  </StrictMode>,
);
