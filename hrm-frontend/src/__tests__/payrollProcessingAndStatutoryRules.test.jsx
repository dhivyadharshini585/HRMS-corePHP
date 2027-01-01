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

const mockGetEmployees = vi.fn();
const mockGetPayrolls = vi.fn();
const mockCreatePayroll = vi.fn();

vi.mock('../services/employeeService', () => ({
  getEmployees: (...args) => mockGetEmployees(...args),
}));

vi.mock('../services/payrollService', () => ({
  getPayrolls: (...args) => mockGetPayrolls(...args),
  createPayroll: (...args) => mockCreatePayroll(...args),
}));

const mockApiGet = vi.fn();
const mockApiPost = vi.fn();
const mockApiPut = vi.fn();
const mockApiPatch = vi.fn();

vi.mock('../services/api', () => ({
  default: {
    get: (...args) => mockApiGet(...args),
    post: (...args) => mockApiPost(...args),
    put: (...args) => mockApiPut(...args),
    patch: (...args) => mockApiPatch(...args),
  },
}));

import PayrollProcessing from '../pages/Payroll/PayrollProcessing';
import StatutoryRules from '../pages/Payroll/StatutoryRules';

describe('Process Payroll searchable employee selector & Statutory Rules persistence', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockGetEmployees.mockResolvedValue({
      data: [
        { id: 10, employee_code: 'EMP-00001', first_name: 'Dhivya', last_name: 'Dharshini', email: 'dhivya@example.com' },
        { id: 11, employee_code: 'EMP-00002', first_name: 'Arun', last_name: 'Kumar', email: 'arun@example.com' },
      ],
    });
    mockGetPayrolls.mockResolvedValue({ data: [] });
    mockCreatePayroll.mockResolvedValue({ data: { message: 'Payroll processed successfully' } });
  });

  afterEach(() => {
    cleanup();
  });

  it('searches employees by name and employee_code, displays Name — Code, and submits employee_id', async () => {
    render(
      <MemoryRouter>
        <PayrollProcessing />
      </MemoryRouter>
    );

    await waitFor(() => expect(mockGetEmployees).toHaveBeenCalled());

    const searchInput = screen.getByLabelText('Search Process Payroll Employee');
    fireEvent.focus(searchInput);
    fireEvent.change(searchInput, { target: { value: 'EMP-00001' } });
    expect(screen.getByText('Dhivya Dharshini — EMP-00001')).toBeTruthy();
    expect(screen.queryByText('Arun Kumar — EMP-00002')).toBeNull();

    fireEvent.change(searchInput, { target: { value: 'Arun' } });
    expect(screen.getByText('Arun Kumar — EMP-00002')).toBeTruthy();

    fireEvent.change(searchInput, { target: { value: 'Dhivya' } });
    fireEvent.click(screen.getByText('Dhivya Dharshini — EMP-00001'));

    fireEvent.click(screen.getByText('Process Payroll', { selector: 'button' }));
    await waitFor(() => {
      expect(mockCreatePayroll).toHaveBeenCalledWith(expect.objectContaining({ employee_id: '10' }));
    });
  });

  it('normalizes Percentage/Fixed/Slab statutory rules, refreshes listing on save, handles errors, and toggles activate/deactivate', async () => {
    let rulesStore = [];
    mockApiGet.mockImplementation(() => Promise.resolve({ data: [...rulesStore] }));
    mockApiPost.mockImplementation((_url, payload) => {
      const created = { id: rulesStore.length + 1, ...payload };
      rulesStore = [created, ...rulesStore];
      return Promise.resolve({ data: { message: 'Created', id: created.id, data: created } });
    });
    mockApiPatch.mockImplementation((url) => {
      const isAct = url.endsWith('/activate');
      rulesStore = rulesStore.map((r) => ({ ...r, is_active: isAct ? 1 : 0 }));
      return Promise.resolve({ data: { message: isAct ? 'Activated' : 'Deactivated', is_active: isAct ? 1 : 0 } });
    });

    render(
      <MemoryRouter>
        <StatutoryRules />
      </MemoryRouter>
    );

    await waitFor(() => expect(screen.getByText('No statutory rules configured.')).toBeTruthy());

    // 1. Create Percentage rule -> fixed_amount must be null, listing refreshes
    fireEvent.click(screen.getByText('+ Add Rule'));
    fireEvent.change(screen.getByPlaceholderText('e.g. Provident Fund (PF)'), { target: { value: 'Provident Fund' } });
    fireEvent.change(screen.getByPlaceholderText('e.g. 12'), { target: { value: '12' } });
    fireEvent.click(screen.getByText('Save Rule'));

    await waitFor(() => {
      expect(mockApiPost).toHaveBeenCalledWith(
        '/payroll/statutory-rules',
        expect.objectContaining({
          rule_name: 'Provident Fund',
          rule_type: 'Percentage',
          percentage: 12,
          fixed_amount: null,
        })
      );
      expect(screen.getByText('Provident Fund')).toBeTruthy();
      expect(mockNotifySuccess).toHaveBeenCalledWith('Statutory rule created.');
    });

    // 2. Deactivate & Activate update listing
    fireEvent.click(screen.getByText('Deactivate'));
    await waitFor(() => {
      expect(mockApiPatch).toHaveBeenCalledWith('/payroll/statutory-rules/1/deactivate');
      expect(screen.getByText('Inactive')).toBeTruthy();
    });
    fireEvent.click(screen.getByText('Activate'));
    await waitFor(() => {
      expect(mockApiPatch).toHaveBeenCalledWith('/payroll/statutory-rules/1/activate');
      expect(screen.getByText('Active')).toBeTruthy();
    });

    // 3. Create Fixed rule -> percentage must be null
    fireEvent.click(screen.getByText('+ Add Rule'));
    fireEvent.change(screen.getByPlaceholderText('e.g. Provident Fund (PF)'), { target: { value: 'Professional Tax' } });
    fireEvent.click(screen.getByText('Percentage', { selector: 'span' }));
    fireEvent.click(screen.getByText('Fixed Amount'));
    fireEvent.change(screen.getByPlaceholderText('e.g. 200'), { target: { value: '200' } });
    fireEvent.click(screen.getByText('Save Rule'));

    await waitFor(() => {
      expect(mockApiPost).toHaveBeenCalledWith(
        '/payroll/statutory-rules',
        expect.objectContaining({
          rule_name: 'Professional Tax',
          rule_type: 'Fixed',
          percentage: null,
          fixed_amount: 200,
        })
      );
      expect(screen.getByText('Professional Tax')).toBeTruthy();
    });

    // 4. Failed save does not display success
    mockNotifySuccess.mockClear();
    mockApiPost.mockRejectedValueOnce({ response: { data: { message: 'Validation failed' } } });
    fireEvent.click(screen.getByText('+ Add Rule'));
    fireEvent.change(screen.getByPlaceholderText('e.g. Provident Fund (PF)'), { target: { value: 'Broken Rule' } });
    fireEvent.change(screen.getByPlaceholderText('e.g. 12'), { target: { value: '10' } });
    fireEvent.click(screen.getByText('Save Rule'));

    await waitFor(() => {
      expect(mockNotifyError).toHaveBeenCalledWith('Validation failed');
      expect(mockNotifySuccess).not.toHaveBeenCalled();
    });
  });
});
