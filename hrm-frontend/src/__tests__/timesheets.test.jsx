// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';

const mockNotify = {
  success: vi.fn(),
  error: vi.fn(),
  warning: vi.fn(),
  info: vi.fn(),
};

let mockAuthUser = { id: 10, employee_id: 5, name: 'Test Employee', roles: ['Employee'] };

vi.mock('../context/AuthContext', () => ({
  useAuthContext: () => ({
    user: mockAuthUser,
  }),
}));

vi.mock('../hooks/useNotification', () => ({
  useNotification: () => mockNotify,
}));

const mockGetTimesheets = vi.fn();
const mockCreateTimesheet = vi.fn();
const mockGetProjects = vi.fn();
const mockGetUtilization = vi.fn();

vi.mock('../services/timesheetService', () => ({
  timesheetService: {
    getTimesheets: (...args) => mockGetTimesheets(...args),
    createTimesheet: (...args) => mockCreateTimesheet(...args),
    getProjects: (...args) => mockGetProjects(...args),
    getUtilization: (...args) => mockGetUtilization(...args),
  },
}));

import TimesheetList from '../pages/Timesheets/TimesheetList';
import Timesheets from '../pages/Timesheets';

describe('Timesheet Records section & auto-refresh', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockAuthUser = { id: 10, employee_id: 5, name: 'Test Employee', roles: ['Employee'] };
  });

  afterEach(() => {
    cleanup();
  });

  it('shows loading state and renders fetched timesheet records', async () => {
    let resolveFn;
    mockGetTimesheets.mockReturnValue(
      new Promise((resolve) => {
        resolveFn = resolve;
      })
    );

    render(<TimesheetList />);
    expect(screen.getByText('Loading timesheet records...')).toBeTruthy();

    resolveFn([
      {
        id: 101,
        employee_id: 5,
        project_id: 1,
        date: '2026-12-27',
        hours: '4.50',
        billable_hours: '4.50',
        non_billable_hours: '0.00',
        client: 'API integration',
        status: 'Submitted',
        project: { id: 1, name: 'Core HRMS' },
        employee: { id: 5, first_name: 'Asha', last_name: 'Rao', employee_code: 'EMP-005' },
      },
    ]);

    expect(await screen.findByText('Core HRMS')).toBeTruthy();
    expect(screen.getByText('Asha Rao')).toBeTruthy();
    expect(screen.getByText('API integration')).toBeTruthy();
    expect(screen.getByText('4.5h')).toBeTruthy();
    expect(screen.getByText('4.5h / 0h')).toBeTruthy();
    expect(screen.getByText('Submitted')).toBeTruthy();
  });

  it('renders empty state when no timesheet records exist', async () => {
    mockGetTimesheets.mockResolvedValue([]);

    render(<TimesheetList />);
    expect(await screen.findByText('No timesheet records found.')).toBeTruthy();
  });

  it('renders error state and retries successfully when Retry is clicked', async () => {
    mockGetTimesheets
      .mockRejectedValueOnce({ response: { data: { message: 'Server unavailable' } } })
      .mockResolvedValueOnce([
        {
          id: 102,
          date: '2026-12-27',
          hours: '2.00',
          billable_hours: '2.00',
          non_billable_hours: '0.00',
          client: 'Retry task',
          status: 'Draft',
          project: { id: 2, name: 'Portal Revamp' },
          employee: { id: 5, first_name: 'Asha', last_name: 'Rao', employee_code: 'EMP-005' },
        },
      ]);

    render(<TimesheetList />);
    expect(await screen.findByText('Server unavailable')).toBeTruthy();

    fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
    expect(await screen.findByText('Portal Revamp')).toBeTruthy();
    expect(mockGetTimesheets).toHaveBeenCalledTimes(2);
  });

  it('automatically refreshes Timesheet Records and Project Utilization after successful submission without duplicates', async () => {
    mockGetProjects.mockResolvedValue([{ id: 1, name: 'Core HRMS' }]);
    mockGetTimesheets
      .mockResolvedValueOnce([])
      .mockResolvedValueOnce([
        {
          id: 201,
          date: '2026-12-27',
          hours: '6.00',
          billable_hours: '6.00',
          non_billable_hours: '0.00',
          client: 'Sprint work',
          status: 'Submitted',
          project: { id: 1, name: 'Core HRMS' },
          employee: { id: 5, first_name: 'Asha', last_name: 'Rao', employee_code: 'EMP-005' },
        },
      ]);
    mockGetUtilization
      .mockResolvedValueOnce({ billable: 0, non_billable: 0, projects: [] })
      .mockResolvedValueOnce({
        billable: 6,
        non_billable: 0,
        projects: [{ id: 1, name: 'Core HRMS', hours: 6 }],
      });
    mockCreateTimesheet.mockResolvedValue({ message: 'Timesheets saved successfully' });

    render(<Timesheets />);

    expect(await screen.findByText('No timesheet records found.')).toBeTruthy();
    expect(mockGetTimesheets).toHaveBeenCalledTimes(1);
    expect(mockGetUtilization).toHaveBeenCalledTimes(1);

    const projectSelect = await screen.findByRole('combobox');
    fireEvent.change(projectSelect, { target: { value: '1' } });

    const taskInput = screen.getByPlaceholderText('Task description...');
    fireEvent.change(taskInput, { target: { value: 'Sprint work' } });

    const hourInputs = screen.getAllByRole('spinbutton');
    fireEvent.change(hourInputs[0], { target: { value: '6' } });

    fireEvent.click(screen.getByRole('button', { name: 'Submit Timesheet' }));

    await waitFor(() => {
      expect(mockCreateTimesheet).toHaveBeenCalledTimes(1);
      expect(mockNotify.success).toHaveBeenCalledWith('Timesheets submitted successfully!');
    });

    await waitFor(() => {
      expect(mockGetTimesheets).toHaveBeenCalledTimes(2);
      expect(mockGetUtilization).toHaveBeenCalledTimes(2);
    });

    expect(await screen.findByText('Sprint work')).toBeTruthy();
    expect(screen.getAllByText('Sprint work')).toHaveLength(1);
    expect(screen.queryByRole('button', { name: 'Team Timesheets' })).toBeNull();
  });

  it('shows unified Team/My Timesheets switch for HR Admin, HR Executive, and Manager controlling both Records and Utilization', async () => {
    for (const roleName of ['HR Admin', 'HR Executive', 'Manager']) {
      vi.clearAllMocks();
      mockAuthUser = { id: 20, employee_id: 8, name: roleName, roles: [roleName] };
      mockGetProjects.mockResolvedValue([{ id: 1, name: 'Core HRMS' }]);
      mockGetTimesheets.mockResolvedValue([]);
      mockGetUtilization.mockResolvedValue({ billable: 0, non_billable: 0, projects: [] });
      mockCreateTimesheet.mockResolvedValue({ message: 'Timesheets saved successfully' });

      render(<Timesheets />);
      expect(await screen.findByRole('button', { name: 'Team Timesheets' })).toBeTruthy();
      expect(screen.getByRole('button', { name: 'My Timesheets' })).toBeTruthy();
      expect(mockGetTimesheets).toHaveBeenLastCalledWith({});
      expect(mockGetUtilization).toHaveBeenLastCalledWith({});

      fireEvent.click(screen.getByRole('button', { name: 'My Timesheets' }));
      await waitFor(() => {
        expect(mockGetTimesheets).toHaveBeenLastCalledWith({ scope: 'mine' });
        expect(mockGetUtilization).toHaveBeenLastCalledWith({ scope: 'mine' });
      });

      // Submitting while My Timesheets is active refreshes both sections with scope=mine
      fireEvent.change(await screen.findByRole('combobox'), { target: { value: '1' } });
      fireEvent.change(screen.getAllByRole('spinbutton')[0], { target: { value: '3' } });
      fireEvent.click(screen.getByRole('button', { name: 'Submit Timesheet' }));

      await waitFor(() => {
        expect(mockGetTimesheets).toHaveBeenCalledTimes(3);
        expect(mockGetUtilization).toHaveBeenCalledTimes(3);
        expect(mockGetTimesheets).toHaveBeenLastCalledWith({ scope: 'mine' });
        expect(mockGetUtilization).toHaveBeenLastCalledWith({ scope: 'mine' });
      });

      fireEvent.click(screen.getByRole('button', { name: 'Team Timesheets' }));
      await waitFor(() => {
        expect(mockGetTimesheets).toHaveBeenLastCalledWith({});
        expect(mockGetUtilization).toHaveBeenLastCalledWith({});
      });
      cleanup();
    }
  });
});
