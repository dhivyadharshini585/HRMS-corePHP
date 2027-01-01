import React, { useCallback, useState } from 'react';
import WeeklyTimesheet from './WeeklyTimesheet';
import TimesheetList from './TimesheetList';
import ProjectUtilization from './ProjectUtilization';
import { useAuthContext } from '../../context/AuthContext';

export default function Timesheets() {
  const { user } = useAuthContext();
  const roles = Array.isArray(user?.roles) ? user.roles : (user?.role ? [user.role] : []);
  const showPersonalSwitch = !roles.includes('Super Admin')
    && (roles.includes('HR Admin') || roles.includes('HR Executive') || roles.includes('Manager'));

  const [viewScope, setViewScope] = useState('team');
  const [refreshKey, setRefreshKey] = useState(0);

  const handleTimesheetSubmitted = useCallback(() => {
    setRefreshKey((prev) => prev + 1);
  }, []);

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 'var(--space-6)' }}>
      <WeeklyTimesheet onSubmitted={handleTimesheetSubmitted} />

      {showPersonalSwitch && (
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: '0.75rem' }}>
          <div style={{ fontSize: '0.875rem', fontWeight: 500, color: 'var(--text-secondary)' }}>
            Viewing: <strong style={{ color: 'var(--text-primary)' }}>{viewScope === 'mine' ? 'My Timesheets' : 'Team Timesheets'}</strong>
          </div>
          <div style={{ display: 'inline-flex', border: '1px solid var(--border-color)', borderRadius: 'var(--radius-md)', overflow: 'hidden' }}>
            <button
              type="button"
              onClick={() => setViewScope('team')}
              className={viewScope === 'team' ? 'btn-primary' : 'btn-secondary'}
              style={{ borderRadius: 0, border: 'none', padding: '0.45rem 0.9rem', fontSize: '0.85rem' }}
            >
              Team Timesheets
            </button>
            <button
              type="button"
              onClick={() => setViewScope('mine')}
              className={viewScope === 'mine' ? 'btn-primary' : 'btn-secondary'}
              style={{ borderRadius: 0, border: 'none', padding: '0.45rem 0.9rem', fontSize: '0.85rem' }}
            >
              My Timesheets
            </button>
          </div>
        </div>
      )}

      <TimesheetList
        refreshKey={refreshKey}
        viewScope={viewScope}
        showPersonalSwitch={showPersonalSwitch}
      />
      <ProjectUtilization
        refreshKey={refreshKey}
        viewScope={viewScope}
        showPersonalSwitch={showPersonalSwitch}
      />
    </div>
  );
}
