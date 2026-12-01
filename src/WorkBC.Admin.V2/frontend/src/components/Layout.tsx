import bcLogo from '../assets/bc-logo.svg';
import { BarChart3, Briefcase, LayoutDashboard, LogOut, Menu, Moon, Settings, ShieldCheck, Sun, Users } from 'lucide-react';
import { useEffect, useState } from 'react';
import { NavLink, Outlet, useLocation } from 'react-router-dom';
import { Role, useAuth } from '../auth';
import { useTheme } from '../theme';
import { Button, IconButton } from './ui';

const NAV: { to: string; label: string; icon: typeof Users; role: Role; section?: string; end?: boolean }[] = [
  { to: '/', label: 'Dashboard', icon: LayoutDashboard, role: 'Reporting', end: true },
  { to: '/job-seekers', label: 'Job Seekers', icon: Users, role: 'Admin', section: 'Manage' },
  { to: '/jobs', label: 'Job Postings', icon: Briefcase, role: 'Admin' },
  { to: '/reports', label: 'Reports', icon: BarChart3, role: 'Reporting', section: 'Insights' },
  { to: '/admin-accounts', label: 'Admin Accounts', icon: ShieldCheck, role: 'SuperAdmin', section: 'Administration' },
  { to: '/system-settings', label: 'System Settings', icon: Settings, role: 'SuperAdmin' },
];

export function Layout() {
  const { me, can, logout } = useAuth();
  const [open, setOpen] = useState(false);
  const [theme, toggleTheme] = useTheme();
  const location = useLocation();
  useEffect(() => setOpen(false), [location.pathname]);
  const user = me!.user!;
  const production = me!.environment.toLowerCase() === 'production';

  return (
    <div className="shell">
      <aside className={`sidebar no-print ${open ? 'open' : ''}`}>
        <div className="brand">
          <img src={bcLogo} alt="Government of British Columbia" />
          <strong>WorkBC Job Board</strong>
          <span>Administration</span>
        </div>
        <nav className="nav" aria-label="Main">
          {NAV.filter((item) => can(item.role)).map((item) => (
            <div key={item.to} style={{ display: 'contents' }}>
              {item.section && <div className="nav-section">{item.section}</div>}
              <NavLink to={item.to} end={item.end}>
                <item.icon size={18} aria-hidden />
                {item.label}
              </NavLink>
            </div>
          ))}
        </nav>
        <div className="sidebar-foot">
          <div className="who-row">
            <div>
              <div className="who">{user.givenName || user.username}</div>
              <div className="role">
                {me!.roleLabels[user.role]}
                {user.isDevBypass && ' · development bypass'}
              </div>
            </div>
            <IconButton label={theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'} onClick={toggleTheme}>
              {theme === 'dark' ? <Sun size={16} /> : <Moon size={16} />}
            </IconButton>
          </div>
          <Button size="sm" icon={<LogOut size={15} />} onClick={logout}>
            Sign out
          </Button>
        </div>
      </aside>
      <div className="main">
        <div className="topbar no-print">
          <IconButton label="Open menu" onClick={() => setOpen(!open)}>
            <Menu size={20} />
          </IconButton>
          <img src={bcLogo} alt="Government of British Columbia" />
          <strong>WorkBC Job Board Administration</strong>
        </div>
        {!production && <div className="env-banner">{me!.environment} environment</div>}
        <main className="content" onClick={() => open && setOpen(false)}>
          <Outlet />
        </main>
      </div>
    </div>
  );
}
