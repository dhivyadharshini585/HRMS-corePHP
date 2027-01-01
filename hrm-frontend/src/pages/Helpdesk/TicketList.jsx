import React, { useEffect, useState } from 'react';
import { helpdeskService } from '../../services/helpdeskService';
import { getEmployees } from '../../services/employeeService';
import { useAuthContext } from '../../context/AuthContext';
import { IconSearch, IconPlus } from '../../components/common/Icons';
import CustomSelect from '../../components/common/CustomSelect';
import AlertBanner from '../../components/common/AlertBanner';

export default function TicketList() {
  const { user, hasAnyRole } = useAuthContext();
  const canManageHelpdesk = hasAnyRole(['Super Admin', 'HR Admin', 'HR Executive', 'Manager']);
  const isFinanceOnly = hasAnyRole(['Finance/Payroll Admin', 'Payroll Admin']) && !canManageHelpdesk;
  const [tickets, setTickets] = useState([]);
  const [employees, setEmployees] = useState([]);
  const [statusCounts, setStatusCounts] = useState({});
  const [loading, setLoading] = useState(true);
  const [activeTab, setActiveTab] = useState('Open');
  const [searchTerm, setSearchTerm] = useState('');
  const [error, setError] = useState(null);
  const [successMsg, setSuccessMsg] = useState('');

  // Assign Modal state
  const [assigningTicket, setAssigningTicket] = useState(null);
  const [selectedAssigneeId, setSelectedAssigneeId] = useState('');
  const [assignSubmitting, setAssignSubmitting] = useState(false);

  // New Ticket Modal state
  const [showCreateModal, setShowCreateModal] = useState(false);
  const [ticketForm, setTicketForm] = useState({
    problem: '',
    category: 'IT Support',
    priority: 'Medium',
  });

  const tabs = ['Open', 'Assigned', 'In Progress', 'Waiting', 'Resolved', 'Closed'];

  useEffect(() => {
    loadTickets();
    loadStatusCounts();
  }, []);

  useEffect(() => {
    if (canManageHelpdesk) {
      getEmployees({ per_page: 200, employment_status: 'Active' })
        .then((res) => {
          const list = Array.isArray(res) ? res : res?.data || [];
          setEmployees(list.filter((e) => e && e.user_id && e.employment_status === 'Active'));
        })
        .catch(() => setEmployees([]));
    }
  }, [canManageHelpdesk]);

  const openAssignModal = (ticket) => {
    setError(null);
    setSuccessMsg('');
    setAssigningTicket(ticket);
    const currentUserId = ticket.assigned_agent?.id;
    const matchedEmp = currentUserId ? employees.find((e) => Number(e.user_id) === Number(currentUserId)) : null;
    setSelectedAssigneeId(matchedEmp ? String(matchedEmp.id) : '');
  };

  const handleAssignSubmit = async (e) => {
    e.preventDefault();
    if (!assigningTicket || !selectedAssigneeId || assignSubmitting) return;
    setAssignSubmitting(true);
    setError(null);
    try {
      await helpdeskService.assignTicket(assigningTicket.id, Number(selectedAssigneeId));
      setSuccessMsg(`Ticket ${assigningTicket.ticket_number} assigned successfully.`);
      setAssigningTicket(null);
      setSelectedAssigneeId('');
      loadTickets();
      loadStatusCounts();
    } catch (err) {
      setError(err.response?.data?.message || 'Failed to assign ticket.');
    } finally {
      setAssignSubmitting(false);
    }
  };

  const loadTickets = async () => {
    setLoading(true);
    try {
      const data = await helpdeskService.getTickets();
      setTickets(Array.isArray(data) ? data : data.data || []);
    } catch (err) {
      console.error('Failed to load tickets', err);
      setError('Failed to load tickets.');
    } finally {
      setLoading(false);
    }
  };

  const loadStatusCounts = async () => {
    try {
      const counts = await helpdeskService.getStatusCounts();
      setStatusCounts(counts || {});
    } catch (err) {
      console.error('Failed to load status counts', err);
    }
  };

  const handleStatusChange = async (id, newStatus) => {
    try {
      await helpdeskService.updateTicketStatus(id, newStatus);
      setSuccessMsg('Ticket status updated.');
      loadTickets();
      loadStatusCounts();
    } catch (err) {
      console.error('Failed to update status', err);
      setError(err.response?.data?.message || 'Failed to update ticket status.');
    }
  };

  const openCreateModal = () => {
    setError(null);
    setSuccessMsg('');
    setTicketForm({
      problem: '',
      category: 'IT Support',
      priority: 'Medium',
    });
    setShowCreateModal(true);
  };

  const handleTicketSubmit = async (e) => {
    e.preventDefault();
    setError(null);

    if (ticketForm.problem.trim().length < 5) {
      setError('Problem description must be at least 5 characters long.');
      return;
    }

    try {
      const created = await helpdeskService.createTicket(ticketForm);
      setSuccessMsg(`Support ticket ${created.ticket_number || ''} submitted successfully.`);
      setShowCreateModal(false);
      loadTickets();
      loadStatusCounts();
    } catch (err) {
      console.error(err);
      setError(err.response?.data?.message || 'Failed to submit support ticket.');
    }
  };

  const filteredTickets = tickets.filter(t =>
    t.status === activeTab &&
    (t.ticket_number?.toLowerCase().includes(searchTerm.toLowerCase()) ||
     t.problem?.toLowerCase().includes(searchTerm.toLowerCase()) ||
     t.category?.toLowerCase().includes(searchTerm.toLowerCase()))
  );

  return (
    <div className="detail-card">
      <div className="detail-card-header" style={{ flexWrap: 'wrap', gap: 'var(--space-4)' }}>
        <div>
          <h2 style={{ fontSize: '1.125rem', fontWeight: '600', color: 'var(--text-primary)', marginBottom: '4px' }}>
            IT Helpdesk
          </h2>
          <p style={{ fontSize: '0.875rem', color: 'var(--text-secondary)' }}>
            Manage and resolve internal IT support tickets.
          </p>
        </div>
        <div style={{ display: 'flex', gap: 'var(--space-2)' }}>
          <div className="search-bar" style={{ position: 'relative' }}>
            <IconSearch width="16" height="16" style={{ position: 'absolute', left: '10px', top: '10px', color: 'var(--text-muted)' }} />
            <input
              type="text"
              placeholder="Search tickets..."
              value={searchTerm}
              onChange={(e) => setSearchTerm(e.target.value)}
              className="filter-input"
              style={{ paddingLeft: '32px' }}
            />
          </div>
          <button onClick={openCreateModal} className="btn-primary" style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
            <IconPlus width="16" height="16" />
            <span>New Ticket</span>
          </button>
        </div>
      </div>

      {/* Notifications */}
      {(error || successMsg) && (
        <div style={{ margin: 'var(--space-3) var(--space-6) 0' }}>
          <AlertBanner
            type="error"
            message={error}
            onClose={() => setError(null)}
          />
          <AlertBanner
            type="success"
            message={successMsg}
            onClose={() => setSuccessMsg('')}
          />
        </div>
      )}

      {/* Status Tabs with Counts */}
      <div style={{ padding: '0 var(--space-6)', display: 'flex', gap: 'var(--space-4)', borderBottom: '1px solid var(--border-color)', overflowX: 'auto' }}>
        {tabs.map(tab => {
          const count = statusCounts[tab] !== undefined ? statusCounts[tab] : '';
          return (
            <button
              key={tab}
              onClick={() => setActiveTab(tab)}
              style={{
                padding: 'var(--space-3) var(--space-1)',
                background: 'none',
                border: 'none',
                borderBottom: activeTab === tab ? '2px solid var(--primary-color)' : '2px solid transparent',
                color: activeTab === tab ? 'var(--primary-color)' : 'var(--text-secondary)',
                fontWeight: activeTab === tab ? '600' : '400',
                cursor: 'pointer',
                whiteSpace: 'nowrap'
              }}
            >
              {tab} {count !== '' ? `(${count})` : ''}
            </button>
          );
        })}
      </div>

      <div className="table-container" style={{ borderTop: 'none', borderRadius: '0 0 var(--radius-lg) var(--radius-lg)' }}>
        {loading ? (
          <div className="state-container"><p>Loading tickets...</p></div>
        ) : filteredTickets.length === 0 ? (
          <div className="state-container"><p>No {activeTab.toLowerCase()} tickets found.</p></div>
        ) : (
          <table className="data-table">
            <thead>
              <tr>
                <th>Ticket #</th>
                <th>Problem Description</th>
                <th>Category</th>
                <th>Priority</th>
                <th>Assigned To</th>
                <th>Status</th>
                {canManageHelpdesk && <th style={{ textAlign: 'right' }}>Actions</th>}
              </tr>
            </thead>
            <tbody>
              {filteredTickets.map(ticket => {
                const isAssignedToMe = Boolean(user?.id) && Number(ticket.assigned_agent?.id) === Number(user.id);
                const canEditStatus = canManageHelpdesk || (!isFinanceOnly && isAssignedToMe);
                const assigneeName = ticket.assigned_agent
                  ? `${ticket.assigned_agent.first_name || ''} ${ticket.assigned_agent.last_name || ''}`.trim()
                  : '';
                return (
                <tr key={ticket.id}>
                  <td style={{ fontWeight: '600', color: 'var(--primary-color)' }}>{ticket.ticket_number}</td>
                  <td>{ticket.problem}</td>
                  <td>{ticket.category || 'General'}</td>
                  <td>
                    <span className={`badge badge-${ticket.priority === 'Critical' || ticket.priority === 'High' ? 'danger' : ticket.priority === 'Medium' ? 'warning' : 'info'}`}>
                      {ticket.priority}
                    </span>
                  </td>
                  <td>{assigneeName || 'Unassigned'}</td>
                  <td>
                    {canEditStatus ? (
                      <CustomSelect
                        className="filter-select"
                        style={{ padding: '0.25rem 2rem 0.25rem 0.5rem', fontSize: '0.875rem' }}
                        value={ticket.status}
                        onChange={(e) => handleStatusChange(ticket.id, e.target.value)}
                      >
                        {(canManageHelpdesk ? tabs : Array.from(new Set([ticket.status, 'In Progress', 'Resolved']))).map(statusOption => (
                          <option
                            key={statusOption}
                            value={statusOption}
                            disabled={!canManageHelpdesk && !['In Progress', 'Resolved'].includes(statusOption)}
                          >
                            {statusOption}
                          </option>
                        ))}
                      </CustomSelect>
                    ) : (
                      <span className={`badge badge-${ticket.status === 'Resolved' || ticket.status === 'Closed' ? 'active' : ticket.status === 'In Progress' || ticket.status === 'Assigned' ? 'warning' : 'info'}`}>
                        {ticket.status}
                      </span>
                    )}
                  </td>
                  {canManageHelpdesk && (
                    <td style={{ textAlign: 'right' }}>
                      <button
                        type="button"
                        className="btn-secondary"
                        style={{ padding: '0.25rem 0.6rem', fontSize: '0.8rem' }}
                        onClick={() => openAssignModal(ticket)}
                      >
                        {assigneeName ? 'Reassign' : 'Assign'}
                      </button>
                    </td>
                  )}
                </tr>
                );
              })}
            </tbody>
          </table>
        )}
      </div>

      {/* Assign Ticket Modal */}
      {assigningTicket && canManageHelpdesk && (
        <div style={{ position: 'fixed', inset: 0, backgroundColor: 'rgba(0,0,0,0.5)', zIndex: 1000, display: 'flex', justifyContent: 'center', alignItems: 'center', padding: 'var(--space-4)' }}>
          <div className="detail-card" style={{ width: '100%', maxWidth: '460px', backgroundColor: 'var(--bg-surface)' }}>
            <div className="detail-card-header">
              <h3 style={{ fontSize: '1.125rem', fontWeight: '600' }}>
                {assigningTicket.assigned_agent ? 'Reassign Ticket' : 'Assign Ticket'} — {assigningTicket.ticket_number}
              </h3>
              <button onClick={() => setAssigningTicket(null)} className="btn-secondary" style={{ padding: '0.25rem 0.5rem' }} disabled={assignSubmitting}>✕</button>
            </div>
            <form onSubmit={handleAssignSubmit} style={{ padding: 'var(--space-6)', display: 'flex', flexDirection: 'column', gap: 'var(--space-4)' }}>
              {assigningTicket.assigned_agent && (
                <div style={{ fontSize: '0.85rem', color: 'var(--text-secondary)' }}>
                  Current Assignee: <strong>{assigningTicket.assigned_agent.first_name} {assigningTicket.assigned_agent.last_name}</strong>
                </div>
              )}
              <div>
                <label style={{ display: 'block', fontSize: '0.875rem', fontWeight: '500', marginBottom: '4px' }}>Assign To *</label>
                <CustomSelect
                  required
                  className="filter-select"
                  style={{ width: '100%' }}
                  value={selectedAssigneeId}
                  onChange={(e) => setSelectedAssigneeId(e.target.value)}
                >
                  <option value="">Select Employee...</option>
                  {employees.map((emp) => (
                    <option key={emp.id} value={emp.id}>
                      {emp.employee_code} — {emp.first_name} {emp.last_name}
                    </option>
                  ))}
                </CustomSelect>
              </div>
              <div style={{ display: 'flex', gap: 'var(--space-3)', justifyContent: 'flex-end' }}>
                <button type="button" onClick={() => setAssigningTicket(null)} className="btn-secondary" disabled={assignSubmitting}>Cancel</button>
                <button type="submit" className="btn-primary" disabled={assignSubmitting || !selectedAssigneeId}>
                  {assignSubmitting ? 'Assigning...' : 'Save Assignment'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* New Ticket Modal */}
      {showCreateModal && (
        <div style={{ position: 'fixed', inset: 0, backgroundColor: 'rgba(0,0,0,0.5)', zIndex: 1000, display: 'flex', justifyContent: 'center', alignItems: 'center', padding: 'var(--space-4)' }}>
          <div className="detail-card" style={{ width: '100%', maxWidth: '520px', backgroundColor: 'var(--bg-surface)' }}>
            <div className="detail-card-header">
              <h3 style={{ fontSize: '1.125rem', fontWeight: '600' }}>
                Submit Support Ticket
              </h3>
              <button onClick={() => setShowCreateModal(false)} className="btn-secondary" style={{ padding: '0.25rem 0.5rem' }}>✕</button>
            </div>
            <form onSubmit={handleTicketSubmit} style={{ padding: 'var(--space-6)', display: 'flex', flexDirection: 'column', gap: 'var(--space-4)' }}>
              <div>
                <label style={{ display: 'block', fontSize: '0.875rem', fontWeight: '500', marginBottom: '4px' }}>Problem Description *</label>
                <textarea
                  required
                  rows="4"
                  className="filter-input"
                  placeholder="Describe the issue in detail (min 5 characters)..."
                  style={{ width: '100%', resize: 'vertical' }}
                  value={ticketForm.problem}
                  onChange={(e) => setTicketForm({ ...ticketForm, problem: e.target.value })}
                />
              </div>

              <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: 'var(--space-4)' }}>
                <div>
                  <label style={{ display: 'block', fontSize: '0.875rem', fontWeight: '500', marginBottom: '4px' }}>Category</label>
                  <CustomSelect
                    className="filter-select"
                    style={{ width: '100%' }}
                    value={ticketForm.category}
                    onChange={(e) => setTicketForm({ ...ticketForm, category: e.target.value })}
                  >
                    <option value="IT Support">IT Support</option>
                    <option value="Hardware">Hardware</option>
                    <option value="Software">Software</option>
                    <option value="Network">Network</option>
                    <option value="Access">Access</option>
                    <option value="Other">Other</option>
                  </CustomSelect>
                </div>
                <div>
                  <label style={{ display: 'block', fontSize: '0.875rem', fontWeight: '500', marginBottom: '4px' }}>Priority</label>
                  <CustomSelect
                    className="filter-select"
                    style={{ width: '100%' }}
                    value={ticketForm.priority}
                    onChange={(e) => setTicketForm({ ...ticketForm, priority: e.target.value })}
                  >
                    <option value="Low">Low</option>
                    <option value="Medium">Medium</option>
                    <option value="High">High</option>
                    <option value="Critical">Critical</option>
                  </CustomSelect>
                </div>
              </div>

              <div style={{ display: 'flex', gap: 'var(--space-3)', justifyContent: 'flex-end', marginTop: 'var(--space-2)' }}>
                <button type="button" onClick={() => setShowCreateModal(false)} className="btn-secondary">Cancel</button>
                <button type="submit" className="btn-primary">Submit Ticket</button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
}
