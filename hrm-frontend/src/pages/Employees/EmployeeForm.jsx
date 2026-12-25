import { useState, useEffect } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { FileSpreadsheet } from 'lucide-react';
import { getEmployee, createEmployee, updateEmployee, getDepartments, getDesignations, getEmployees, getManagerCandidates, changePassword } from '../../services/employeeService';
import { useAuthContext } from '../../context/AuthContext';
import { ROUTES } from '../../constants/routes';
import CustomSelect from '../../components/common/CustomSelect';
import AlertBanner from '../../components/common/AlertBanner';
import BulkEmployeeImportModal from './BulkEmployeeImportModal';

export default function EmployeeForm() {
  const navigate = useNavigate();
  const { id } = useParams();
  const isEdit = Boolean(id);
  const { hasRole } = useAuthContext();

  const [loading, setLoading] = useState(isEdit);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState('');
  const [currentEmployee, setCurrentEmployee] = useState(null);

  const [departments, setDepartments] = useState([]);
  const [designations, setDesignations] = useState([]);
  const [managerOptions, setManagerOptions] = useState([]);

  const [createCredentials, setCreateCredentials] = useState(false);
  const [password, setPassword] = useState('');
  const [passwordConfirmation, setPasswordConfirmation] = useState('');
  const [credRole, setCredRole] = useState('Employee');

  const [showChangePasswordModal, setShowChangePasswordModal] = useState(false);
  const [showBulkImportModal, setShowBulkImportModal] = useState(false);
  const [changePasswordVal, setChangePasswordVal] = useState('');
  const [changePasswordConfirmVal, setChangePasswordConfirmVal] = useState('');
  const [changePasswordSubmitting, setChangePasswordSubmitting] = useState(false);
  const [changePasswordError, setChangePasswordError] = useState('');
  const [changePasswordSuccess, setChangePasswordSuccess] = useState('');

  const [formData, setFormData] = useState({
    employee_code: '',
    first_name: '',
    last_name: '',
    email: '',
    phone: '',
    mobile_test_id: '',
    date_of_birth: '',
    gender: '',
    date_of_joining: '',
    department_id: '',
    designation_id: '',
    job_level: 'Mid-Level',
    grade: '',
    manager_id: '',
    employment_type: 'Full-time',
    employment_status: 'Active',
    work_location: 'Headquarters',
    business_unit: '',
    work_shift: 'Day Shift (9 AM - 5 PM)',
    address: '',
    city: '',
    state: '',
    country: '',
    postal_code: '',
    emergency_contact_name: '',
    emergency_contact_relationship: '',
    emergency_contact_phone: '',
    demo_uan: '',
    pf_member: '',
    pf_contribution_basis: '',
    esi_member: '',
    gratuity_eligible: '',
    demo_pan: '',
    masked_aadhaar: '',
    masked_bank_account: '',
    demo_ifsc: '',
  });

  useEffect(() => {
    const controller = new AbortController();

    const fetchInitData = async () => {
      try {
        const [depts, desigs, candRes] = await Promise.all([
          getDepartments({ signal: controller.signal }),
          getDesignations({ signal: controller.signal }),
          getManagerCandidates(isEdit ? id : 'new', { signal: controller.signal }).catch(() =>
            getEmployees({ per_page: 100 }, { signal: controller.signal })
          )
        ]);
        setDepartments(depts);
        setDesignations(desigs);

        // Populate manager choices excluding self
        const candidates = candRes?.data || candRes || [];
        setManagerOptions(candidates.filter(e => String(e.id) !== String(id)));

        if (isEdit) {
          const emp = await getEmployee(id, { signal: controller.signal });
          setCurrentEmployee(emp);
          const formatDateForInput = (val) => {
            if (!val) return '';
            const str = String(val);
            return str.includes('T') ? str.split('T')[0] : str.substring(0, 10);
          };
          setFormData({
            employee_code: emp.employee_code || '',
            first_name: emp.first_name || '',
            last_name: emp.last_name || '',
            email: emp.email || '',
            phone: emp.phone || '',
            mobile_test_id: emp.mobile_test_id || '',
            date_of_birth: formatDateForInput(emp.date_of_birth),
            gender: emp.gender || '',
            date_of_joining: formatDateForInput(emp.date_of_joining),
            department_id: emp.department_id || '',
            designation_id: emp.designation_id || '',
            job_level: emp.job_level || 'Mid-Level',
            grade: emp.grade || '',
            manager_id: emp.manager_id || '',
            employment_type: emp.employment_type || 'Full-time',
            employment_status: emp.employment_status || 'Active',
            work_location: emp.work_location || 'Headquarters',
            business_unit: emp.business_unit || '',
            work_shift: emp.work_shift || 'Day Shift (9 AM - 5 PM)',
            address: emp.address || '',
            city: emp.city || '',
            state: emp.state || '',
            country: emp.country || '',
            postal_code: emp.postal_code || '',
            emergency_contact_name: emp.emergency_contact_name || '',
            emergency_contact_relationship: emp.emergency_contact_relationship || '',
            emergency_contact_phone: emp.emergency_contact_phone || '',
            demo_uan: emp.demo_uan || '',
            pf_member: emp.pf_member || '',
            pf_contribution_basis: emp.pf_contribution_basis || '',
            esi_member: emp.esi_member || '',
            gratuity_eligible: emp.gratuity_eligible || '',
            demo_pan: emp.demo_pan || '',
            masked_aadhaar: emp.masked_aadhaar || '',
            masked_bank_account: emp.masked_bank_account || '',
            demo_ifsc: emp.demo_ifsc || '',
          });
        }
      } catch (err) {
        if (err.name !== 'CanceledError') {
          console.error(err);
          setError('Failed to load form data.');
        }
      } finally {
        setLoading(false);
      }
    };

    fetchInitData();
    return () => { controller.abort(); };
  }, [id, isEdit]);

  const handleChangePasswordSubmit = async (e) => {
    e.preventDefault();
    setChangePasswordSubmitting(true);
    setChangePasswordError('');

    if (changePasswordVal !== changePasswordConfirmVal) {
      setChangePasswordError('Passwords do not match.');
      setChangePasswordSubmitting(false);
      return;
    }

    if (changePasswordVal.length < 8) {
      setChangePasswordError('Password must be at least 8 characters long.');
      setChangePasswordSubmitting(false);
      return;
    }

    try {
      await changePassword(id, {
        password: changePasswordVal,
        password_confirmation: changePasswordConfirmVal,
      });
      setChangePasswordSuccess('Employee password changed successfully and active sessions were revoked.');
      setShowChangePasswordModal(false);
      setChangePasswordVal('');
      setChangePasswordConfirmVal('');
    } catch (err) {
      if (err.response?.data?.errors) {
        const firstErr = Object.values(err.response.data.errors)[0][0];
        setChangePasswordError(firstErr);
      } else {
        setChangePasswordError(err.response?.data?.message || 'Failed to change password.');
      }
    } finally {
      setChangePasswordSubmitting(false);
    }
  };

  const handleChange = (e) => {
    const { name, value } = e.target;
    setFormData(prev => ({ ...prev, [name]: value }));
  };

  const handleSubmit = async (e) => {
    e.preventDefault();
    setSubmitting(true);
    setError('');

    try {
      if (isEdit) {
        await updateEmployee(id, formData);
      } else {
        const payload = { ...formData };
        if ((hasRole('Super Admin') || hasRole('HR Admin')) && createCredentials) {
          if (password !== passwordConfirmation) {
            setError('Passwords do not match.');
            setSubmitting(false);
            return;
          }
          if (password.length < 8) {
            setError('Password must be at least 8 characters long.');
            setSubmitting(false);
            return;
          }
          payload.create_credentials = true;
          payload.password = password;
          payload.password_confirmation = passwordConfirmation;
          payload.role = credRole;
        }
        await createEmployee(payload);
      }
      navigate(ROUTES.EMPLOYEES);
    } catch (err) {
      if (err.response?.data?.errors) {
        const firstError = Object.values(err.response.data.errors)[0][0];
        setError(firstError);
      } else {
        setError(err.response?.data?.message || 'An unexpected error occurred while saving.');
      }
    } finally {
      setSubmitting(false);
    }
  };

  if (loading) return <div style={{ padding: '2rem', textAlign: 'center' }}>Loading employee form...</div>;

  return (
    <div className="employee-form-page">
      <div className="page-header" style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: '0.75rem' }}>
        <h1 className="page-title">{isEdit ? 'Edit Employee Profile' : 'Add New Employee'}</h1>
        {!isEdit && (hasRole('Super Admin') || hasRole('HR Admin') || hasRole('HR Executive')) && (
          <button
            type="button"
            className="btn-secondary"
            onClick={() => setShowBulkImportModal(true)}
            style={{ display: 'inline-flex', alignItems: 'center', gap: '0.5rem', backgroundColor: '#0FA6A6', color: '#FFFFFF', border: 'none' }}
          >
            <FileSpreadsheet size={18} />
            Add Excel Sheet
          </button>
        )}
      </div>

      <AlertBanner
        type="error"
        message={error}
        onClose={() => setError('')}
      />
      <AlertBanner
        type="success"
        message={changePasswordSuccess}
        onClose={() => setChangePasswordSuccess('')}
      />

      <div className="form-container">
        <form onSubmit={handleSubmit}>

          {/* Section 1: Basic Information */}
          <h3 style={{ fontSize: '1rem', fontWeight: 600, marginBottom: '1rem', borderBottom: '1px solid var(--border-color)', paddingBottom: '0.5rem' }}>1. Basic Information</h3>
          <div className="form-grid">
            <div className="form-group">
              <label className="form-label">Employee ID / Code</label>
              <input
                type="text"
                name="employee_code"
                className="form-input"
                value={formData.employee_code}
                onChange={handleChange}
                placeholder={isEdit ? "e.g. EMP-001" : "e.g. BSH-001 (or leave blank)"}
              />
            </div>
            <div className="form-group">
              <label className="form-label">Full Name (Auto-generated)</label>
              <input
                type="text"
                className="form-input"
                value={`${formData.first_name} ${formData.last_name}`.trim()}
                readOnly
                placeholder="Generated from First & Last Name"
                style={{ backgroundColor: 'var(--bg-surface-hover, #F4F8FA)', color: 'var(--text-secondary)' }}
              />
            </div>
            <div className="form-group">
              <label className="form-label">First Name *</label>
              <input type="text" name="first_name" className="form-input" value={formData.first_name} onChange={handleChange} required />
            </div>
            <div className="form-group">
              <label className="form-label">Last Name *</label>
              <input type="text" name="last_name" className="form-input" value={formData.last_name} onChange={handleChange} required />
            </div>

            <div className="form-group">
              <label className="form-label">Work Email *</label>
              <input type="email" name="email" className="form-input" value={formData.email} onChange={handleChange} required />
            </div>
            <div className="form-group">
              <label className="form-label">Phone Number</label>
              <input type="text" name="phone" className="form-input" maxLength={20} value={formData.phone} onChange={handleChange} />
            </div>

            <div className="form-group">
              <label className="form-label">Mobile Test ID</label>
              <input type="text" name="mobile_test_id" className="form-input" placeholder="e.g. TST-MOB-001" value={formData.mobile_test_id} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">Date of Birth</label>
              <input type="date" name="date_of_birth" className="form-input" value={formData.date_of_birth} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">Gender</label>
              <CustomSelect name="gender" className="form-select" value={formData.gender} onChange={handleChange}>
                <option value="">Select Gender</option>
                <option value="Male">Male</option>
                <option value="Female">Female</option>
                <option value="Other">Other</option>
              </CustomSelect>
            </div>
          </div>

          {/* Section: Account Management (Super Admin & HR Admin, Existing Linked Employee) */}
          {isEdit && (hasRole('Super Admin') || hasRole('HR Admin')) && currentEmployee?.user_id && (
            <>
              <h3 style={{ fontSize: '1rem', fontWeight: 600, margin: '1.5rem 0 1rem 0', borderBottom: '1px solid var(--border-color)', paddingBottom: '0.5rem' }}>Account Management</h3>
              <div className="form-grid">
                <div className="form-group full-width" style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: '1rem', backgroundColor: 'var(--bg-surface-hover, #f9fafb)', padding: '1rem', borderRadius: 'var(--radius-md)', border: '1px solid var(--border-color)' }}>
                  <div>
                    <span style={{ fontWeight: 600, display: 'block', marginBottom: '0.25rem', color: '#0FA6A6' }}>
                      ✓ Login Account Linked
                    </span>
                    <span style={{ fontSize: '0.875rem', color: 'var(--text-secondary)' }}>
                      User Email: {currentEmployee.user?.email || formData.email}
                    </span>
                  </div>
                  <button
                    type="button"
                    className="btn-secondary"
                    onClick={() => {
                      setShowChangePasswordModal(true);
                      setChangePasswordError('');
                      setChangePasswordVal('');
                      setChangePasswordConfirmVal('');
                    }}
                  >
                    Change Password
                  </button>
                </div>
              </div>
            </>
          )}

          {/* Section: Login Credentials (Super Admin & HR Admin, New Employees Only) */}
          {!isEdit && (hasRole('Super Admin') || hasRole('HR Admin')) && (
            <>
              <h3 style={{ fontSize: '1rem', fontWeight: 600, margin: '1.5rem 0 1rem 0', borderBottom: '1px solid var(--border-color)', paddingBottom: '0.5rem' }}>Login Credentials</h3>
              <div className="form-grid">
                <div className="form-group full-width" style={{ display: 'flex', alignItems: 'center', gap: '0.75rem', marginBottom: createCredentials ? '1rem' : 0 }}>
                  <input
                    type="checkbox"
                    id="create_credentials"
                    checked={createCredentials}
                    onChange={(e) => setCreateCredentials(e.target.checked)}
                    style={{ width: '1.1rem', height: '1.1rem', cursor: 'pointer' }}
                  />
                  <label htmlFor="create_credentials" style={{ fontWeight: 500, cursor: 'pointer' }}>
                    Create User Login Account for this Employee
                  </label>
                </div>

                {createCredentials && (
                  <>
                    <div className="form-group full-width">
                      <label className="form-label">RBAC Role *</label>
                      <CustomSelect
                        name="cred_role"
                        className="form-select"
                        value={credRole}
                        onChange={(e) => setCredRole(e.target.value)}
                      >
                        <option value="Employee">Employee</option>
                        <option value="Manager">Manager</option>
                        <option value="HR Executive">HR Executive</option>
                        <option value="HR Admin">HR Admin</option>
                        <option value="Finance/Payroll Admin">Finance/Payroll Admin</option>
                        {hasRole('Super Admin') && (
                          <option value="Super Admin">Super Admin</option>
                        )}
                      </CustomSelect>
                      <p style={{ fontSize: '0.8rem', color: 'var(--text-secondary, #6b7280)', marginTop: '0.25rem' }}>
                        {hasRole('Super Admin')
                          ? 'Select the RBAC system access role for this user account.'
                          : 'Select role (Note: Super Admin role can only be assigned by Super Admin).'}
                      </p>
                    </div>

                    <div className="form-group">
                      <label className="form-label">Password *</label>
                      <input
                        type="password"
                        name="password"
                        className="form-input"
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        required={createCredentials}
                        minLength={8}
                        placeholder="Min 8 characters"
                      />
                    </div>
                    <div className="form-group">
                      <label className="form-label">Confirm Password *</label>
                      <input
                        type="password"
                        name="password_confirmation"
                        className="form-input"
                        value={passwordConfirmation}
                        onChange={(e) => setPasswordConfirmation(e.target.value)}
                        required={createCredentials}
                        minLength={8}
                        placeholder="Re-enter password"
                      />
                    </div>
                  </>
                )}
              </div>
            </>
          )}

          {/* Section 3: Job & Employment Details */}
          <h3 style={{ fontSize: '1rem', fontWeight: 600, margin: '1.5rem 0 1rem 0', borderBottom: '1px solid var(--border-color)', paddingBottom: '0.5rem' }}>3. Job &amp; Employment Details</h3>
          <div className="form-grid">
            <div className="form-group">
              <label className="form-label">Date of Joining *</label>
              <input type="date" name="date_of_joining" className="form-input" value={formData.date_of_joining} onChange={handleChange} required />
            </div>

            <div className="form-group">
              <label className="form-label">Employment Status</label>
              <CustomSelect name="employment_status" className="form-select" value={formData.employment_status} onChange={handleChange}>
                <option value="Active">Active</option>
                <option value="Inactive">Inactive</option>
                <option value="Probation">Probation</option>
                <option value="On Leave">On Leave</option>
                <option value="Terminated">Terminated</option>
              </CustomSelect>
            </div>

            <div className="form-group">
              <label className="form-label">Employment Type</label>
              <CustomSelect name="employment_type" className="form-select" value={formData.employment_type} onChange={handleChange}>
                <option value="Full-time">Full-time</option>
                <option value="Part-time">Part-time</option>
                <option value="Contract">Contract</option>
                <option value="Intern">Intern</option>
              </CustomSelect>
            </div>

            <div className="form-group">
              <label className="form-label">Job Level</label>
              <CustomSelect name="job_level" className="form-select" value={formData.job_level} onChange={handleChange}>
                <option value="Junior">Junior</option>
                <option value="Mid-Level">Mid-Level</option>
                <option value="Senior">Senior</option>
                <option value="Lead">Lead</option>
                <option value="Executive">Executive</option>
              </CustomSelect>
            </div>

            <div className="form-group">
              <label className="form-label">Grade</label>
              <input type="text" name="grade" className="form-input" placeholder="e.g. G1, G2, G3" value={formData.grade} onChange={handleChange} />
            </div>

            <div className="form-group">
              <label className="form-label">Work Shift</label>
              <input type="text" name="work_shift" className="form-input" placeholder="e.g. Day Shift (9 AM - 5 PM)" value={formData.work_shift} onChange={handleChange} />
            </div>
          </div>

          {/* Section 4: Business Unit & Organization Details */}
          <h3 style={{ fontSize: '1rem', fontWeight: 600, margin: '1.5rem 0 1rem 0', borderBottom: '1px solid var(--border-color)', paddingBottom: '0.5rem' }}>4. Business Unit &amp; Organization Details</h3>
          <div className="form-grid">
            <div className="form-group">
              <label className="form-label">Business Unit</label>
              <input type="text" name="business_unit" className="form-input" placeholder="e.g. Residential Sales, Corporate HR" value={formData.business_unit} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">Work Location</label>
              <input type="text" name="work_location" className="form-input" placeholder="e.g. Headquarters, Chennai, Remote" value={formData.work_location} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">Department</label>
              <CustomSelect name="department_id" className="form-select" value={formData.department_id} onChange={handleChange}>
                <option value="">Select Department</option>
                {departments.map(d => <option key={d.id} value={d.id}>{d.name}</option>)}
              </CustomSelect>
            </div>
            <div className="form-group">
              <label className="form-label">Designation</label>
              <CustomSelect name="designation_id" className="form-select" value={formData.designation_id} onChange={handleChange}>
                <option value="">Select Designation</option>
                {designations.map(d => <option key={d.id} value={d.id}>{d.title}</option>)}
              </CustomSelect>
            </div>
          </div>

          {/* Section 5: Reporting Structure */}
          <h3 style={{ fontSize: '1rem', fontWeight: 600, margin: '1.5rem 0 1rem 0', borderBottom: '1px solid var(--border-color)', paddingBottom: '0.5rem' }}>5. Reporting Structure</h3>
          <div className="form-grid">
            <div className="form-group full-width">
              <label className="form-label">Reporting Manager (Manager ID)</label>
              <CustomSelect name="manager_id" className="form-select" value={formData.manager_id} onChange={handleChange}>
                <option value="">No Manager (Top Level)</option>
                {managerOptions.map(m => (
                  <option key={m.id} value={m.id}>
                    {m.first_name} {m.last_name} ({m.employee_code})
                  </option>
                ))}
              </CustomSelect>
            </div>
          </div>

          {/* Section 6: Statutory & Benefits Information */}
          <h3 style={{ fontSize: '1rem', fontWeight: 600, margin: '1.5rem 0 1rem 0', borderBottom: '1px solid var(--border-color)', paddingBottom: '0.5rem' }}>6. Statutory &amp; Benefits Information</h3>
          <div className="form-grid">
            <div className="form-group">
              <label className="form-label">UAN</label>
              <input type="text" name="demo_uan" className="form-input" placeholder="e.g. 100123456789" value={formData.demo_uan} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">PF Member</label>
              <CustomSelect name="pf_member" className="form-select" value={formData.pf_member} onChange={handleChange}>
                <option value="">Select</option>
                <option value="Yes">Yes</option>
                <option value="No">No</option>
              </CustomSelect>
            </div>
            <div className="form-group">
              <label className="form-label">PF Contribution Basis</label>
              <CustomSelect name="pf_contribution_basis" className="form-select" value={formData.pf_contribution_basis} onChange={handleChange}>
                <option value="">Select Basis</option>
                <option value="Capped">Capped</option>
                <option value="Actual Basic">Actual Basic</option>
              </CustomSelect>
            </div>
            <div className="form-group">
              <label className="form-label">ESI Member</label>
              <CustomSelect name="esi_member" className="form-select" value={formData.esi_member} onChange={handleChange}>
                <option value="">Select</option>
                <option value="Yes">Yes</option>
                <option value="No">No</option>
              </CustomSelect>
            </div>
            <div className="form-group">
              <label className="form-label">Gratuity Eligible</label>
              <CustomSelect name="gratuity_eligible" className="form-select" value={formData.gratuity_eligible} onChange={handleChange}>
                <option value="">Select</option>
                <option value="Yes">Yes</option>
                <option value="No">No</option>
              </CustomSelect>
            </div>
            <div className="form-group">
              <label className="form-label">PAN</label>
              <input type="text" name="demo_pan" className="form-input" placeholder="e.g. ABCDE1234F" value={formData.demo_pan} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">Masked Aadhaar</label>
              <input type="text" name="masked_aadhaar" className="form-input" placeholder="e.g. XXXX-XXXX-1234" value={formData.masked_aadhaar} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">Masked Bank Account</label>
              <input type="text" name="masked_bank_account" className="form-input" placeholder="e.g. XXXX-XXXX-5678" value={formData.masked_bank_account} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">IFSC Code</label>
              <input type="text" name="demo_ifsc" className="form-input" placeholder="e.g. SBIN0001234" value={formData.demo_ifsc} onChange={handleChange} />
            </div>
          </div>

          {/* Section: Address */}
          <h3 style={{ fontSize: '1rem', fontWeight: 600, margin: '1.5rem 0 1rem 0', borderBottom: '1px solid var(--border-color)', paddingBottom: '0.5rem' }}>Address Information</h3>
          <div className="form-grid">
            <div className="form-group full-width">
              <label className="form-label">Street Address</label>
              <input type="text" name="address" className="form-input" value={formData.address} onChange={handleChange} />
            </div>

            <div className="form-group">
              <label className="form-label">City</label>
              <input type="text" name="city" className="form-input" value={formData.city} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">State / Province</label>
              <input type="text" name="state" className="form-input" value={formData.state} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">Country</label>
              <input type="text" name="country" className="form-input" value={formData.country} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">Postal Code</label>
              <input type="text" name="postal_code" className="form-input" value={formData.postal_code} onChange={handleChange} />
            </div>
          </div>

          {/* Section: Emergency Contact */}
          <h3 style={{ fontSize: '1rem', fontWeight: 600, margin: '1.5rem 0 1rem 0', borderBottom: '1px solid var(--border-color)', paddingBottom: '0.5rem' }}>Emergency Contact</h3>
          <div className="form-grid">
            <div className="form-group">
              <label className="form-label">Emergency Contact Name</label>
              <input type="text" name="emergency_contact_name" className="form-input" value={formData.emergency_contact_name} onChange={handleChange} />
            </div>
            <div className="form-group">
              <label className="form-label">Relationship</label>
              <input type="text" name="emergency_contact_relationship" className="form-input" placeholder="e.g. Spouse, Parent, Sibling" value={formData.emergency_contact_relationship} onChange={handleChange} />
            </div>
            <div className="form-group full-width">
              <label className="form-label">Emergency Contact Phone</label>
              <input type="text" name="emergency_contact_phone" className="form-input" value={formData.emergency_contact_phone} onChange={handleChange} />
            </div>
          </div>

          <div className="form-actions">
            <button type="button" className="btn-secondary" onClick={() => navigate(ROUTES.EMPLOYEES)}>Cancel</button>
            <button type="submit" className="btn-primary" disabled={submitting}>
              {submitting ? 'Saving Profile...' : 'Save Employee Profile'}
            </button>
          </div>
        </form>
      </div>

      {/* Modal for Super Admin changing employee password on Edit form */}
      {showChangePasswordModal && (
        <div style={{
          position: 'fixed',
          top: 0, left: 0, right: 0, bottom: 0,
          backgroundColor: 'rgba(0,0,0,0.5)',
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'center',
          zIndex: 1000,
        }}>
          <div style={{
            backgroundColor: 'var(--bg-surface, #ffffff)',
            padding: '1.5rem',
            borderRadius: 'var(--radius-lg, 8px)',
            width: '100%',
            maxWidth: '450px',
            boxShadow: '0 10px 25px rgba(0,0,0,0.2)'
          }}>
            <h3 style={{ fontSize: '1.125rem', fontWeight: 600, marginBottom: '0.5rem' }}>
              Change Employee Password
            </h3>
            <p style={{ fontSize: '0.875rem', color: 'var(--text-secondary)', marginBottom: '1rem' }}>
              Setting a new password for <strong>{formData.first_name} {formData.last_name}</strong> ({currentEmployee?.user?.email || formData.email}). Active sessions will be terminated.
            </p>

            {changePasswordError && (
              <div style={{ color: '#ef4444', backgroundColor: '#fee2e2', padding: '0.5rem 0.75rem', borderRadius: '4px', fontSize: '0.85rem', marginBottom: '1rem' }}>
                {changePasswordError}
              </div>
            )}

            <form onSubmit={handleChangePasswordSubmit}>
              <div className="form-group" style={{ marginBottom: '1rem' }}>
                <label className="form-label">New Password *</label>
                <input
                  type="password"
                  className="form-input"
                  value={changePasswordVal}
                  onChange={(e) => setChangePasswordVal(e.target.value)}
                  required
                  minLength={8}
                  placeholder="Min 8 characters"
                />
              </div>
              <div className="form-group" style={{ marginBottom: '1.5rem' }}>
                <label className="form-label">Confirm New Password *</label>
                <input
                  type="password"
                  className="form-input"
                  value={changePasswordConfirmVal}
                  onChange={(e) => setChangePasswordConfirmVal(e.target.value)}
                  required
                  minLength={8}
                  placeholder="Re-enter new password"
                />
              </div>

              <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '0.5rem' }}>
                <button
                  type="button"
                  className="btn-secondary"
                  onClick={() => setShowChangePasswordModal(false)}
                  disabled={changePasswordSubmitting}
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  className="btn-primary"
                  disabled={changePasswordSubmitting}
                >
                  {changePasswordSubmitting ? 'Updating...' : 'Change Password'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Bulk Employee Import Modal (Super Admin, HR Admin & HR Executive, New Employees Only) */}
      {!isEdit && (hasRole('Super Admin') || hasRole('HR Admin') || hasRole('HR Executive')) && (
        <BulkEmployeeImportModal
          isOpen={showBulkImportModal}
          onClose={(didImport) => {
            setShowBulkImportModal(false);
            if (didImport) {
              navigate(ROUTES.EMPLOYEES);
            }
          }}
        />
      )}
    </div>
  );
}
