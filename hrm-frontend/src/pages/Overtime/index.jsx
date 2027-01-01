import React, { useState, useEffect } from 'react';
import {
  getEligibleOvertimeDays,
  getOvertimeRequests,
  submitOvertimeRequest,
  approveOvertimeRequest,
  rejectOvertimeRequest,
  resubmitOvertimeRequest,
  requestOvertimeCorrection,
  decideOvertimeCorrection,
} from '../../services/overtimeService';
import { useAuthContext } from '../../context/AuthContext';
import { useNotification } from '../../hooks/useNotification';
import AlertBanner from '../../components/common/AlertBanner';

export default function Overtime() {
  const { user, hasAnyRole } = useAuthContext();
  const notify = useNotification();
  const [eligibleDays, setEligibleDays] = useState([]);
  const [requests, setRequests] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  // Submit form state
  const [selectedDate, setSelectedDate] = useState('');
  const [explanation, setExplanation] = useState('');
  const [submitting, setSubmitting] = useState(false);

  // Modal state for Reject / Resubmit / Correction
  const [actionModal, setActionModal] = useState(null); // { type: 'reject'|'resubmit'|'correct', req }
  const [actionText, setActionText] = useState('');
  const [proposedMinutes, setProposedMinutes] = useState('');

  const canApprove = hasAnyRole(['Manager', 'HR Admin']);

  const loadData = async () => {
    setLoading(true);
    setError('');
    try {
      const [eligOutcome, reqOutcome] = await Promise.allSettled([
        getEligibleOvertimeDays(),
        getOvertimeRequests(),
      ]);
      const errors = [];
      if (eligOutcome.status === 'fulfilled') {
        setEligibleDays(eligOutcome.value?.data?.data || []);
      } else {
        setEligibleDays([]);
        errors.push(eligOutcome.reason?.response?.data?.message || 'Failed to load eligible overtime dates.');
      }
      if (reqOutcome.status === 'fulfilled') {
        setRequests(reqOutcome.value?.data?.data || []);
      } else {
        setRequests([]);
        errors.push(reqOutcome.reason?.response?.data?.message || 'Failed to load overtime requests.');
      }
      if (errors.length > 0) {
        setError(errors[0]);
      }
    } catch (err) {
      setError(err.response?.data?.message || 'Failed to load overtime data.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadData();
  }, []);

  const handleSubmit = async (e) => {
    e.preventDefault();
    setError('');
    if (!selectedDate) return setError('Please select an eligible date.');
    if (!explanation.trim()) return setError('Explanation is required.');
    setSubmitting(true);
    try {
      await submitOvertimeRequest({ overtime_date: selectedDate, employee_explanation: explanation.trim() });
      notify.success('Overtime request submitted.');
      setSelectedDate('');
      setExplanation('');
      await loadData();
    } catch (err) {
      setError(err.response?.data?.message || 'Failed to submit overtime request.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleApprove = async (id) => {
    try {
      await approveOvertimeRequest(id);
      notify.success('Overtime request approved.');
      await loadData();
    } catch (err) {
      notify.error(err.response?.data?.message || 'Failed to approve overtime.');
    }
  };

  const handleDecideCorrection = async (corrId, decision) => {
    try {
      await decideOvertimeCorrection(corrId, { decision, remarks: decision });
      notify.success(`Correction ${decision.toLowerCase()}.`);
      await loadData();
    } catch (err) {
      notify.error(err.response?.data?.message || 'Failed to decide correction.');
    }
  };

  const handleActionSubmit = async (e) => {
    e.preventDefault();
    if (!actionModal) return;
    try {
      if (actionModal.type === 'reject') {
        await rejectOvertimeRequest(actionModal.req.id, actionText.trim());
        notify.success('Overtime request rejected.');
      } else if (actionModal.type === 'resubmit') {
        await resubmitOvertimeRequest(actionModal.req.id, actionText.trim());
        notify.success('Overtime request resubmitted.');
      } else if (actionModal.type === 'correct') {
        await requestOvertimeCorrection(actionModal.req.id, {
          proposed_minutes: Number(proposedMinutes),
          reason: actionText.trim(),
        });
        notify.success('Correction request submitted.');
      }
      setActionModal(null);
      setActionText('');
      setProposedMinutes('');
      await loadData();
    } catch (err) {
      notify.error(err.response?.data?.message || 'Action failed.');
    }
  };

  const unsubmittedEligible = eligibleDays.filter((d) => !d.existing_overtime_id);

  return (
    <div style={{ padding: 'var(--space-6)' }}>
      <div className="page-header">
        <div>
          <h1 className="page-title">Overtime Management</h1>
          <p className="page-subtitle">Submit daily overtime, track approvals, and manage correction requests.</p>
        </div>
      </div>

      <AlertBanner type="error" message={error} onClose={() => setError('')} />

      {/* Employee Submission Card */}
      <div className="detail-card" style={{ marginBottom: 'var(--space-6)' }}>
        <h3 style={{ marginBottom: 'var(--space-4)', fontSize: '1rem', fontWeight: 600 }}>Submit Daily Overtime</h3>
        <form onSubmit={handleSubmit} style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: 'var(--space-4)', alignItems: 'end' }}>
          <div className="filter-group">
            <label className="filter-label">Eligible Attendance Date *</label>
            <select
              className="filter-input"
              value={selectedDate}
              onChange={(e) => setSelectedDate(e.target.value)}
              aria-label="Eligible Overtime Date"
            >
              <option value="">-- Select Eligible Date --</option>
              {unsubmittedEligible.map((d) => (
                <option key={d.overtime_date} value={d.overtime_date}>
                  {d.overtime_date} ({d.day_type} • {d.eligible_minutes} mins)
                </option>
              ))}
            </select>
          </div>
          <div className="filter-group">
            <label className="filter-label">Explanation *</label>
            <input
              type="text"
              className="filter-input"
              placeholder="Reason for overtime..."
              value={explanation}
              onChange={(e) => setExplanation(e.target.value)}
              aria-label="Overtime Explanation"
            />
          </div>
          <div>
            <button type="submit" className="btn-primary" disabled={submitting}>
              {submitting ? 'Submitting...' : 'Submit Overtime'}
            </button>
          </div>
        </form>
      </div>

      {/* Overtime Requests & Approval Queue */}
      <div className="detail-card">
        <h3 style={{ marginBottom: 'var(--space-4)', fontSize: '1rem', fontWeight: 600 }}>Overtime Requests</h3>
        {loading ? (
          <p>Loading overtime requests...</p>
        ) : requests.length === 0 ? (
          <p style={{ color: 'var(--text-secondary)' }}>No overtime requests found.</p>
        ) : (
          <div className="table-container" style={{ overflowX: 'auto' }}>
            <table className="data-table">
              <thead>
                <tr>
                  <th>Employee</th>
                  <th>Date</th>
                  <th>Day Type</th>
                  <th>Minutes</th>
                  <th>Status</th>
                  <th>Notes / Rejection</th>
                  <th style={{ textAlign: 'right' }}>Actions</th>
                </tr>
              </thead>
              <tbody>
                {requests.map((r) => {
                  const isOwner = String(r.employee_id) === String(user?.employee_id);
                  const isCurrentApprover = String(r.current_approver_id) === String(user?.employee_id);
                  return (
                    <React.Fragment key={r.id}>
                      <tr>
                        <td>
                          <div style={{ fontWeight: 600 }}>{r.first_name} {r.last_name}</div>
                          <div style={{ fontSize: '0.75rem', color: 'var(--text-secondary)' }}>{r.employee_code}</div>
                        </td>
                        <td>{r.overtime_date}</td>
                        <td>{r.day_type}</td>
                        <td><strong>{r.calculated_minutes} mins</strong></td>
                        <td>
                          <span className={`badge ${r.status === 'Approved' ? 'badge-success' : r.status === 'Rejected' ? 'badge-danger' : 'badge-warning'}`}>
                            {r.status}
                          </span>
                        </td>
                        <td>
                          <div style={{ fontSize: '0.8rem' }}>{r.employee_explanation}</div>
                          {r.rejection_reason && (
                            <div style={{ fontSize: '0.75rem', color: '#dc2626' }}>Rejected: {r.rejection_reason}</div>
                          )}
                        </td>
                        <td style={{ textAlign: 'right' }}>
                          <div style={{ display: 'inline-flex', gap: '0.4rem', flexWrap: 'wrap', justifyContent: 'flex-end' }}>
                            {canApprove && isCurrentApprover && ['Pending', 'Manager Approved'].includes(r.status) && (
                              <>
                                <button className="btn-primary" style={{ padding: '0.25rem 0.6rem', fontSize: '0.75rem' }} onClick={() => handleApprove(r.id)}>
                                  Approve
                                </button>
                                <button className="btn-danger" style={{ padding: '0.25rem 0.6rem', fontSize: '0.75rem' }} onClick={() => { setActionModal({ type: 'reject', req: r }); setActionText(''); }}>
                                  Reject
                                </button>
                              </>
                            )}
                            {isOwner && r.status === 'Rejected' && (
                              <button className="btn-secondary" style={{ padding: '0.25rem 0.6rem', fontSize: '0.75rem' }} onClick={() => { setActionModal({ type: 'resubmit', req: r }); setActionText(r.employee_explanation || ''); }}>
                                Resubmit
                              </button>
                            )}
                            {isOwner && (
                              <button className="btn-secondary" style={{ padding: '0.25rem 0.6rem', fontSize: '0.75rem' }} onClick={() => { setActionModal({ type: 'correct', req: r }); setProposedMinutes(String(r.calculated_minutes)); setActionText(''); }}>
                                Request Correction
                              </button>
                            )}
                          </div>
                        </td>
                      </tr>
                      {(r.correction_requests || []).map((c) => (
                        <tr key={`corr-${c.id}`} style={{ backgroundColor: 'var(--bg-surface-hover)' }}>
                          <td colSpan={7} style={{ fontSize: '0.8rem', padding: '0.5rem 1rem' }}>
                            <strong>Correction:</strong> {c.original_minutes} → {c.proposed_minutes} mins ({c.status}) — {c.reason}
                            {canApprove && c.status === 'Pending' && String(c.current_approver_id) === String(user?.employee_id) && (
                              <span style={{ marginLeft: '1rem', display: 'inline-flex', gap: '0.4rem' }}>
                                <button className="btn-primary" style={{ padding: '0.15rem 0.5rem', fontSize: '0.7rem' }} onClick={() => handleDecideCorrection(c.id, 'Approved')}>Accept</button>
                                <button className="btn-danger" style={{ padding: '0.15rem 0.5rem', fontSize: '0.7rem' }} onClick={() => handleDecideCorrection(c.id, 'Rejected')}>Reject</button>
                              </span>
                            )}
                          </td>
                        </tr>
                      ))}
                    </React.Fragment>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </div>

      {actionModal && (
        <div className="modal-overlay">
          <div className="modal-card" style={{ maxWidth: '460px' }}>
            <div className="modal-header">
              <h3>
                {actionModal.type === 'reject' ? 'Reject Overtime' : actionModal.type === 'resubmit' ? 'Resubmit Overtime' : 'Request Overtime Correction'}
              </h3>
              <button onClick={() => setActionModal(null)} style={{ background: 'none', border: 'none', fontSize: '1.25rem', cursor: 'pointer' }}>&times;</button>
            </div>
            <form onSubmit={handleActionSubmit}>
              <div className="modal-body" style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
                {actionModal.type === 'correct' && (
                  <div className="filter-group">
                    <label className="filter-label">Proposed Minutes *</label>
                    <input type="number" min="0" required className="filter-input" value={proposedMinutes} onChange={(e) => setProposedMinutes(e.target.value)} />
                  </div>
                )}
                <div className="filter-group">
                  <label className="filter-label">
                    {actionModal.type === 'reject' ? 'Rejection Reason *' : 'Explanation / Reason *'}
                  </label>
                  <textarea required rows={3} className="filter-input" value={actionText} onChange={(e) => setActionText(e.target.value)} />
                </div>
              </div>
              <div className="modal-footer">
                <button type="button" className="btn-secondary" onClick={() => setActionModal(null)}>Cancel</button>
                <button type="submit" className="btn-primary">Submit</button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}
