// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';

const mockGetPayslip = vi.fn();

vi.mock('../services/payrollService', () => ({
  getPayslip: (...args) => mockGetPayslip(...args),
}));

import PayslipView from '../pages/Payroll/PayslipView';

describe('PayslipView component_breakdown compatibility', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  afterEach(() => {
    cleanup();
  });

  it('renders backend component_name and component_type fields accurately', async () => {
    mockGetPayslip.mockResolvedValue({
      data: {
        payslip_number: 'PS-20261231-0001',
        payroll: {
          month: 12,
          year: 2026,
          basic_salary: 20000,
          gross_earnings: 29000,
          total_deductions: 2400,
          net_salary: 26600,
          total_working_minutes: 0,
          total_overtime_minutes: 0,
          calendar_days: 30,
          payable_days: 24,
          paid_leave_days: 1.5,
          unpaid_leave_days: 3.5,
          absent_days: 2.5,
          lop_days: 6,
          lop_amount: 6000,
          component_breakdown: [
            { component_name: 'Basic', component_type: 'Earning', amount: 20000 },
            { component_name: 'HRA', component_type: 'Earning', amount: 4000 },
            { component_name: 'Special Allowance', component_type: 'Earning', amount: 5000 },
            { component_name: 'Provident Fund', component_type: 'Deduction', amount: 2400 },
          ],
          employee: {
            employee_id: 'EMP-00001',
            first_name: 'Dhivya',
            last_name: 'Dharshini',
            department: { name: 'Engineering' },
            designation: { name: 'Developer' },
          },
        },
      },
    });

    render(
      <MemoryRouter initialEntries={['/payslips/1']}>
        <Routes>
          <Route path="/payslips/:id" element={<PayslipView />} />
        </Routes>
      </MemoryRouter>
    );

    await waitFor(() => {
      expect(screen.getByText('Basic')).toBeTruthy();
      expect(screen.getByText('HRA')).toBeTruthy();
      expect(screen.getByText('Special Allowance')).toBeTruthy();
      expect(screen.getByText('Provident Fund')).toBeTruthy();
      expect(screen.getByTestId('payslip-attendance-summary').textContent).toContain('₹6000.00');
      expect(screen.queryByText('Other Earnings')).toBeNull();
      expect(screen.queryByText('Standard Deductions')).toBeNull();
    });
  });

  it('supports legacy name and type breakdown keys', async () => {
    mockGetPayslip.mockResolvedValue({
      data: {
        payslip_number: 'PS-LEGACY-0002',
        payroll: {
          month: 11,
          year: 2026,
          basic_salary: 15000,
          gross_earnings: 15000,
          total_deductions: 200,
          net_salary: 14800,
          component_breakdown: [
            { name: 'Basic Salary', type: 'Earning', amount: 15000 },
            { name: 'Professional Tax', type: 'Deduction', amount: 200 },
          ],
          employee: {
            employee_id: 'EMP-00002',
            first_name: 'Arun',
            last_name: 'Kumar',
            department: { name: 'Finance' },
            designation: { name: 'Accountant' },
          },
        },
      },
    });

    render(
      <MemoryRouter initialEntries={['/payslips/2']}>
        <Routes>
          <Route path="/payslips/:id" element={<PayslipView />} />
        </Routes>
      </MemoryRouter>
    );

    await waitFor(() => {
      expect(screen.getByText('Basic Salary')).toBeTruthy();
      expect(screen.getByText('Professional Tax')).toBeTruthy();
    });
  });
});
