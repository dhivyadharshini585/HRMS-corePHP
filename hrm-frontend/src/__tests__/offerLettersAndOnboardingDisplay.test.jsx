// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { render, screen, fireEvent, waitFor, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

vi.mock('../context/AuthContext', () => ({
  useAuthContext: () => ({
    user: { id: 1, name: 'Super Admin', roles: ['Super Admin'], permissions: [] },
    hasRole: (r) => r === 'Super Admin',
    hasPermission: () => true,
  }),
}));

const mockGetOfferLetters = vi.fn();
const mockGetCandidates = vi.fn();
const mockGetJobOpenings = vi.fn();
const mockGetDepartments = vi.fn();
const mockGetOnboardings = vi.fn();
const mockGetInterviews = vi.fn();

vi.mock('../services/offerLetterService', () => ({
  default: {
    getOfferLetters: (...args) => mockGetOfferLetters(...args),
  },
  getOfferLetters: (...args) => mockGetOfferLetters(...args),
}));

vi.mock('../services/candidateService', () => ({
  default: {
    getCandidates: (...args) => mockGetCandidates(...args),
  },
}));

vi.mock('../services/jobOpeningService', () => ({
  default: {
    getJobOpenings: (...args) => mockGetJobOpenings(...args),
  },
}));

vi.mock('../services/departmentService', () => ({
  default: {
    getDepartments: (...args) => mockGetDepartments(...args),
  },
}));

vi.mock('../services/onboardingService', () => ({
  getOnboardings: (...args) => mockGetOnboardings(...args),
  startOnboarding: vi.fn(),
}));

vi.mock('../services/interviewService', () => ({
  default: {
    getInterviews: (...args) => mockGetInterviews(...args),
  },
}));

vi.mock('../services/employeeService', () => ({
  default: {
    getEmployees: vi.fn().mockResolvedValue({ data: [] }),
  },
}));

import OfferLetters from '../pages/OfferLetters';
import Onboarding from '../pages/Onboarding';
import Interviews from '../pages/Interviews';

describe('Offer Letters and Onboarding candidate_code & department display', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockGetOfferLetters.mockResolvedValue({
      data: [
        {
          id: 1,
          offer_code: 'OFF-9001',
          offer_status: 'Draft',
          offer_date: '2026-12-28',
          joining_date: '2027-01-15',
          designation: 'Backend Developer',
          employment_type: 'Full-time',
          salary_amount: 90000,
          salary_currency: 'INR',
          salary_frequency: 'Monthly',
          candidate_id: 11,
          job_opening_id: 21,
          department_id: 31,
          candidate: { id: 11, candidate_code: 'CAN-9001', first_name: 'Asha', last_name: 'Rao', email: 'asha@example.com' },
          job_opening: { id: 21, title: 'Backend Developer', department_id: 31, department: { id: 31, name: 'Engineering' } },
          department: { id: 31, name: 'Engineering' },
        },
      ],
      total: 1,
      last_page: 1,
    });
    mockGetCandidates.mockResolvedValue({
      data: [
        {
          id: 11,
          candidate_code: 'CAN-9001',
          first_name: 'Asha',
          last_name: 'Rao',
          status: 'Hired',
          job_opening_id: 21,
          job_opening: { id: 21, title: 'Backend Developer', job_code: 'JOB-1', department_id: 31, department: { id: 31, name: 'Engineering' } },
        },
      ],
    });
    mockGetJobOpenings.mockResolvedValue({
      data: [{ id: 21, title: 'Backend Developer', job_code: 'JOB-1', department_id: 31 }],
    });
    mockGetDepartments.mockResolvedValue([{ id: 31, name: 'Engineering' }]);
    mockGetInterviews.mockResolvedValue({
      data: [
        {
          id: 71,
          interview_round: 1,
          interview_type: 'Technical',
          duration_minutes: 45,
          scheduled_at: '2027-04-01T11:00:00',
          mode: 'Online',
          status: 'Scheduled',
          candidate_id: 11,
          candidate: { id: 11, first_name: 'Asha', last_name: 'Rao', full_name: 'Asha Rao', candidate_code: 'CAN-9001', email: 'asha@example.com' },
          job_opening: { id: 21, title: 'Backend Developer', job_code: 'JOB-2026-0001' },
          interviewer: { id: 5, first_name: 'Test', last_name: 'Manager' },
        },
      ],
    });
    mockGetOnboardings.mockResolvedValue({
      data: {
        data: [
          {
            id: 50,
            status: 'Not Started',
            joining_date: '2027-01-15',
            progress_percentage: 0,
            candidate_code: 'CAN-9001',
            candidate: { id: 11, candidate_code: 'CAN-9001', full_name: 'Asha Rao', email: 'asha@example.com' },
            offer_letter: { id: 1, offer_code: 'OFF-9001', designation: 'Backend Developer', job_opening: { title: 'Backend Developer' } },
          },
        ],
        current_page: 1,
        last_page: 1,
        total: 1,
      },
    });
  });

  afterEach(() => {
    cleanup();
  });

  it('displays candidate_code in Offer Letters listing & candidate dropdown and auto-binds Department name', async () => {
    render(
      <MemoryRouter>
        <OfferLetters />
      </MemoryRouter>
    );

    await waitFor(() => expect(screen.getByText(/CAN-9001/)).toBeTruthy());

    fireEvent.click(screen.getByText('+ Create Offer Letter'));
    await waitFor(() => expect(screen.getByText('Select a Hired candidate...')).toBeTruthy());

    fireEvent.click(screen.getByText('Select a Hired candidate...'));
    const candidateOpt = await screen.findByText(/Asha Rao \(CAN-9001\)/);
    fireEvent.click(candidateOpt);

    await waitFor(() => {
      const engNodes = screen.getAllByText('Engineering');
      expect(engNodes.length).toBeGreaterThan(0);
      const deptTrigger = engNodes[engNodes.length - 1].closest('.form-control');
      expect(deptTrigger?.classList.contains('disabled')).toBe(true);
    });
  });

  it('displays candidate_code in Onboarding listing', async () => {
    render(
      <MemoryRouter>
        <Onboarding />
      </MemoryRouter>
    );

    await waitFor(() => expect(screen.getByText(/CAN-9001/)).toBeTruthy());
  });

  it('displays candidate full_name and candidate_code in Interview listing', async () => {
    render(
      <MemoryRouter>
        <Interviews />
      </MemoryRouter>
    );

    await waitFor(() => {
      expect(screen.getByText('Asha Rao')).toBeTruthy();
      expect(screen.getByText('CAN-9001')).toBeTruthy();
    });
  });
});
