import { Navigate, Outlet } from 'react-router-dom';
import { useAuthContext } from '../../context/AuthContext';
import { getDefaultRouteForRoles } from '../../config/roleConfig';

export default function GuestRoute() {
  const { user, loading } = useAuthContext();

  if (loading) {
    return (
      <div style={{ display: 'flex', justifyContent: 'center', alignItems: 'center', height: '100vh', backgroundColor: 'var(--bg-main)' }}>
        <p style={{ color: 'var(--text-secondary)' }}>Loading...</p>
      </div>
    );
  }

  if (user) {
    return <Navigate to={getDefaultRouteForRoles(user?.roles)} replace />;
  }

  return <Outlet />;
}
