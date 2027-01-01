import React, { useCallback, useEffect, useState } from 'react';
import { timesheetService } from '../../services/timesheetService';

const formatDate = (dateStr) => {
  if (!dateStr) return '—';
  const parsed = new Date(`${dateStr}T00:00:00`);
  if (Number.isNaN(parsed.getTime())) return dateStr;
  return parsed.toLocaleDateString('en-IN', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  });
};

const formatHours = (val) => {
  const num = Number(val);
  if (!Number.isFinite(num)) return '0h';
  return `${Number.isInteger(num) ? num : num.toFixed(2).replace(/0$/, '')}h`;
};

const getStatusBadgeStyle = (status) => {
  switch (status) {
    case 'Approved':
      return { backgroundColor: '#dcfce7', color: '#166534' };
    case 'Submitted':
      return { backgroundColor: '#e0f2fe', color: '#075985' };
    case 'Rejected':
      return { backgroundColor: '#fee2e2', color: '#991b1b' };
    case 'Draft':
    default:
      return { backgroundColor: '#f1f5f9', color: '#475569' };
  }
};

export default function TimesheetList({ refreshKey = 0, viewScope = 'team', showPersonalSwitch = false }) {
  const [records, setRecords] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const fetchRecords = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const params = showPersonalSwitch && viewScope === 'mine' ? { scope: 'mine' } : {};
      const data = await timesheetService.getTimesheets(params);
      setRecords(Array.isArray(data) ? data : []);
    } catch (err) {
      setError(err.response?.data?.message || 'Failed to load timesheet records.');
    } finally {
      setLoading(false);
    }
  }, [showPersonalSwitch, viewScope]);

  useEffect(() => {
    fetchRecords();
  }, [fetchRecords, refreshKey]);

  const hasEmployeeColumn = records.some((r) => Boolean(r?.employee));

  return (
    <div className="detail-card">
      <div className="detail-card-header" style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '1rem', flexWrap: 'wrap' }}>
        <div>
          <h2 style={{ fontSize: '1.125rem', fontWeight: '600', color: 'var(--text-primary)' }}>
            Timesheet Records
          </h2>
          <p style={{ fontSize: '0.875rem', color: 'var(--text-secondary)' }}>
            Submitted and saved timesheet entries within your authorized scope.
          </p>
        </div>
        <button
          type="button"
          onClick={fetchRecords}
          className="btn-secondary"
          disabled={loading}
        >
          {loading ? 'Refreshing...' : 'Refresh'}
        </button>
      </div>

      {loading ? (
        <div className="table-container" style={{ padding: 'var(--space-6)' }}>
          <div className="state-container">
            <p>Loading timesheet records...</p>
          </div>
        </div>
      ) : error ? (
        <div className="table-container" style={{ padding: 'var(--space-6)' }}>
          <div className="state-container" style={{ display: 'flex', flexDirection: 'column', alignItems: 'center', gap: '0.75rem' }}>
            <p style={{ color: '#b91c1c', fontWeight: 500 }}>{error}</p>
            <button type="button" onClick={fetchRecords} className="btn-secondary">
              Retry
            </button>
          </div>
        </div>
      ) : records.length === 0 ? (
        <div className="table-container" style={{ padding: 'var(--space-6)' }}>
          <div className="state-container">
            <p style={{ fontWeight: 500 }}>No timesheet records found.</p>
            <p style={{ fontSize: '0.85rem', color: 'var(--text-secondary)', marginTop: '0.25rem' }}>
              Submitted weekly timesheet entries will appear here.
            </p>
          </div>
        </div>
      ) : (
        <div className="table-container" style={{ overflowX: 'auto' }}>
          <table className="data-table" style={{ width: '100%', borderCollapse: 'collapse', textAlign: 'left' }}>
            <thead>
              <tr>
                <th>Date</th>
                {hasEmployeeColumn && <th>Employee</th>}
                <th>Project</th>
                <th>Task / Description</th>
                <th>Hours</th>
                <th>Billable / Non-Billable</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              {records.map((row) => {
                const empName = row.employee
                  ? `${row.employee.first_name || ''} ${row.employee.last_name || ''}`.trim()
                  : '';
                return (
                  <tr key={row.id}>
                    <td style={{ whiteSpace: 'nowrap' }}>{formatDate(row.date)}</td>
                    {hasEmployeeColumn && (
                      <td>
                        <div style={{ fontWeight: 500 }}>{empName || '—'}</div>
                        {row.employee?.employee_code && (
                          <div style={{ fontSize: '0.75rem', color: 'var(--text-secondary)' }}>
                            {row.employee.employee_code}
                          </div>
                        )}
                      </td>
                    )}
                    <td style={{ fontWeight: 500 }}>{row.project?.name || '—'}</td>
                    <td style={{ color: 'var(--text-secondary)' }}>{row.client || '—'}</td>
                    <td style={{ fontWeight: 600, whiteSpace: 'nowrap' }}>{formatHours(row.hours)}</td>
                    <td style={{ whiteSpace: 'nowrap', fontSize: '0.85rem', color: 'var(--text-secondary)' }}>
                      {formatHours(row.billable_hours)} / {formatHours(row.non_billable_hours)}
                    </td>
                    <td>
                      <span
                        className="badge"
                        style={{
                          ...getStatusBadgeStyle(row.status),
                          padding: '0.2rem 0.6rem',
                          borderRadius: '9999px',
                          fontSize: '0.75rem',
                          fontWeight: 600,
                        }}
                      >
                        {row.status || 'Draft'}
                      </span>
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
