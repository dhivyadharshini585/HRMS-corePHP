import React, { useState, useEffect } from 'react';
import { getOvertimeSettings, updateOvertimeSettings, sendOvertimeReminders } from '../../services/overtimeService';
import { useNotification } from '../../hooks/useNotification';
import AlertBanner from '../../components/common/AlertBanner';

export default function PayrollSettings() {
  const notify = useNotification();
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [configured, setConfigured] = useState(false);
  const [error, setError] = useState('');
  const [form, setForm] = useState({
    daily_working_hours_method: 'shift',
    standard_daily_working_hours: '8',
    hourly_salary_basis: 'Basic',
    normal_ot_multiplier: '1.5',
    weekly_off_ot_multiplier: '2.0',
    holiday_ot_multiplier: '2.0',
    overtime_cutoff_day: '25',
    ot_approval_deadline_days: '3',
    ot_deadline_unit: 'working',
    post_payroll_correction_days: '7',
  });

  useEffect(() => {
    const load = async () => {
      try {
        const res = await getOvertimeSettings();
        setConfigured(Boolean(res?.data?.configured));
        if (res?.data?.data) {
          const d = res.data.data;
          setForm({
            daily_working_hours_method: d.daily_working_hours_method || 'shift',
            standard_daily_working_hours: d.standard_daily_working_hours != null ? String(d.standard_daily_working_hours) : '8',
            hourly_salary_basis: d.hourly_salary_basis || 'Basic',
            normal_ot_multiplier: String(d.normal_ot_multiplier ?? '1.5'),
            weekly_off_ot_multiplier: String(d.weekly_off_ot_multiplier ?? '2.0'),
            holiday_ot_multiplier: String(d.holiday_ot_multiplier ?? '2.0'),
            overtime_cutoff_day: String(d.overtime_cutoff_day ?? '25'),
            ot_approval_deadline_days: String(d.ot_approval_deadline_days ?? '3'),
            ot_deadline_unit: d.ot_deadline_unit || 'working',
            post_payroll_correction_days: String(d.post_payroll_correction_days ?? '7'),
          });
        }
      } catch (err) {
        setError(err.response?.data?.message || 'Failed to load overtime settings.');
      } finally {
        setLoading(false);
      }
    };
    load();
  }, []);

  const handleSave = async (e) => {
    e.preventDefault();
    setError('');
    setSaving(true);
    try {
      await updateOvertimeSettings(form);
      setConfigured(true);
      notify.success('Overtime settings saved.');
    } catch (err) {
      setError(err.response?.data?.message || 'Failed to save overtime settings.');
    } finally {
      setSaving(false);
    }
  };

  const handleReminders = async () => {
    try {
      const res = await sendOvertimeReminders();
      notify.success(`Sent ${res?.data?.reminders_sent ?? 0} overdue overtime reminder(s).`);
    } catch (err) {
      notify.error(err.response?.data?.message || 'Failed to send reminders.');
    }
  };

  if (loading) return <div className="state-container">Loading overtime settings...</div>;

  return (
    <div className="detail-card">
      <div className="detail-card-header" style={{ flexWrap: 'wrap', gap: 'var(--space-4)' }}>
        <div>
          <h2 style={{ fontSize: '1.125rem', fontWeight: 600, marginBottom: '4px' }}>Overtime & Cutoff Settings</h2>
          <p style={{ fontSize: '0.875rem', color: 'var(--text-secondary)' }}>
            Configure company working-hour basis, overtime multipliers, approval deadlines, and payroll cutoff.
          </p>
        </div>
        <button type="button" className="btn-secondary" onClick={handleReminders}>
          Send Deadline Reminders
        </button>
      </div>

      {!configured && (
        <AlertBanner
          type="warning"
          message="Overtime settings are not yet configured. Approved overtime will carry forward unpaid until saved."
        />
      )}
      <AlertBanner type="error" message={error} onClose={() => setError('')} />

      <form onSubmit={handleSave} style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: 'var(--space-4)' }}>
        <div className="filter-group">
          <label className="filter-label">Daily Working Hours Method</label>
          <select className="filter-input" value={form.daily_working_hours_method} onChange={(e) => setForm({ ...form, daily_working_hours_method: e.target.value })}>
            <option value="shift">Shift-based</option>
            <option value="company">Company-wide</option>
          </select>
        </div>
        <div className="filter-group">
          <label className="filter-label">Standard Daily Hours</label>
          <input type="number" step="0.25" className="filter-input" value={form.standard_daily_working_hours} onChange={(e) => setForm({ ...form, standard_daily_working_hours: e.target.value })} />
        </div>
        <div className="filter-group">
          <label className="filter-label">Hourly Salary Basis</label>
          <select className="filter-input" value={form.hourly_salary_basis} onChange={(e) => setForm({ ...form, hourly_salary_basis: e.target.value })}>
            <option value="Basic">Basic Salary</option>
            <option value="Gross">Gross Salary</option>
          </select>
        </div>
        <div className="filter-group">
          <label className="filter-label">Normal Day Multiplier</label>
          <input type="number" step="0.05" required className="filter-input" value={form.normal_ot_multiplier} onChange={(e) => setForm({ ...form, normal_ot_multiplier: e.target.value })} />
        </div>
        <div className="filter-group">
          <label className="filter-label">Weekly-Off Multiplier</label>
          <input type="number" step="0.05" required className="filter-input" value={form.weekly_off_ot_multiplier} onChange={(e) => setForm({ ...form, weekly_off_ot_multiplier: e.target.value })} />
        </div>
        <div className="filter-group">
          <label className="filter-label">Holiday Multiplier</label>
          <input type="number" step="0.05" required className="filter-input" value={form.holiday_ot_multiplier} onChange={(e) => setForm({ ...form, holiday_ot_multiplier: e.target.value })} />
        </div>
        <div className="filter-group">
          <label className="filter-label">Monthly Cutoff Day (1-31)</label>
          <input type="number" min="1" max="31" required className="filter-input" value={form.overtime_cutoff_day} onChange={(e) => setForm({ ...form, overtime_cutoff_day: e.target.value })} />
        </div>
        <div className="filter-group">
          <label className="filter-label">Approval Deadline Duration</label>
          <input type="number" min="1" required className="filter-input" value={form.ot_approval_deadline_days} onChange={(e) => setForm({ ...form, ot_approval_deadline_days: e.target.value })} />
        </div>
        <div className="filter-group">
          <label className="filter-label">Deadline Unit</label>
          <select className="filter-input" value={form.ot_deadline_unit} onChange={(e) => setForm({ ...form, ot_deadline_unit: e.target.value })}>
            <option value="working">Working Days</option>
            <option value="calendar">Calendar Days</option>
          </select>
        </div>
        <div className="filter-group">
          <label className="filter-label">Post-Payroll Correction Window (Days)</label>
          <input type="number" min="0" required className="filter-input" value={form.post_payroll_correction_days} onChange={(e) => setForm({ ...form, post_payroll_correction_days: e.target.value })} />
        </div>
        <div style={{ gridColumn: '1 / -1', display: 'flex', justifyContent: 'flex-end' }}>
          <button type="submit" className="btn-primary" disabled={saving}>
            {saving ? 'Saving...' : 'Save Overtime Settings'}
          </button>
        </div>
      </form>
    </div>
  );
}
