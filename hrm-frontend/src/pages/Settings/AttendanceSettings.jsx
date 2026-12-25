import { useState, useEffect, useCallback } from 'react';
import api from '../../services/api';
import { getEmployees } from '../../services/employeeService';
import { useAuthContext } from '../../context/AuthContext';
import AlertBanner from '../../components/common/AlertBanner';

const WEEKDAYS = [
  { value: 0, label: 'Sun', full: 'Sunday' },
  { value: 1, label: 'Mon', full: 'Monday' },
  { value: 2, label: 'Tue', full: 'Tuesday' },
  { value: 3, label: 'Wed', full: 'Wednesday' },
  { value: 4, label: 'Thu', full: 'Thursday' },
  { value: 5, label: 'Fri', full: 'Friday' },
  { value: 6, label: 'Sat', full: 'Saturday' },
];

function formatDays(days) {
  if (!Array.isArray(days)) return 'Not configured';
  if (days.length === 0) return 'None (7-day working)';
  return days
    .map((d) => WEEKDAYS.find((w) => w.value === Number(d))?.label)
    .filter(Boolean)
    .join(', ');
}

function formatCutoff(timeStr) {
  if (!timeStr) return 'Not configured';
  return String(timeStr).slice(0, 5);
}

export default function AttendanceSettings() {
  const { hasAnyRole } = useAuthContext();
  const isAuthorized = hasAnyRole(['Super Admin', 'HR Admin']);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [successMessage, setSuccessMessage] = useState('');

  // Company default state
  const [companyWeeklyOffs, setCompanyWeeklyOffs] = useState([]);
  const [companyConfigured, setCompanyConfigured] = useState(false);
  const [companyCutoffTime, setCompanyCutoffTime] = useState('');
  const [savingCompany, setSavingCompany] = useState(false);

  // Shifts & exceptions state
  const [shifts, setShifts] = useState([]);
  const [exceptions, setExceptions] = useState([]);
  const [employees, setEmployees] = useState([]);

  // Shift override editing state
  const [editingShift, setEditingShift] = useState(null);
  const [shiftInheritWeeklyOff, setShiftInheritWeeklyOff] = useState(true);
  const [shiftWeeklyOffs, setShiftWeeklyOffs] = useState([]);
  const [shiftInheritCutoff, setShiftInheritCutoff] = useState(true);
  const [shiftCutoffTime, setShiftCutoffTime] = useState('');
  const [savingShift, setSavingShift] = useState(false);

  // Employee exception form state
  const [excEmployeeId, setExcEmployeeId] = useState('');
  const [excWeeklyOffs, setExcWeeklyOffs] = useState([]);
  const [excReason, setExcReason] = useState('');
  const [savingException, setSavingException] = useState(false);

  const loadSettings = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const [settingsRes, empRes] = await Promise.all([
        api.get('/attendance-settings'),
        getEmployees({ per_page: 200 }),
      ]);
      const data = settingsRes.data || {};
      const comp = data.company_settings || {};
      setCompanyConfigured(Boolean(comp.configured));
      setCompanyWeeklyOffs(Array.isArray(comp.weekly_off_days) ? comp.weekly_off_days : []);
      setCompanyCutoffTime(comp.absent_cutoff_time ? String(comp.absent_cutoff_time).slice(0, 5) : '');
      setShifts(Array.isArray(data.shifts) ? data.shifts : []);
      setExceptions(Array.isArray(data.employee_exceptions) ? data.employee_exceptions : []);

      const empList = empRes?.data || empRes || [];
      setEmployees(Array.isArray(empList) ? empList : []);
    } catch (err) {
      setError(err.response?.data?.message || 'Failed to load attendance schedule settings.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    if (isAuthorized) {
      loadSettings();
    } else {
      setLoading(false);
    }
  }, [isAuthorized, loadSettings]);

  const toggleDayInList = (dayValue, list, setter) => {
    if (list.includes(dayValue)) {
      setter(list.filter((d) => d !== dayValue));
    } else {
      setter([...list, dayValue].sort((a, b) => a - b));
    }
  };

  const handleSaveCompanySettings = async (e) => {
    e.preventDefault();
    setSavingCompany(true);
    setError('');
    setSuccessMessage('');
    try {
      await api.put('/attendance-settings', {
        weekly_off_days: companyWeeklyOffs,
        absent_cutoff_time: companyCutoffTime ? companyCutoffTime : null,
      });
      setSuccessMessage('Company weekly-off and absent cutoff settings saved.');
      await loadSettings();
    } catch (err) {
      setError(err.response?.data?.message || 'Failed to save company settings.');
    } finally {
      setSavingCompany(false);
    }
  };

  const openShiftOverride = (shift) => {
    setEditingShift(shift);
    const inheritsOff = shift.weekly_off_inherited !== false;
    setShiftInheritWeeklyOff(inheritsOff);
    setShiftWeeklyOffs(
      inheritsOff
        ? [...companyWeeklyOffs]
        : (Array.isArray(shift.weekly_off_days) ? [...shift.weekly_off_days] : [])
    );
    const inheritsCut = shift.cutoff_inherited !== false;
    setShiftInheritCutoff(inheritsCut);
    setShiftCutoffTime(
      inheritsCut
        ? companyCutoffTime
        : (shift.absent_cutoff_time ? String(shift.absent_cutoff_time).slice(0, 5) : '')
    );
  };

  const handleSaveShiftOverride = async (e) => {
    e.preventDefault();
    if (!editingShift) return;
    setSavingShift(true);
    setError('');
    setSuccessMessage('');
    try {
      await api.put(`/shifts/${editingShift.id}/schedule-override`, {
        weekly_off_days: shiftInheritWeeklyOff ? null : shiftWeeklyOffs,
        absent_cutoff_time: shiftInheritCutoff ? null : (shiftCutoffTime || null),
      });
      setSuccessMessage(`Schedule override updated for shift "${editingShift.name}".`);
      setEditingShift(null);
      await loadSettings();
    } catch (err) {
      setError(err.response?.data?.message || 'Failed to save shift override.');
    } finally {
      setSavingShift(false);
    }
  };

  const handleSaveException = async (e) => {
    e.preventDefault();
    if (!excEmployeeId) {
      setError('Please select an employee.');
      return;
    }
    setSavingException(true);
    setError('');
    setSuccessMessage('');
    try {
      await api.put(`/employees/${excEmployeeId}/weekly-off-exception`, {
        weekly_off_days: excWeeklyOffs,
        reason: excReason.trim() || null,
      });
      setSuccessMessage('Employee weekly-off exception saved.');
      setExcEmployeeId('');
      setExcWeeklyOffs([]);
      setExcReason('');
      await loadSettings();
    } catch (err) {
      setError(err.response?.data?.message || 'Failed to save employee exception.');
    } finally {
      setSavingException(false);
    }
  };

  const handleDeleteException = async (empId) => {
    setError('');
    setSuccessMessage('');
    try {
      await api.delete(`/employees/${empId}/weekly-off-exception`);
      setSuccessMessage('Employee weekly-off exception removed. Inherited schedule restored.');
      await loadSettings();
    } catch (err) {
      setError(err.response?.data?.message || 'Failed to remove employee exception.');
    }
  };

  if (!isAuthorized) {
    return (
      <div className="detail-card" style={{ padding: '2rem' }}>
        <h3>Access Denied</h3>
        <p style={{ color: 'var(--text-secondary)' }}>
          Only Super Admin and HR Admin can configure company weekly offs and absent cutoffs.
        </p>
      </div>
    );
  }

  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: '1.5rem' }}>
      <div className="page-header">
        <div>
          <h1 className="page-title">Attendance Schedule &amp; Cutoff Settings</h1>
          <p className="page-subtitle">
            Priority: Individual Employee Exception &rarr; Shift Override &rarr; Company Default.
          </p>
        </div>
      </div>

      <AlertBanner type="success" message={successMessage} onClose={() => setSuccessMessage('')} />
      <AlertBanner type="error" message={error} onClose={() => setError('')} />

      {loading ? (
        <div className="detail-card" style={{ padding: '2rem', textAlign: 'center', color: 'var(--text-secondary)' }}>
          Loading attendance schedule settings...
        </div>
      ) : (
        <>
          {/* 1. Company Default Settings */}
          <div className="detail-card" style={{ padding: '1.5rem' }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '1rem', flexWrap: 'wrap', gap: '0.5rem' }}>
              <div>
                <h2 style={{ fontSize: '1.05rem', fontWeight: 700, color: 'var(--brand-navy)', margin: 0 }}>
                  Company-Wide Default Schedule
                </h2>
                <p style={{ fontSize: '0.825rem', color: 'var(--text-secondary)', margin: '0.25rem 0 0' }}>
                  Applies to all employees unless overridden at the shift or individual employee level.
                </p>
              </div>
              <span className={`badge ${companyConfigured ? 'badge-success' : 'badge-warning'}`}>
                {companyConfigured ? 'Configured' : 'Not Configured'}
              </span>
            </div>

            <form onSubmit={handleSaveCompanySettings} style={{ display: 'flex', flexDirection: 'column', gap: '1.15rem' }}>
              <div>
                <label className="form-label" style={{ display: 'block', marginBottom: '0.5rem' }}>
                  Company Weekly-Off Days
                </label>
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.5rem' }}>
                  {WEEKDAYS.map((day) => {
                    const selected = companyWeeklyOffs.includes(day.value);
                    return (
                      <button
                        key={day.value}
                        type="button"
                        onClick={() => toggleDayInList(day.value, companyWeeklyOffs, setCompanyWeeklyOffs)}
                        style={{
                          padding: '0.45rem 0.9rem',
                          borderRadius: '8px',
                          border: selected ? '1px solid #0FA6A6' : '1px solid var(--border-color)',
                          backgroundColor: selected ? '#E6F6F5' : '#FFFFFF',
                          color: selected ? '#12345A' : 'var(--text-secondary)',
                          fontWeight: selected ? 700 : 500,
                          fontSize: '0.85rem',
                          cursor: 'pointer',
                        }}
                      >
                        {day.label}
                      </button>
                    );
                  })}
                </div>
              </div>

              <div style={{ maxWidth: '300px' }}>
                <label className="form-label" htmlFor="company-cutoff-time">
                  Default Absent Cutoff Time
                </label>
                <input
                  id="company-cutoff-time"
                  type="time"
                  className="form-control"
                  value={companyCutoffTime}
                  onChange={(e) => setCompanyCutoffTime(e.target.value)}
                />
                <span style={{ fontSize: '0.75rem', color: 'var(--text-secondary)', display: 'block', marginTop: '0.25rem' }}>
                  Expected employees without attendance or approved leave are counted as absent only after this time. Separate from shift grace periods.
                </span>
              </div>

              <div>
                <button type="submit" className="btn-primary" disabled={savingCompany}>
                  {savingCompany ? 'Saving...' : 'Save Company Default'}
                </button>
              </div>
            </form>
          </div>

          {/* 2. Shift-Specific Overrides */}
          <div className="detail-card" style={{ padding: '1.5rem' }}>
            <div style={{ marginBottom: '1rem' }}>
              <h2 style={{ fontSize: '1.05rem', fontWeight: 700, color: 'var(--brand-navy)', margin: 0 }}>
                Shift-Specific Weekly-Off &amp; Cutoff Overrides
              </h2>
              <p style={{ fontSize: '0.825rem', color: 'var(--text-secondary)', margin: '0.25rem 0 0' }}>
                Shifts inherit company defaults unless explicitly overridden. Grace period remains separate.
              </p>
            </div>

            <div className="table-responsive">
              <table className="data-table">
                <thead>
                  <tr>
                    <th>Shift</th>
                    <th>Timing</th>
                    <th>Grace Period</th>
                    <th>Weekly Offs</th>
                    <th>Absent Cutoff</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  {shifts.length === 0 ? (
                    <tr>
                      <td colSpan="6" style={{ textAlign: 'center', color: 'var(--text-secondary)' }}>
                        No shifts found.
                      </td>
                    </tr>
                  ) : (
                    shifts.map((shift) => (
                      <tr key={shift.id}>
                        <td style={{ fontWeight: 600 }}>{shift.name}</td>
                        <td>{String(shift.start_time).slice(0, 5)} - {String(shift.end_time).slice(0, 5)}</td>
                        <td>{shift.grace_period_minutes} mins</td>
                        <td>
                          <div>{formatDays(shift.effective_weekly_off_days)}</div>
                          <span className={`badge ${shift.weekly_off_inherited ? 'badge-neutral' : 'badge-info'}`} style={{ marginTop: '0.25rem' }}>
                            {shift.weekly_off_inherited ? 'Inherited' : 'Overridden'}
                          </span>
                        </td>
                        <td>
                          <div>{formatCutoff(shift.effective_absent_cutoff_time)}</div>
                          <span className={`badge ${shift.cutoff_inherited ? 'badge-neutral' : 'badge-info'}`} style={{ marginTop: '0.25rem' }}>
                            {shift.cutoff_inherited ? 'Inherited' : 'Overridden'}
                          </span>
                        </td>
                        <td>
                          <button type="button" className="btn-secondary" onClick={() => openShiftOverride(shift)}>
                            Configure Override
                          </button>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>

          {/* 3. Individual Employee Exceptions */}
          <div className="detail-card" style={{ padding: '1.5rem' }}>
            <div style={{ marginBottom: '1rem' }}>
              <h2 style={{ fontSize: '1.05rem', fontWeight: 700, color: 'var(--brand-navy)', margin: 0 }}>
                Individual Employee Weekly-Off Exceptions
              </h2>
              <p style={{ fontSize: '0.825rem', color: 'var(--text-secondary)', margin: '0.25rem 0 0' }}>
                Highest priority override for employees with custom weekly-off schedules.
              </p>
            </div>

            <form onSubmit={handleSaveException} style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '1rem', alignItems: 'end', marginBottom: '1.5rem' }}>
              <div className="form-group" style={{ marginBottom: 0 }}>
                <label className="form-label" htmlFor="exc-emp-select">Employee</label>
                <select
                  id="exc-emp-select"
                  className="form-control"
                  value={excEmployeeId}
                  onChange={(e) => setExcEmployeeId(e.target.value)}
                >
                  <option value="">Select Employee</option>
                  {employees.map((emp) => (
                    <option key={emp.id} value={emp.id}>
                      {emp.first_name} {emp.last_name} ({emp.employee_code})
                    </option>
                  ))}
                </select>
              </div>

              <div className="form-group" style={{ marginBottom: 0 }}>
                <label className="form-label">Exception Weekly-Off Days</label>
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.35rem' }}>
                  {WEEKDAYS.map((day) => {
                    const selected = excWeeklyOffs.includes(day.value);
                    return (
                      <button
                        key={day.value}
                        type="button"
                        onClick={() => toggleDayInList(day.value, excWeeklyOffs, setExcWeeklyOffs)}
                        style={{
                          padding: '0.35rem 0.65rem',
                          borderRadius: '6px',
                          border: selected ? '1px solid #0FA6A6' : '1px solid var(--border-color)',
                          backgroundColor: selected ? '#E6F6F5' : '#FFFFFF',
                          color: selected ? '#12345A' : 'var(--text-secondary)',
                          fontWeight: selected ? 700 : 500,
                          fontSize: '0.8rem',
                          cursor: 'pointer',
                        }}
                      >
                        {day.label}
                      </button>
                    );
                  })}
                </div>
              </div>

              <div className="form-group" style={{ marginBottom: 0 }}>
                <label className="form-label" htmlFor="exc-reason">Reason (Optional)</label>
                <input
                  id="exc-reason"
                  type="text"
                  className="form-control"
                  placeholder="e.g., Rotational support schedule"
                  value={excReason}
                  onChange={(e) => setExcReason(e.target.value)}
                />
              </div>

              <div>
                <button type="submit" className="btn-primary" disabled={savingException}>
                  {savingException ? 'Saving...' : 'Save Exception'}
                </button>
              </div>
            </form>

            <div className="table-responsive">
              <table className="data-table">
                <thead>
                  <tr>
                    <th>Employee</th>
                    <th>Shift</th>
                    <th>Custom Weekly Offs</th>
                    <th>Reason</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  {exceptions.length === 0 ? (
                    <tr>
                      <td colSpan="5" style={{ textAlign: 'center', color: 'var(--text-secondary)' }}>
                        No individual employee exceptions configured.
                      </td>
                    </tr>
                  ) : (
                    exceptions.map((ex) => (
                      <tr key={ex.id}>
                        <td style={{ fontWeight: 600 }}>
                          {ex.employee_name} <span style={{ color: 'var(--text-secondary)', fontWeight: 400 }}>({ex.employee_code})</span>
                        </td>
                        <td>{ex.shift_name || 'Default'}</td>
                        <td>
                          <span className="badge badge-info">{formatDays(ex.weekly_off_days)}</span>
                        </td>
                        <td>{ex.reason || '-'}</td>
                        <td>
                          <button
                            type="button"
                            className="btn-secondary"
                            onClick={() => handleDeleteException(ex.employee_id)}
                          >
                            Remove Override
                          </button>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        </>
      )}

      {/* Shift Override Modal */}
      {editingShift && (
        <div className="modal-overlay">
          <div className="modal-card">
            <div className="modal-header">
              <h3>Shift Override: {editingShift.name}</h3>
              <button type="button" className="btn-secondary" style={{ padding: '0.25rem 0.5rem' }} onClick={() => setEditingShift(null)}>
                &times;
              </button>
            </div>
            <form onSubmit={handleSaveShiftOverride}>
              <div className="modal-body" style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
                <div>
                  <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', fontWeight: 600, marginBottom: '0.5rem', cursor: 'pointer' }}>
                    <input
                      type="checkbox"
                      checked={shiftInheritWeeklyOff}
                      onChange={(e) => setShiftInheritWeeklyOff(e.target.checked)}
                    />
                    Inherit Company Weekly-Off Days ({formatDays(companyWeeklyOffs)})
                  </label>
                  {!shiftInheritWeeklyOff && (
                    <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.4rem', marginTop: '0.5rem' }}>
                      {WEEKDAYS.map((day) => {
                        const selected = shiftWeeklyOffs.includes(day.value);
                        return (
                          <button
                            key={day.value}
                            type="button"
                            onClick={() => toggleDayInList(day.value, shiftWeeklyOffs, setShiftWeeklyOffs)}
                            style={{
                              padding: '0.4rem 0.75rem',
                              borderRadius: '6px',
                              border: selected ? '1px solid #0FA6A6' : '1px solid var(--border-color)',
                              backgroundColor: selected ? '#E6F6F5' : '#FFFFFF',
                              color: selected ? '#12345A' : 'var(--text-secondary)',
                              fontWeight: selected ? 700 : 500,
                              cursor: 'pointer',
                            }}
                          >
                            {day.label}
                          </button>
                        );
                      })}
                    </div>
                  )}
                </div>

                <div>
                  <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', fontWeight: 600, marginBottom: '0.5rem', cursor: 'pointer' }}>
                    <input
                      type="checkbox"
                      checked={shiftInheritCutoff}
                      onChange={(e) => setShiftInheritCutoff(e.target.checked)}
                    />
                    Inherit Company Absent Cutoff ({formatCutoff(companyCutoffTime)})
                  </label>
                  {!shiftInheritCutoff && (
                    <input
                      type="time"
                      className="form-control"
                      value={shiftCutoffTime}
                      onChange={(e) => setShiftCutoffTime(e.target.value)}
                      style={{ maxWidth: '220px' }}
                    />
                  )}
                </div>
              </div>
              <div className="modal-footer">
                <button type="button" className="btn-secondary" onClick={() => setEditingShift(null)}>
                  Cancel
                </button>
                <button type="submit" className="btn-primary" disabled={savingShift}>
                  {savingShift ? 'Saving...' : 'Save Shift Override'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}
