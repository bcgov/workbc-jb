import { createContext, ReactNode, useCallback, useContext, useEffect, useState } from 'react';
import { api, setCsrfToken } from './api';

export type Role = 'Reporting' | 'Admin' | 'SuperAdmin';
const RANK: Record<Role, number> = { Reporting: 1, Admin: 2, SuperAdmin: 3 };

export interface User {
  id: number;
  role: Role;
  givenName: string;
  username: string;
  isDevBypass: boolean;
}

interface Me {
  user: User | null;
  notAuthorized: boolean;
  csrfToken: string;
  roleLabels: Record<Role, string>;
  jbSearchUrl: string;
  environment: string;
}

interface AuthState {
  loading: boolean;
  error: string | null;
  me: Me | null;
  can: (role: Role) => boolean;
  logout: () => Promise<void>;
}

const AuthContext = createContext<AuthState>({ loading: true, error: null, me: null, can: () => false, logout: async () => undefined });

export function AuthProvider({ children }: { children: ReactNode }) {
  const [me, setMe] = useState<Me | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    api
      .get<Me>('/api/me')
      .then((data) => {
        setCsrfToken(data.csrfToken);
        setMe(data);
      })
      .catch((e: Error) => setError(e.message))
      .finally(() => setLoading(false));
  }, []);

  const can = useCallback((role: Role) => !!me?.user && RANK[me.user.role] >= RANK[role], [me]);
  const logout = useCallback(async () => {
    const { url } = await api.post<{ url: string }>('/api/logout');
    window.location.assign(url);
  }, []);

  return <AuthContext.Provider value={{ loading, error, me, can, logout }}>{children}</AuthContext.Provider>;
}

export const useAuth = () => useContext(AuthContext);
