// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

vi.mock('../hooks/useNotification', () => ({
  useNotification: () => ({
    success: vi.fn(),
    error: vi.fn(),
    info: vi.fn(),
  }),
}));

const mockGetSalaryStructures = vi.fn();
const mockGetSalaryStructure = vi.fn();
const mockCreateSalaryStructure = vi.fn();
const mockUpdateSalaryStructure = vi.fn();
const mockDeleteSalaryStructure = vi.fn();
const mockGetEmployees = vi.fn();

vi.mock('../services/payrollService', () => ({
  getSalaryStructures: (...args) => mockGetSalaryStructures(...args),
  getSalaryStructure: (...args) => mockGetSalaryStructure(...args),
  createSalaryStructure: (...args) => mockCreateSalaryStructure(...args),
  updateSalaryStructure: (...args) => mockUpdateSalaryStructure(...args),
  deleteSalaryStructure: (...args) => mockDeleteSalaryStructure(...args),
}));

vi.mock('../services/employeeService', () => ({
  getEmployees: (...args) => mockGetEmployees(...args),
}));

import SalaryStructures from '../pages/Payroll/SalaryStructures';

describe('SalaryStructures enhancements', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockGetEmployees.mockResolvedValue({
      data: [
        {
          id: 10,
          employee_code: 'EMP-00001',
          first_name: 'Dhivya',
          last_name: 'Dharshini',
          email: 'dhivya@example.com',
          date_of_joining: '2025-06-01',
          department: { id: 1, name: 'Engineering' },
          designation: { id: 2, title: 'Software Developer' },
          manager: { id: 5, employee_code: 'EMP-00005', first_name: 'Test', last_name: 'Manager' },
        },
        {
          id: 11,
          employee_code: 'EMP-00002',
          first_name: 'Arun',
          last_name: 'Kumar',
          email: 'arun@example.com',
          date_of_joining: '2025-07-15',
          department: { id: 2, name: 'Finance' },
          designation: { id: 3, title: 'Accountant' },
          manager: null,
        },
      ],
    });
    mockGetSalaryStructures.mockResolvedValue({
      data: [
        {
          id: 99,
          employee_id: 10,
          employee_code: 'EMP-00001',
          effective_from: '2026-07-01',
          status: 'Active',
          employee: { first_name: 'Dhivya', last_name: 'Dharshini', email: 'dhivya@example.com', employee_code: 'EMP-00001' },
          components: [
            { id: 1, name: 'Basic', type: 'Earning', calculation_type: 'fixed', percentage_basis: null, amount: '20000.00' },
            { id: 2, name: 'HRA', type: 'Earning', calculation_type: 'percentage', percentage_basis: 'Basic', amount: '20.00' },
            { id: 3, name: 'Special Allowance', type: 'Earning', calculation_type: 'fixed', percentage_basis: null, amount: '5000.00' },
            { id: 4, name: 'Professional Deduction', type: 'Deduction', calculation_type: 'percentage', percentage_basis: 'Basic', amount: '5.00' },
          ],
        },
      ],
    });
    mockGetSalaryStructure.mockResolvedValue({
      data: {
        data: {
          id: 99,
          employee_id: 10,
          effective_from: '2026-07-01',
          status: 'Active',
          components: [
            { id: 1, name: 'Basic', type: 'Earning', calculation_type: 'fixed', percentage_basis: null, amount: '20000.00' },
            { id: 2, name: 'HRA', type: 'Earning', calculation_type: 'percentage', percentage_basis: 'Basic', amount: '20.00' },
          ],
        },
      },
    });
    mockCreateSalaryStructure.mockResolvedValue({ data: { id: 100 } });
    mockUpdateSalaryStructure.mockResolvedValue({ data: { message: 'Updated' } });
  });

  afterEach(() => {
    cleanup();
  });

  it('supports searchable employee selector by name/code, auto-populates employee info, uses full-screen modal, Components heading, and accurate percentage calculations', async () => {
    render(
      <MemoryRouter>
        <SalaryStructures />
      </MemoryRouter>
    );

    await waitFor(() => expect(screen.getByText('Dhivya Dharshini')).toBeTruthy());

    fireEvent.click(screen.getByText('Add Structure'));
    const modal = screen.getByTestId('salary-structure-fullscreen-modal');
    expect(modal.style.width).toBe('100vw');
    expect(modal.style.height).toBe('100vh');

    expect(within(modal).getByText('Components', { selector: 'th' })).toBeTruthy();

    // Search by employee code
    const searchInput = screen.getByLabelText('Search Employee');
    fireEvent.focus(searchInput);
    fireEvent.change(searchInput, { target: { value: 'EMP-00001' } });
    expect(screen.getByText('Dhivya Dharshini — EMP-00001')).toBeTruthy();
    expect(screen.queryByText('Arun Kumar — EMP-00002')).toBeNull();

    // Search by employee name
    fireEvent.change(searchInput, { target: { value: 'Arun' } });
    expect(screen.getByText('Arun Kumar — EMP-00002')).toBeTruthy();

    // Select Dhivya
    fireEvent.change(searchInput, { target: { value: 'Dhivya' } });
    fireEvent.click(screen.getByText('Dhivya Dharshini — EMP-00001'));

    const infoPanel = screen.getByTestId('employee-info-panel');
    expect(infoPanel.textContent).toContain('01-06-2025');
    expect(infoPanel.textContent).toContain('Engineering');
    expect(infoPanel.textContent).toContain('Software Developer');
    expect(infoPanel.textContent).toContain('EMP-00001');
    expect(infoPanel.textContent).toContain('Test Manager — EMP-00005');

    // Enter Basic = 20000, add HRA = 20% of Basic, Special Allowance = 5000, Prof Ded = 5% of Basic
    const amountInputs = screen.getAllByPlaceholderText('₹');
    fireEvent.change(amountInputs[0], { target: { value: '20000' } });

    fireEvent.click(screen.getByText('Add Component'));
    const nameInputs = screen.getAllByPlaceholderText('e.g. Basic');
    fireEvent.change(nameInputs[1], { target: { value: 'HRA' } });
    const fixedSelects = screen.getAllByText('Fixed');
    fireEvent.click(fixedSelects[1]);
    fireEvent.click(screen.getByText('Percentage (of Basic)'));
    const pctInput = screen.getByPlaceholderText('%');
    fireEvent.change(pctInput, { target: { value: '20' } });

    fireEvent.click(screen.getByText('Add Component'));
    const nameInputs2 = screen.getAllByPlaceholderText('e.g. Basic');
    fireEvent.change(nameInputs2[2], { target: { value: 'Special Allowance' } });
    const amtInputs2 = screen.getAllByPlaceholderText('₹');
    fireEvent.change(amtInputs2[1], { target: { value: '5000' } });

    fireEvent.click(screen.getByText('Add Component'));
    const nameInputs3 = screen.getAllByPlaceholderText('e.g. Basic');
    fireEvent.change(nameInputs3[3], { target: { value: 'Professional Deduction' } });
    const earningSelects = screen.getAllByText('Earning');
    fireEvent.click(earningSelects[3]);
    fireEvent.click(screen.getByText('Deduction'));
    const fixedSelects2 = screen.getAllByText('Fixed');
    fireEvent.click(fixedSelects2[fixedSelects2.length - 1]);
    const pctOpts = screen.getAllByText('Percentage (of Basic)');
    fireEvent.click(pctOpts[pctOpts.length - 1]);
    const pctInputs = screen.getAllByPlaceholderText('%');
    fireEvent.change(pctInputs[1], { target: { value: '5' } });

    await waitFor(() => {
      expect(screen.getByText('₹29,000.00')).toBeTruthy();
      expect(screen.getByText('₹1,000.00')).toBeTruthy();
      expect(screen.getByText('₹28,000.00')).toBeTruthy();
    });
  });

  it('supports editing an existing salary structure and displays API save errors cleanly', async () => {
    mockUpdateSalaryStructure.mockRejectedValueOnce({
      response: { data: { message: 'Validation failed on update' } },
    });

    render(
      <MemoryRouter>
        <SalaryStructures />
      </MemoryRouter>
    );

    await waitFor(() => expect(screen.getByText('Edit')).toBeTruthy());
    fireEvent.click(screen.getByText('Edit'));

    await waitFor(() => expect(screen.getByText('Edit Salary Structure')).toBeTruthy());
    expect(screen.getByTestId('employee-info-panel').textContent).toContain('Engineering');

    fireEvent.click(screen.getByText('Update Structure'));
    await waitFor(() => expect(screen.getByText('Validation failed on update')).toBeTruthy());

    mockUpdateSalaryStructure.mockResolvedValueOnce({ data: { message: 'Updated' } });
    fireEvent.click(screen.getByText('Update Structure'));
    await waitFor(() => expect(mockUpdateSalaryStructure).toHaveBeenCalledTimes(2));
  });
});
