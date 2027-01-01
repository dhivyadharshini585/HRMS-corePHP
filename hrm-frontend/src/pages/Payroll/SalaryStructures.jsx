import React, { useState, useEffect, useMemo, useRef } from 'react';
import { getSalaryStructures, getSalaryStructure, createSalaryStructure, updateSalaryStructure, deleteSalaryStructure } from '../../services/payrollService';
import { getEmployees } from '../../services/employeeService';
import { IconCheck, IconTrash, IconLayers, IconPlus, IconEye, IconX, IconSearch } from '../../components/common/Icons';
import CustomSelect from '../../components/common/CustomSelect';
import AlertBanner from '../../components/common/AlertBanner';
import { useNotification } from '../../hooks/useNotification';

// Helper for dynamic initials
const getInitials = (firstName, lastName) => {
  return `${firstName?.charAt(0) || ''}${lastName?.charAt(0) || ''}`.toUpperCase();
};

const isBasicComponentName = (name) => {
  const lower = (name || '').trim().toLowerCase();
  return lower === 'basic' || lower === 'basic salary' || lower.includes('basic');
};

const round2 = (num) => Math.round((Number(num) + Number.EPSILON) * 100) / 100;

const formatJoiningDate = (rawDate) => {
  if (!rawDate) return '—';
  const datePart = String(rawDate).split('T')[0];
  const match = datePart.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  if (match) return `${match[3]}-${match[2]}-${match[1]}`;
  return datePart;
};

const formatEmployeeLabel = (emp) => {
  if (!emp) return '';
  const name = `${emp.first_name || ''} ${emp.last_name || ''}`.trim();
  return emp.employee_code ? `${name} — ${emp.employee_code}` : name;
};

const calculateBreakdownTotals = (components) => {
  if (!Array.isArray(components) || components.length === 0) {
    return { earnings: 0, deductions: 0, net: 0, basicAmount: 0 };
  }

  const basicComponent = components.find(
    (c) => (c.calculation_type || 'fixed') !== 'percentage' && isBasicComponentName(c.name)
  );
  const basicAmount = basicComponent ? round2(parseFloat(basicComponent.amount) || 0) : 0;

  let earnings = 0;
  let deductions = 0;

  components.forEach((c) => {
    const rawAmount = parseFloat(c.amount) || 0;
    const val = (c.calculation_type || 'fixed') === 'percentage'
      ? round2((rawAmount / 100) * basicAmount)
      : round2(rawAmount);

    if (c.type === 'Earning') earnings = round2(earnings + val);
    else if (c.type === 'Deduction') deductions = round2(deductions + val);
  });

  return {
    earnings,
    deductions,
    net: round2(earnings - deductions),
    basicAmount,
  };
};

export default function SalaryStructures() {
  const notify = useNotification();
  const [structures, setStructures] = useState([]);
  const [employees, setEmployees] = useState([]);
  const [loading, setLoading] = useState(true);
  const [expandedRows, setExpandedRows] = useState(new Set());

  // Modal State
  const [showModal, setShowModal] = useState(false);
  const [editingId, setEditingId] = useState(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState(null);
  const [employeeSearch, setEmployeeSearch] = useState('');
  const [employeeDropdownOpen, setEmployeeDropdownOpen] = useState(false);
  const employeeSelectorRef = useRef(null);
  const [formData, setFormData] = useState({
    employee_id: '',
    effective_from: new Date().toISOString().split('T')[0],
    status: 'Active',
    components: [
      { id: Date.now(), name: 'Basic', type: 'Earning', calculation_type: 'fixed', amount: '' }
    ]
  });

  useEffect(() => {
    const handleClickOutside = (event) => {
      if (employeeSelectorRef.current && !employeeSelectorRef.current.contains(event.target)) {
        setEmployeeDropdownOpen(false);
      }
    };
    document.addEventListener('mousedown', handleClickOutside);
    return () => document.removeEventListener('mousedown', handleClickOutside);
  }, []);

  useEffect(() => {
    fetchStructures();
    fetchEmployees();
  }, []);

  const fetchStructures = async () => {
    try {
      const { data } = await getSalaryStructures();
      setStructures(data);
    } catch (err) {
      console.error(err);
    } finally {
      setLoading(false);
    }
  };

  const fetchEmployees = async () => {
    try {
      const data = await getEmployees();
      // data might be array directly depending on backend response, usually { data: [...] }
      if (Array.isArray(data)) {
        setEmployees(data);
      } else if (data && Array.isArray(data.data)) {
        setEmployees(data.data);
      }
    } catch (err) {
      console.error('Failed to fetch employees', err);
    }
  };

  const handleDelete = async (id) => {
    if (!window.confirm('Are you sure you want to delete this salary structure?')) return;
    try {
      await deleteSalaryStructure(id);
      notify.success('Salary structure deleted.');
      fetchStructures();
    } catch (err) {
      notify.error(err.response?.data?.message || 'Failed to delete');
    }
  };

  const handleAddStructure = () => {
    setEditingId(null);
    setFormError(null);
    setEmployeeSearch('');
    setEmployeeDropdownOpen(false);
    setFormData({
      employee_id: '',
      effective_from: new Date().toISOString().split('T')[0],
      status: 'Active',
      components: [
        { id: Date.now(), name: 'Basic', type: 'Earning', calculation_type: 'fixed', amount: '' }
      ]
    });
    setShowModal(true);
  };

  const handleEditStructure = async (structure) => {
    setFormError(null);
    setEmployeeDropdownOpen(false);
    try {
      const res = await getSalaryStructure(structure.id);
      const detail = res?.data?.data || res?.data || structure;
      const empMatch = employees.find((e) => String(e.id) === String(detail.employee_id));
      setEditingId(detail.id);
      setEmployeeSearch(empMatch ? formatEmployeeLabel(empMatch) : formatEmployeeLabel(structure.employee));
      setFormData({
        employee_id: String(detail.employee_id || ''),
        effective_from: detail.effective_from ? String(detail.effective_from).split('T')[0] : '',
        status: detail.status || 'Active',
        components: (detail.components || []).length > 0
          ? detail.components.map((c, idx) => ({
              id: c.id || Date.now() + idx,
              name: c.name || '',
              type: c.type || 'Earning',
              calculation_type: c.calculation_type || 'fixed',
              amount: c.amount !== undefined && c.amount !== null ? String(c.amount) : '',
            }))
          : [{ id: Date.now(), name: 'Basic', type: 'Earning', calculation_type: 'fixed', amount: '' }],
      });
      setShowModal(true);
    } catch (err) {
      notify.error(err.response?.data?.message || 'Failed to load salary structure details');
    }
  };

  const handleCloseModal = () => {
    setShowModal(false);
    setEditingId(null);
    setFormError(null);
    setEmployeeSearch('');
    setEmployeeDropdownOpen(false);
    setFormData({
      employee_id: '',
      effective_from: new Date().toISOString().split('T')[0],
      status: 'Active',
      components: [
        { id: Date.now(), name: 'Basic', type: 'Earning', calculation_type: 'fixed', amount: '' }
      ]
    });
  };

  const handleAddComponent = () => {
    setFormData(prev => ({
      ...prev,
      components: [
        ...prev.components,
        { id: Date.now(), name: '', type: 'Earning', calculation_type: 'fixed', amount: '' }
      ]
    }));
  };

  const handleRemoveComponent = (idToRemove) => {
    setFormData(prev => ({
      ...prev,
      components: prev.components.filter(c => c.id !== idToRemove)
    }));
  };

  const handleComponentChange = (id, field, value) => {
    setFormData(prev => ({
      ...prev,
      components: prev.components.map(c => 
        c.id === id ? { ...c, [field]: value } : c
      )
    }));
  };

  const calculateFormTotals = () => calculateBreakdownTotals(formData.components);

  const selectedEmployee = useMemo(
    () => employees.find((emp) => String(emp.id) === String(formData.employee_id)) || null,
    [employees, formData.employee_id]
  );

  const filteredEmployees = useMemo(() => {
    const q = employeeSearch.trim().toLowerCase();
    if (!q) return employees;
    return employees.filter((emp) => {
      const first = (emp.first_name || '').toLowerCase();
      const last = (emp.last_name || '').toLowerCase();
      const full = `${first} ${last}`.trim();
      const code = (emp.employee_code || '').toLowerCase();
      const label = `${full} — ${code}`;
      return first.includes(q) || last.includes(q) || full.includes(q) || code.includes(q) || label.includes(q);
    });
  }, [employees, employeeSearch]);

  const handleSelectEmployee = (emp) => {
    setFormData((prev) => ({ ...prev, employee_id: String(emp.id) }));
    setEmployeeSearch(formatEmployeeLabel(emp));
    setEmployeeDropdownOpen(false);
  };

  const handleSubmit = async (e) => {
    e.preventDefault();
    setFormError(null);

    if (!formData.employee_id) return setFormError('Employee is required.');
    if (!formData.effective_from) return setFormError('Effective From date is required.');
    if (formData.components.length === 0) return setFormError('At least one salary component is required.');

    let hasPercentage = false;
    let hasFixedBasic = false;

    for (const c of formData.components) {
      if (!c.name.trim()) return setFormError('Component name is required for all components.');
      if (c.amount === '' || isNaN(parseFloat(c.amount)) || parseFloat(c.amount) < 0) {
        return setFormError(`Valid amount is required for component: ${c.name || 'Unnamed'}`);
      }
      const calcType = c.calculation_type || 'fixed';
      const numAmount = parseFloat(c.amount);
      if (calcType === 'percentage') {
        if (isBasicComponentName(c.name)) {
          return setFormError('Basic Salary component cannot use percentage calculation.');
        }
        if (numAmount > 100) {
          return setFormError(`Percentage for ${c.name} must be between 0 and 100.`);
        }
        hasPercentage = true;
      } else if (isBasicComponentName(c.name)) {
        hasFixedBasic = true;
      }
    }

    if (hasPercentage && !hasFixedBasic) {
      return setFormError('A fixed Basic Salary component is required when using percentage-based components.');
    }

    setSaving(true);
    try {
      const payload = {
        effective_from: formData.effective_from,
        status: formData.status,
        components: formData.components.map(({ id, ...rest }) => ({
          ...rest,
          amount: round2(parseFloat(rest.amount)),
          percentage_basis: rest.calculation_type === 'percentage' ? 'Basic' : null
        }))
      };

      if (editingId) {
        await updateSalaryStructure(editingId, payload);
        notify.success('Salary structure updated.');
      } else {
        await createSalaryStructure({ ...payload, employee_id: formData.employee_id });
        notify.success('Salary structure created.');
      }
      handleCloseModal();
      fetchStructures();
    } catch (err) {
      setFormError(err.response?.data?.message || err.response?.data?.error || 'Failed to save salary structure.');
    } finally {
      setSaving(false);
    }
  };

  const toggleRow = (id) => {
    const newSet = new Set(expandedRows);
    if (newSet.has(id)) {
      newSet.delete(id);
    } else {
      newSet.add(id);
    }
    setExpandedRows(newSet);
  };

  const formatDate = (isoString) => {
    if (!isoString) return 'N/A';
    const date = new Date(isoString);
    return date.toLocaleDateString('en-US', { month: 'short', day: '2-digit', year: 'numeric' });
  };

  const calculateTotals = (components) => calculateBreakdownTotals(components);

  if (loading) {
    return (
      <div className="state-container">
        <h3>Loading Salary Structures...</h3>
        <p>Please wait while we fetch the records.</p>
      </div>
    );
  }

  const formTotals = calculateFormTotals();

  return (
    <div className="detail-card">
      <div className="detail-card-header" style={{ flexWrap: 'wrap', gap: 'var(--space-4)' }}>
        <div>
          <h2 style={{ fontSize: '1.125rem', fontWeight: '600', color: 'var(--text-primary)', marginBottom: '4px' }}>
            Salary Structures
          </h2>
          <p style={{ fontSize: '0.875rem', color: 'var(--text-secondary)' }}>
            Manage employee salary components and configurations.
          </p>
        </div>
        <button 
          onClick={handleAddStructure}
          className="btn-primary"
        >
          <IconPlus width="16" height="16" /> Add Structure
        </button>
      </div>

      <div className="table-container">
        {structures.length === 0 ? (
          <div className="state-container">
            <IconLayers width="48" height="48" style={{ color: 'var(--text-muted)', marginBottom: 'var(--space-4)' }} />
            <h3>No salary structures found</h3>
            <p style={{ marginBottom: 'var(--space-4)' }}>Create a salary structure to configure employee compensation.</p>
            <button onClick={handleAddStructure} className="btn-primary">
              <IconPlus width="16" height="16" /> Add Structure
            </button>
          </div>
        ) : (
          <table className="data-table">
            <thead>
              <tr>
                <th>Employee</th>
                <th>Effective From</th>
                <th style={{ textAlign: 'center' }}>Status</th>
                <th>Components</th>
                <th style={{ textAlign: 'right' }}>Actions</th>
              </tr>
            </thead>
            <tbody>
              {structures.map((s) => {
                const isExpanded = expandedRows.has(s.id);
                const totals = calculateTotals(s.components);

                return (
                  <React.Fragment key={s.id}>
                    <tr>
                      <td>
                        <div style={{ display: 'flex', alignItems: 'center', gap: 'var(--space-3)' }}>
                          <div style={{
                            width: '36px', height: '36px', borderRadius: '50%',
                            backgroundColor: 'var(--primary-color)', color: 'white',
                            display: 'flex', alignItems: 'center', justifyContent: 'center',
                            fontWeight: 'bold', fontSize: '0.8rem', flexShrink: 0
                          }}>
                            {getInitials(s.employee?.first_name, s.employee?.last_name)}
                          </div>
                          <div>
                            <div style={{ fontWeight: '600', color: 'var(--text-primary)' }}>
                              {s.employee?.first_name} {s.employee?.last_name}
                            </div>
                            {s.employee?.email && (
                              <div style={{ fontSize: '0.75rem', color: 'var(--text-secondary)', marginTop: '2px' }}>
                                {s.employee?.email}
                              </div>
                            )}
                          </div>
                        </div>
                      </td>
                      
                      <td style={{ fontWeight: '500', color: 'var(--text-secondary)' }}>
                        {formatDate(s.effective_from)}
                      </td>
                      
                      <td style={{ textAlign: 'center' }}>
                        <span className={`badge ${s.status === 'Active' ? 'badge-success' : 'badge-neutral'}`}>
                          {s.status === 'Active' && <IconCheck width="14" height="14" style={{ marginRight: '4px' }} />}
                          {s.status}
                        </span>
                      </td>
                      
                      <td>
                        <span className="badge badge-info">
                          {s.components?.length || 0} Components
                        </span>
                      </td>
                      
                      <td style={{ textAlign: 'right' }}>
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 'var(--space-2)' }}>
                          <button 
                            onClick={() => toggleRow(s.id)} 
                            className="btn-secondary"
                            style={{ padding: '0.35rem 0.75rem', fontSize: '0.75rem' }}
                          >
                            <IconEye width="14" height="14" /> {isExpanded ? 'Hide Components' : 'View Components'}
                          </button>
                          <button 
                            onClick={() => handleEditStructure(s)} 
                            className="btn-secondary"
                            style={{ padding: '0.35rem 0.75rem', fontSize: '0.75rem' }}
                          >
                            Edit
                          </button>
                          <button 
                            onClick={() => handleDelete(s.id)} 
                            className="btn-danger"
                            style={{ padding: '0.35rem 0.75rem', fontSize: '0.75rem' }}
                          >
                            <IconTrash width="14" height="14" /> Delete
                          </button>
                        </div>
                      </td>
                    </tr>

                    {/* EXPANDED COMPONENTS ROW */}
                    {isExpanded && (
                      <tr>
                        <td colSpan={5} style={{ padding: '0', backgroundColor: 'var(--bg-surface-hover)' }}>
                          <div style={{ padding: 'var(--space-4) var(--space-6)', borderBottom: '1px solid var(--border-color)' }}>
                            <h4 style={{ marginBottom: 'var(--space-3)', fontWeight: '600', color: 'var(--text-primary)' }}>Salary Components</h4>
                            <div className="table-container" style={{ marginBottom: '0', boxShadow: 'none' }}>
                              <table className="data-table">
                                <thead>
                                  <tr>
                                    <th>Component</th>
                                    <th>Type</th>
                                    <th>Calculation</th>
                                    <th style={{ textAlign: 'right' }}>Amount</th>
                                  </tr>
                                </thead>
                                <tbody>
                                  {s.components?.length > 0 ? (
                                    s.components.map(c => {
                                      let displayAmount = '';
                                      if (c.calculation_type === 'percentage') {
                                        const calculated = (parseFloat(c.amount) / 100) * totals.basicAmount;
                                        displayAmount = `₹${calculated.toLocaleString('en-IN', { minimumFractionDigits: 2 })} (est)`;
                                      } else {
                                        displayAmount = `₹${parseFloat(c.amount).toLocaleString('en-IN', { minimumFractionDigits: 2 })}`;
                                      }

                                      return (
                                        <tr key={c.id}>
                                          <td style={{ fontWeight: '500' }}>{c.name}</td>
                                          <td>
                                            <span className={`badge ${c.type === 'Earning' ? 'badge-success' : 'badge-danger'}`}>
                                              {c.type}
                                            </span>
                                          </td>
                                          <td style={{ color: 'var(--text-secondary)' }}>
                                            {c.calculation_type === 'percentage' 
                                              ? `${parseFloat(c.amount)}% of ${c.percentage_basis || 'Basic'}`
                                              : 'Fixed'}
                                          </td>
                                          <td style={{ textAlign: 'right', fontWeight: '500' }}>
                                            {displayAmount}
                                          </td>
                                        </tr>
                                      );
                                    })
                                  ) : (
                                    <tr>
                                      <td colSpan={4} style={{ textAlign: 'center', color: 'var(--text-muted)' }}>
                                        No components configured.
                                      </td>
                                    </tr>
                                  )}
                                </tbody>
                              </table>
                            </div>
                            
                            {/* TOTALS PANEL */}
                            {s.components?.length > 0 && (
                              <div style={{ 
                                display: 'flex', 
                                justifyContent: 'flex-end', 
                                gap: 'var(--space-6)', 
                                marginTop: 'var(--space-4)', 
                                padding: 'var(--space-3)',
                                backgroundColor: 'white',
                                border: '1px solid var(--border-color)',
                                borderRadius: 'var(--radius-md)'
                              }}>
                                <div>
                                  <span style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>Total Earnings: </span>
                                  <span style={{ fontWeight: '600', color: '#16a34a' }}>
                                    ₹{totals.earnings.toLocaleString('en-IN', { minimumFractionDigits: 2 })}
                                  </span>
                                </div>
                                <div>
                                  <span style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>Total Deductions: </span>
                                  <span style={{ fontWeight: '600', color: '#ef4444' }}>
                                    ₹{totals.deductions.toLocaleString('en-IN', { minimumFractionDigits: 2 })}
                                  </span>
                                </div>
                                <div>
                                  <span style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>Estimated Net: </span>
                                  <span style={{ fontWeight: '700', color: 'var(--text-primary)' }}>
                                    ₹{totals.net.toLocaleString('en-IN', { minimumFractionDigits: 2 })}
                                  </span>
                                </div>
                              </div>
                            )}
                          </div>
                        </td>
                      </tr>
                    )}
                  </React.Fragment>
                );
              })}
            </tbody>
          </table>
        )}
      </div>

      {/* Full-Screen Add / Edit Structure Modal */}
      {showModal && (
        <div className="modal-overlay" style={{ padding: 0 }}>
          <div
            className="modal-card"
            data-testid="salary-structure-fullscreen-modal"
            style={{
              width: '100vw',
              maxWidth: '100vw',
              height: '100vh',
              maxHeight: '100vh',
              borderRadius: 0,
              margin: 0,
              display: 'flex',
              flexDirection: 'column',
              overflow: 'hidden'
            }}
          >
            <div className="modal-header" style={{ flexShrink: 0 }}>
              <h3>{editingId ? 'Edit Salary Structure' : 'Add Salary Structure'}</h3>
              <button onClick={handleCloseModal} style={{ background: 'none', border: 'none', cursor: 'pointer', color: 'var(--text-secondary)' }}>
                <IconX width="20" height="20" />
              </button>
            </div>
            <div className="modal-body" style={{ flex: 1, overflowY: 'auto', overflowX: 'hidden' }}>
              <AlertBanner
                type="error"
                message={formError}
                onClose={() => setFormError(null)}
              />
              <form onSubmit={handleSubmit} id="add-structure-form">
                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(240px, 1fr))', gap: 'var(--space-4)', marginBottom: 'var(--space-4)' }}>
                  <div className="filter-group" ref={employeeSelectorRef} style={{ position: 'relative' }}>
                    <label className="filter-label">Employee *</label>
                    {editingId ? (
                      <input
                        type="text"
                        className="filter-input"
                        value={selectedEmployee ? formatEmployeeLabel(selectedEmployee) : employeeSearch}
                        disabled
                        readOnly
                        style={{ backgroundColor: 'var(--bg-surface-hover)', cursor: 'not-allowed' }}
                      />
                    ) : (
                      <>
                        <div style={{ position: 'relative' }}>
                          <input
                            type="text"
                            className="filter-input"
                            placeholder="Search by employee name or code..."
                            value={employeeSearch}
                            onFocus={() => setEmployeeDropdownOpen(true)}
                            onChange={(e) => {
                              const val = e.target.value;
                              setEmployeeSearch(val);
                              setEmployeeDropdownOpen(true);
                              if (formData.employee_id) {
                                setFormData((prev) => ({ ...prev, employee_id: '' }));
                              }
                            }}
                            style={{ paddingRight: '2rem', width: '100%' }}
                            aria-label="Search Employee"
                          />
                          <IconSearch
                            width="15"
                            height="15"
                            style={{ position: 'absolute', right: '10px', top: '50%', transform: 'translateY(-50%)', color: 'var(--text-muted)', pointerEvents: 'none' }}
                          />
                        </div>
                        {employeeDropdownOpen && (
                          <div
                            role="listbox"
                            aria-label="Employee Search Results"
                            style={{
                              position: 'absolute',
                              top: '100%',
                              left: 0,
                              right: 0,
                              zIndex: 50,
                              backgroundColor: '#FFFFFF',
                              border: '1px solid var(--border-color, #DCE6EC)',
                              borderRadius: '8px',
                              boxShadow: '0 8px 20px rgba(18, 52, 90, 0.14)',
                              maxHeight: '220px',
                              overflowY: 'auto',
                              marginTop: '4px'
                            }}
                          >
                            {filteredEmployees.length === 0 ? (
                              <div style={{ padding: '0.6rem 0.75rem', fontSize: '0.85rem', color: 'var(--text-muted)' }}>
                                No matching employees found.
                              </div>
                            ) : (
                              filteredEmployees.map((emp) => {
                                const isSelected = String(emp.id) === String(formData.employee_id);
                                return (
                                  <button
                                    key={emp.id}
                                    type="button"
                                    role="option"
                                    aria-selected={isSelected}
                                    onClick={() => handleSelectEmployee(emp)}
                                    style={{
                                      display: 'block',
                                      width: '100%',
                                      textAlign: 'left',
                                      padding: '0.55rem 0.75rem',
                                      border: 'none',
                                      background: isSelected ? '#ECFDF5' : 'transparent',
                                      color: 'var(--text-primary)',
                                      cursor: 'pointer',
                                      fontSize: '0.875rem',
                                      fontWeight: isSelected ? '600' : '400'
                                    }}
                                  >
                                    {formatEmployeeLabel(emp)}
                                  </button>
                                );
                              })
                            )}
                          </div>
                        )}
                      </>
                    )}
                  </div>
                  <div className="filter-group">
                    <label className="filter-label">Effective From *</label>
                    <input 
                      type="date" 
                      className="filter-input"
                      value={formData.effective_from}
                      onChange={(e) => setFormData({...formData, effective_from: e.target.value})}
                      required
                    />
                  </div>
                  <div className="filter-group">
                    <label className="filter-label">Status</label>
                    <CustomSelect 
                      className="filter-select"
                      value={formData.status}
                      onChange={(e) => setFormData({...formData, status: e.target.value})}
                    >
                      <option value="Active">Active</option>
                      <option value="Inactive">Inactive</option>
                    </CustomSelect>
                  </div>
                </div>

                {/* Employee Information Auto-Population */}
                {selectedEmployee && (
                  <div
                    data-testid="employee-info-panel"
                    style={{
                      marginBottom: 'var(--space-6)',
                      padding: 'var(--space-4)',
                      backgroundColor: 'var(--bg-surface-hover)',
                      border: '1px solid var(--border-color)',
                      borderRadius: 'var(--radius-md)'
                    }}
                  >
                    <h4 style={{ fontWeight: '600', color: 'var(--text-primary)', marginBottom: 'var(--space-3)', fontSize: '0.95rem' }}>
                      Employee Information
                    </h4>
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 'var(--space-4)' }}>
                      <div>
                        <div style={{ fontSize: '0.75rem', color: 'var(--text-secondary)' }}>Date of Joining</div>
                        <div style={{ fontWeight: '500', color: 'var(--text-primary)' }}>{formatJoiningDate(selectedEmployee.date_of_joining)}</div>
                      </div>
                      <div>
                        <div style={{ fontSize: '0.75rem', color: 'var(--text-secondary)' }}>Department</div>
                        <div style={{ fontWeight: '500', color: 'var(--text-primary)' }}>{selectedEmployee.department?.name || '—'}</div>
                      </div>
                      <div>
                        <div style={{ fontSize: '0.75rem', color: 'var(--text-secondary)' }}>Designation</div>
                        <div style={{ fontWeight: '500', color: 'var(--text-primary)' }}>{selectedEmployee.designation?.title || selectedEmployee.designation?.name || '—'}</div>
                      </div>
                      <div>
                        <div style={{ fontSize: '0.75rem', color: 'var(--text-secondary)' }}>Employee Code</div>
                        <div style={{ fontWeight: '500', color: 'var(--text-primary)' }}>{selectedEmployee.employee_code || '—'}</div>
                      </div>
                      <div>
                        <div style={{ fontSize: '0.75rem', color: 'var(--text-secondary)' }}>Reporting Manager</div>
                        <div style={{ fontWeight: '500', color: 'var(--text-primary)' }}>
                          {selectedEmployee.manager ? formatEmployeeLabel(selectedEmployee.manager) : '—'}
                        </div>
                      </div>
                    </div>
                  </div>
                )}

                <div style={{ marginBottom: 'var(--space-4)', display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                  <h4 style={{ fontWeight: '600', color: 'var(--text-primary)' }}>Salary Components</h4>
                  <button type="button" onClick={handleAddComponent} className="btn-secondary" style={{ padding: '0.25rem 0.75rem' }}>
                    <IconPlus width="14" height="14" /> Add Component
                  </button>
                </div>

                <div className="table-container" style={{ marginBottom: 'var(--space-4)', overflowX: 'auto' }}>
                  <table className="data-table">
                    <thead>
                      <tr>
                        <th>Components</th>
                        <th>Type</th>
                        <th>Calculation</th>
                        <th>Amount/Percentage</th>
                        <th></th>
                      </tr>
                    </thead>
                    <tbody>
                      {formData.components.map((c, idx) => (
                        <tr key={c.id}>
                          <td>
                            <input 
                              type="text" 
                              className="filter-input" 
                              placeholder="e.g. Basic"
                              value={c.name}
                              onChange={(e) => handleComponentChange(c.id, 'name', e.target.value)}
                              required
                            />
                          </td>
                          <td>
                            <CustomSelect 
                              className="filter-select"
                              value={c.type}
                              onChange={(e) => handleComponentChange(c.id, 'type', e.target.value)}
                            >
                              <option value="Earning">Earning</option>
                              <option value="Deduction">Deduction</option>
                            </CustomSelect>
                          </td>
                          <td>
                            <CustomSelect 
                              className="filter-select"
                              value={c.calculation_type}
                              onChange={(e) => handleComponentChange(c.id, 'calculation_type', e.target.value)}
                            >
                              <option value="fixed">Fixed</option>
                              <option value="percentage">Percentage (of Basic)</option>
                            </CustomSelect>
                          </td>
                          <td>
                            <input 
                              type="number" 
                              step="0.01"
                              className="filter-input" 
                              placeholder={c.calculation_type === 'percentage' ? '%' : '₹'}
                              value={c.amount}
                              onChange={(e) => handleComponentChange(c.id, 'amount', e.target.value)}
                              required
                            />
                          </td>
                          <td style={{ textAlign: 'right' }}>
                            <button 
                              type="button" 
                              onClick={() => handleRemoveComponent(c.id)} 
                              className="btn-danger"
                              style={{ padding: '0.4rem' }}
                              disabled={formData.components.length === 1}
                              title={formData.components.length === 1 ? 'At least one component is required' : 'Remove Component'}
                            >
                              <IconTrash width="14" height="14" />
                            </button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>

                <div style={{ 
                  display: 'flex', 
                  justifyContent: 'flex-end', 
                  gap: 'var(--space-6)', 
                  padding: 'var(--space-3)',
                  backgroundColor: 'var(--bg-surface-hover)',
                  border: '1px solid var(--border-color)',
                  borderRadius: 'var(--radius-md)'
                }}>
                  <div>
                    <span style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>Total Earnings: </span>
                    <span style={{ fontWeight: '600', color: '#16a34a' }}>
                      ₹{formTotals.earnings.toLocaleString('en-IN', { minimumFractionDigits: 2 })}
                    </span>
                  </div>
                  <div>
                    <span style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>Total Deductions: </span>
                    <span style={{ fontWeight: '600', color: '#ef4444' }}>
                      ₹{formTotals.deductions.toLocaleString('en-IN', { minimumFractionDigits: 2 })}
                    </span>
                  </div>
                  <div>
                    <span style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>Estimated Net: </span>
                    <span style={{ fontWeight: '700', color: 'var(--text-primary)' }}>
                      ₹{formTotals.net.toLocaleString('en-IN', { minimumFractionDigits: 2 })}
                    </span>
                  </div>
                </div>
              </form>
            </div>
            <div className="modal-footer" style={{ flexShrink: 0 }}>
              <button onClick={handleCloseModal} className="btn-secondary" disabled={saving}>
                Cancel
              </button>
              <button type="submit" form="add-structure-form" className="btn-primary" disabled={saving}>
                {saving ? 'Saving...' : (editingId ? 'Update Structure' : 'Save Structure')}
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
