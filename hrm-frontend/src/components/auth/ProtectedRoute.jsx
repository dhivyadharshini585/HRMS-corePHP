import { Navigate, Outlet } from 'react-router-dom';
import { useAuthContext } from '../../context/AuthContext';
import { ROUTES } from '../../constants/routes';
import { getDefaultRouteForRoles } from '../../config/roleConfig';

export default function ProtectedRoute({ roles = [] }) {
  const { user, loading, hasAnyRole } = useAuthContext();

  if (loading) {
    return (
      <div style={{ display: 'flex', justifyContent: 'center', alignItems: 'center', height: '100vh', backgroundColor: 'var(--bg-main)' }}>
        <p style={{ color: 'var(--text-secondary)' }}>Loading...</p>
      </div>
    );
  }

  if (!user) {
    return <Navigate to={ROUTES.LOGIN} replace />;
  }

  if (roles.length > 0 && !hasAnyRole(roles)) {
    const fallbackRoute = getDefaultRouteForRoles(user?.roles);
    return <Navigate to={fallbackRoute} replace />;
  }

  return <Outlet />;
}
