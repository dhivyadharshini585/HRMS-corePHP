import { useNavigate } from 'react-router-dom';
import { IconMenu } from '../common/Icons';
import NotificationDropdown from '../notifications/NotificationDropdown';
import GlobalSearch from './GlobalSearch';
import { useAuthContext } from '../../context/AuthContext';
import { ROUTES } from '../../constants/routes';

export default function Header({ toggleMobileMenu }) {
  const navigate = useNavigate();
  const { user, logout, getPrimaryRole } = useAuthContext();

  return (
    <header className="app-header">
      <div className="header-left">
        <button className="icon-btn mobile-menu-btn" onClick={toggleMobileMenu} aria-label="Open navigation menu">
          <IconMenu />
        </button>
        <div className="header-brand-box">
          <img
            src="/assets/company-logo.jpg"
            alt="PEARLO - Your People, All in one Place"
            className="header-brand-img"
          />
        </div>
        <div className="header-divider" aria-hidden="true" />
        <div className="header-title">HRMS PORTAL</div>
        <GlobalSearch />
      </div>

      <div className="header-right">
        <NotificationDropdown />
        <div className="user-profile">
          <div className="avatar" aria-hidden="true">{user?.name?.charAt(0)?.toUpperCase() || 'U'}</div>
          <div className="user-info">
            <span className="user-name">{user?.name || 'User'}</span>
            <span className="user-role">{getPrimaryRole()}</span>
          </div>
          <button
            type="button"
            className="header-logout"
            onClick={() => navigate(ROUTES.CHANGE_PASSWORD)}
            style={{ backgroundColor: '#E6F6F5', color: '#12345A', border: '1px solid #0FA6A6' }}
          >
            Change Password
          </button>
          <button className="header-logout" onClick={logout}>Logout</button>
        </div>
      </div>
    </header>
  );
}
