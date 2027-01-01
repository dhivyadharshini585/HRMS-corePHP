// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

const mockNotifySuccess = vi.fn();
const mockNotifyError = vi.fn();

vi.mock('../hooks/useNotification', () => ({
  useNotification: () => ({
    success: mockNotifySuccess,
    error: mockNotifyError,
    info: vi.fn(),
  }),
}));

let mockAuthState = {
  user: { id: 1, employee_id: 10, name: 'Test Manager', roles: ['Manager'] },
  hasAnyRole: (roles) => roles.includes('Manager'),
};

vi.mock('../context/AuthContext', () => ({
  AuthContext: React.createContext(null),
  useAuthContext: () => mockAuthState,
}));

const mockGetEligibleOvertimeDays = vi.fn();
const mockGetOvertimeRequests = vi.fn();
const mockSubmitOvertimeRequest = vi.fn();
const mockApproveOvertimeRequest = vi.fn();
const mockRejectOvertimeRequest = vi.fn();
const mockResubmitOvertimeRequest = vi.fn();
const mockRequestOvertimeCorrection = vi.fn();
const mockDecideOvertimeCorrection = vi.fn();
const mockGetOvertimeSettings = vi.fn();
const mockUpdateOvertimeSettings = vi.fn();

vi.mock('../services/overtimeService', () => ({
  getEligibleOvertimeDays: (...args) => mockGetEligibleOvertimeDays(...args),
  getOvertimeRequests: (...args) => mockGetOvertimeRequests(...args),
  submitOvertimeRequest: (...args) => mockSubmitOvertimeRequest(...args),
  approveOvertimeRequest: (...args) => mockApproveOvertimeRequest(...args),
  rejectOvertimeRequest: (...args) => mockRejectOvertimeRequest(...args),
  resubmitOvertimeRequest: (...args) => mockResubmitOvertimeRequest(...args),
  requestOvertimeCorrection: (...args) => mockRequestOvertimeCorrection(...args),
  decideOvertimeCorrection: (...args) => mockDecideOvertimeCorrection(...args),
  getOvertimeSettings: (...args) => mockGetOvertimeSettings(...args),
  updateOvertimeSettings: (...args) => mockUpdateOvertimeSettings(...args),
  sendOvertimeReminders: vi.fn(),
}));

vi.mock('../services/payrollService', () => ({
  getPayrolls: vi.fn().mockResolvedValue({ data: [] }),
  approvePayroll: vi.fn(),
  generatePayslip: vi.fn(),
}));

const mockGetShifts = vi.fn();
const mockAssignToEmployee = vi.fn();
const mockGetRotations = vi.fn();
const mockGetEmployees = vi.fn();

vi.mock('../services/shiftService', () => ({
  default: {
    getShifts: (...args) => mockGetShifts(...args),
    assignToEmployee: (...args) => mockAssignToEmployee(...args),
    getRotations: (...args) => mockGetRotations(...args),
  },
}));

vi.mock('../services/employeeService', () => ({
  getEmployees: (...args) => mockGetEmployees(...args),
}));

import Overtime from '../pages/Overtime';
import PayrollSettings from '../pages/Payroll/PayrollSettings';
import Payroll from '../pages/Payroll';
import Shifts from '../pages/Shifts';
import { AuthContext } from '../context/AuthContext';

describe('Phase C Overtime & PayrollSettings UI', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockGetEligibleOvertimeDays.mockResolvedValue({
      data: {
        data: [
          { attendance_id: 1, overtime_date: '2027-06-01', working_minutes: 527, eligible_minutes: 47, day_type: 'Normal', existing_overtime_id: null },
        ],
      },
    });
    mockGetOvertimeRequests.mockResolvedValue({
      data: {
        data: [
          {
            id: 5,
            employee_id: 22,
            first_name: 'Asha',
            last_name: 'Rao',
            employee_code: 'EMP-00022',
            overtime_date: '2027-06-01',
            day_type: 'Normal',
            calculated_minutes: 47,
            status: 'Pending',
            current_approver_id: 10,
            employee_explanation: 'Release deployment',
            correction_requests: [],
          },
        ],
      },
    });
    mockSubmitOvertimeRequest.mockResolvedValue({ data: { id: 6 } });
    mockAuthState = {
      user: { id: 1, employee_id: 10, name: 'Test Manager', roles: ['Manager'] },
      hasAnyRole: (roles) => roles.includes('Manager'),
    };
    mockApproveOvertimeRequest.mockResolvedValue({ data: { status: 'Manager Approved' } });
    mockRejectOvertimeRequest.mockResolvedValue({ data: { status: 'Rejected' } });
    mockResubmitOvertimeRequest.mockResolvedValue({ data: { status: 'Pending' } });
    mockRequestOvertimeCorrection.mockResolvedValue({ data: { status: 'Pending' } });
    mockDecideOvertimeCorrection.mockResolvedValue({ data: { status: 'Approved' } });
    mockGetOvertimeSettings.mockResolvedValue({ data: { configured: false, data: null } });
    mockUpdateOvertimeSettings.mockResolvedValue({ data: { configured: true } });
    mockGetShifts.mockResolvedValue({ data: [{ id: 1, name: 'Morning Shift', start_time: '09:00:00', end_time: '18:00:00', is_active: 1 }] });
    mockAssignToEmployee.mockResolvedValue({ message: 'Shift assigned successfully' });
    mockGetRotations.mockResolvedValue({ data: [] });
    mockGetEmployees.mockResolvedValue({ data: [] });
  });

  afterEach(() => {
    cleanup();
  });

  it('submits daily overtime from eligible attendance dates and allows manager approval', async () => {
    render(
      <MemoryRouter>
        <Overtime />
      </MemoryRouter>
    );

    await waitFor(() => expect(screen.getByText('47 mins')).toBeTruthy());

    fireEvent.change(screen.getByLabelText('Eligible Overtime Date'), { target: { value: '2027-06-01' } });
    fireEvent.change(screen.getByLabelText('Overtime Explanation'), { target: { value: 'Production patch' } });
    fireEvent.click(screen.getByText('Submit Overtime'));

    await waitFor(() => {
      expect(mockSubmitOvertimeRequest).toHaveBeenCalledWith({
        overtime_date: '2027-06-01',
        employee_explanation: 'Production patch',
      });
    });

    fireEvent.click(screen.getByText('Approve'));
    await waitFor(() => expect(mockApproveOvertimeRequest).toHaveBeenCalledWith(5));
  });

  it('shows unconfigured warning in PayrollSettings and saves overtime configuration', async () => {
    render(
      <MemoryRouter>
        <PayrollSettings />
      </MemoryRouter>
    );

    await waitFor(() => {
      expect(screen.getByText(/Overtime settings are not yet configured/i)).toBeTruthy();
    });

    fireEvent.click(screen.getByText('Save Overtime Settings'));
    await waitFor(() => expect(mockUpdateOvertimeSettings).toHaveBeenCalled());
  });

  it('supports HR Admin final approval, reject, resubmit, and correction workflows', async () => {
    mockAuthState = {
      user: { id: 2, employee_id: 20, name: 'HR Admin', roles: ['HR Admin'] },
      hasAnyRole: (roles) => roles.includes('HR Admin'),
    };
    mockGetEligibleOvertimeDays.mockResolvedValue({ data: { data: [] } });
    mockGetOvertimeRequests.mockResolvedValue({
      data: {
        data: [
          {
            id: 11,
            employee_id: 99,
            first_name: 'Dev',
            last_name: 'User',
            overtime_date: '2027-06-05',
            day_type: 'Normal',
            calculated_minutes: 60,
            status: 'Manager Approved',
            current_approver_id: 20,
            employee_explanation: 'Deploy',
            correction_requests: [
              { id: 31, original_minutes: 60, proposed_minutes: 90, status: 'Pending', current_approver_id: 20 },
            ],
          },
          {
            id: 12,
            employee_id: 20,
            first_name: 'HR',
            last_name: 'Admin',
            overtime_date: '2027-06-06',
            day_type: 'Normal',
            calculated_minutes: 45,
            status: 'Rejected',
            current_approver_id: null,
            employee_explanation: 'Old reason',
            rejection_reason: 'Clarify',
            correction_requests: [],
          },
        ],
      },
    });

    render(
      <MemoryRouter>
        <Overtime />
      </MemoryRouter>
    );

    await waitFor(() => expect(screen.getByText('60 mins')).toBeTruthy());

    fireEvent.click(screen.getByText('Approve'));
    await waitFor(() => expect(mockApproveOvertimeRequest).toHaveBeenCalledWith(11));

    fireEvent.click(screen.getByText('Accept'));
    await waitFor(() => expect(mockDecideOvertimeCorrection).toHaveBeenCalledWith(31, { decision: 'Approved', remarks: 'Approved' }));

    fireEvent.click(screen.getAllByText('Reject')[0]);
    fireEvent.change(document.querySelector('.modal-card textarea'), { target: { value: 'Insufficient proof' } });
    fireEvent.click(screen.getByText('Submit'));
    await waitFor(() => expect(mockRejectOvertimeRequest).toHaveBeenCalledWith(11, 'Insufficient proof'));

    fireEvent.click(screen.getByText('Resubmit'));
    fireEvent.change(document.querySelector('.modal-card textarea'), { target: { value: 'Updated proof' } });
    fireEvent.click(screen.getByText('Submit'));
    await waitFor(() => expect(mockResubmitOvertimeRequest).toHaveBeenCalledWith(12, 'Updated proof'));

    fireEvent.click(screen.getAllByText('Request Correction')[0]);
    fireEvent.change(document.querySelector('.modal-card input[type="number"]'), { target: { value: '75' } });
    fireEvent.change(document.querySelector('.modal-card textarea'), { target: { value: 'Missed 30m' } });
    fireEvent.click(screen.getByText('Submit'));
    await waitFor(() => expect(mockRequestOvertimeCorrection).toHaveBeenCalledWith(12, { proposed_minutes: 75, reason: 'Missed 30m' }));
  });

  it('shows validation and API error states in Overtime and blocks unauthorized ?tab=settings URL access', async () => {
    mockGetOvertimeRequests.mockRejectedValueOnce({ response: { data: { message: 'Server unavailable' } } });
    render(
      <MemoryRouter>
        <Overtime />
      </MemoryRouter>
    );

    await waitFor(() => expect(screen.getByText('Server unavailable')).toBeTruthy());

    fireEvent.click(screen.getByText('Submit Overtime'));
    await waitFor(() => expect(screen.getByText('Please select an eligible date.')).toBeTruthy());

    cleanup();

    const hrUser = { id: 2, employee_id: 20, name: 'HR Admin', roles: ['HR Admin'] };
    render(
      <AuthContext.Provider value={{ user: hrUser, hasAnyRole: (r) => r.includes('HR Admin') }}>
        <MemoryRouter initialEntries={['/payroll?tab=settings']}>
          <Payroll />
        </MemoryRouter>
      </AuthContext.Provider>
    );

    await waitFor(() => expect(screen.getByText('Payroll Management')).toBeTruthy());
    expect(screen.queryByText(/Overtime Settings & Policies/i)).toBeNull();
  });

  it('surfaces eligible-days API errors instead of hiding them and distinguishes valid empty results', async () => {
    mockGetEligibleOvertimeDays.mockRejectedValueOnce({
      response: { status: 503, data: { message: 'Overtime service is unavailable. Please ensure overtime database migrations are applied.' } },
    });
    mockGetOvertimeRequests.mockResolvedValueOnce({ data: { data: [] } });

    render(
      <MemoryRouter>
        <Overtime />
      </MemoryRouter>
    );

    await waitFor(() => {
      expect(screen.getByText(/Overtime service is unavailable/i)).toBeTruthy();
    });
  });

  it('supports Shift Assignments tab and shows empty-state explanation when no hierarchy employees exist', async () => {
    mockAuthState = {
      user: { id: 3, employee_id: 30, name: 'HR Admin', roles: ['HR Admin'] },
      hasAnyRole: (roles) => roles.includes('HR Admin'),
    };
    mockGetEmployees.mockResolvedValueOnce({ data: [] });

    const { rerender } = render(
      <MemoryRouter>
        <Shifts />
      </MemoryRouter>
    );

    await waitFor(() => expect(screen.getByText('Shift Assignments')).toBeTruthy());
    fireEvent.click(screen.getByText('Shift Assignments'));
    await waitFor(() => expect(screen.getByText(/No eligible employees found in your reporting hierarchy/i)).toBeTruthy());

    fireEvent.click(screen.getByText('Shift Rotations'));
    await waitFor(() => expect(screen.getByText(/Only employees within your authorized scope appear in the rotation selector/i)).toBeTruthy());

    mockGetEmployees.mockResolvedValue({
      data: [{ id: 101, employee_code: 'EMP-101', first_name: 'Alice', last_name: 'Test', shift_id: null, shift: null }],
    });
    cleanup();
    render(
      <MemoryRouter>
        <Shifts />
      </MemoryRouter>
    );
    await waitFor(() => expect(screen.getByText('Shift Assignments')).toBeTruthy());
    fireEvent.click(screen.getByText('Shift Assignments'));
    await waitFor(() => expect(screen.getAllByText(/EMP-101 — Alice Test/i).length).toBeGreaterThan(0));
    fireEvent.click(screen.getByText('Assign Shift'));
    await waitFor(() => expect(mockAssignToEmployee).toHaveBeenCalledWith(101, null));
  });

  it('supports searchable employee dropdowns in Shift Assignments & Shift Rotations and distinguishes current shift from no rotations', async () => {
    mockAuthState = {
      user: { id: 1, employee_id: 1, name: 'Super Admin', roles: ['Super Admin'] },
      hasAnyRole: (roles) => roles.includes('Super Admin'),
    };
    mockGetEmployees.mockResolvedValue({
      data: [
        {
          id: 5,
          employee_code: 'EMP-005',
          first_name: 'Prajan',
          last_name: 'K',
          shift_id: 1,
          shift: { id: 1, name: 'Morning Shift', start_time: '09:00:00', end_time: '18:00:00' },
        },
        {
          id: 102,
          employee_code: 'EMP-102',
          first_name: 'Meera',
          last_name: 'Nair',
          shift_id: null,
          shift: null,
        },
      ],
    });
    mockGetRotations.mockResolvedValue({ data: [] });

    render(
      <MemoryRouter>
        <Shifts />
      </MemoryRouter>
    );

    await waitFor(() => expect(screen.getByText('Shift Assignments')).toBeTruthy());
    fireEvent.click(screen.getByText('Shift Assignments'));
    await waitFor(() => expect(screen.getAllByText(/EMP-005 — Prajan K/i).length).toBeGreaterThan(0));

    // Open searchable employee dropdown in Shift Assignments
    fireEvent.click(screen.getAllByText(/EMP-005 — Prajan K/i)[0]);
    const searchInput = await screen.findByPlaceholderText('Search employee by code or name...');

    // Search by partial employee code
    fireEvent.change(searchInput, { target: { value: '102' } });
    expect(screen.getAllByText(/EMP-102 — Meera Nair/i).length).toBeGreaterThan(1);

    // Non-matching search shows "No matching employees found"
    fireEvent.change(searchInput, { target: { value: 'ZZZZZ' } });
    expect(screen.getByText('No matching employees found')).toBeTruthy();

    // Clear search and search by partial case-insensitive name
    fireEvent.click(screen.getByLabelText('Clear search'));
    fireEvent.change(searchInput, { target: { value: 'prajan' } });
    fireEvent.click(screen.getAllByText(/EMP-005 — Prajan K/i).slice(-1)[0]);

    // Switch to Shift Rotations: distinguishes Current Assigned Shift from No scheduled rotations
    fireEvent.click(screen.getByText('Shift Rotations'));
    await waitFor(() => {
      expect(screen.getByText(/Current Assigned Shift:/i)).toBeTruthy();
      expect(screen.getByText(/Morning Shift \(09:00 - 18:00\)/i)).toBeTruthy();
      expect(screen.getByText(/No shift rotations scheduled for this employee/i)).toBeTruthy();
    });

    // Open rotation creation modal and verify searchable employee dropdown
    fireEvent.click(screen.getByText('+ Assign Shift Rotation'));
    fireEvent.click(screen.getAllByText(/EMP-005 — Prajan K/i).slice(-1)[0]);
    const modalSearch = await screen.findByPlaceholderText('Search employee by code or name...');
    fireEvent.change(modalSearch, { target: { value: 'meera' } });
    expect(screen.getAllByText(/EMP-102 — Meera Nair/i).length).toBeGreaterThan(0);
  });
});
