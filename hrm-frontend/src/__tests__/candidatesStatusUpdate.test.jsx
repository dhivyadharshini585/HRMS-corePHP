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

vi.mock('../context/AuthContext', () => ({
  useAuthContext: () => ({
    user: { id: 1, name: 'Super Admin', roles: ['Super Admin'], permissions: [] },
  }),
}));

vi.mock('../hooks/useNotification', () => ({
  useNotification: () => mockNotify,
}));

vi.mock('../components/common/CustomSelect', () => ({
  default: ({ value, onChange, options = [], placeholder }) => (
    <select
      aria-label={placeholder || 'select'}
      value={value ?? ''}
      onChange={(e) => onChange(e.target.value)}
    >
      <option value="">{placeholder || 'Select'}</option>
      {options.map((opt) => (
        <option key={opt.value} value={opt.value}>
          {opt.label}
        </option>
      ))}
    </select>
  ),
}));

vi.mock('../components/common/AlertBanner', () => ({
  default: ({ message }) => (message ? <div>{message}</div> : null),
}));

const mockGetCandidates = vi.fn();
const mockGetCandidate = vi.fn();
const mockUpdateCandidateStatus = vi.fn();
const mockGetCandidateStatusHistory = vi.fn();
const mockGetJobOpenings = vi.fn();

vi.mock('../services/candidateService', () => ({
  default: {
    getCandidates: (...args) => mockGetCandidates(...args),
    getCandidate: (...args) => mockGetCandidate(...args),
    createCandidate: vi.fn(),
    updateCandidate: vi.fn(),
    deleteCandidate: vi.fn(),
    uploadResume: vi.fn(),
    downloadResume: vi.fn(),
    deleteResume: vi.fn(),
    updateCandidateStatus: (...args) => mockUpdateCandidateStatus(...args),
    getCandidateStatusHistory: (...args) => mockGetCandidateStatusHistory(...args),
  },
}));

vi.mock('../services/jobOpeningService', () => ({
  default: {
    getJobOpenings: (...args) => mockGetJobOpenings(...args),
  },
}));

vi.mock('../services/aiService', () => ({
  aiService: {
    screenResume: vi.fn(),
  },
}));

import Candidates from '../pages/Candidates';

const baseCandidate = (status = 'Screening') => ({
  id: 42,
  candidate_code: 'CAN-042',
  first_name: 'Asha',
  last_name: 'Rao',
  email: 'asha.rao@example.com',
  phone: '9876543210',
  status,
  source: 'LinkedIn',
  job_opening_id: 7,
  job_opening: { id: 7, title: 'Backend Engineer' },
});

describe('Candidates status update crash regression', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockGetJobOpenings.mockResolvedValue({ data: [{ id: 7, title: 'Backend Engineer' }] });
    mockGetCandidateStatusHistory.mockResolvedValue({ data: [] });
    mockUpdateCandidateStatus.mockResolvedValue({ message: 'Candidate status updated successfully' });
  });

  afterEach(() => {
    cleanup();
  });

  it('updates candidate row to Shortlisted without crashing when API returns message only', async () => {
    mockGetCandidates.mockResolvedValue({ data: [baseCandidate('Screening')], current_page: 1, last_page: 1, total: 1 });
    render(<Candidates />);

    await waitFor(() => expect(screen.getByText('CAN-042')).toBeTruthy());

    fireEvent.click(screen.getAllByTitle('Change Pipeline Status')[0]);
    fireEvent.click(document.querySelector('input[name="pipeline_status"][value="Shortlisted"]'));
    fireEvent.click(document.getElementById('btn-submit-status-change'));

    await waitFor(() => expect(mockUpdateCandidateStatus).toHaveBeenCalledWith(42, { status: 'Shortlisted', remarks: undefined }));
    await waitFor(() => expect(screen.getByText('Candidate status updated to Shortlisted successfully.')).toBeTruthy());
    expect(screen.getByText('CAN-042')).toBeTruthy();
  });

  it('updates candidate row to Hired with confirmation checkbox without crashing', async () => {
    mockGetCandidates.mockResolvedValue({ data: [baseCandidate('Shortlisted')], current_page: 1, last_page: 1, total: 1 });
    render(<Candidates />);

    await waitFor(() => expect(screen.getByText('CAN-042')).toBeTruthy());

    fireEvent.click(screen.getAllByTitle('Change Pipeline Status')[0]);
    fireEvent.click(document.querySelector('input[name="pipeline_status"][value="Hired"]'));
    fireEvent.click(screen.getByRole('checkbox'));
    fireEvent.click(document.getElementById('btn-submit-status-change'));

    await waitFor(() => expect(mockUpdateCandidateStatus).toHaveBeenCalledWith(42, { status: 'Hired', remarks: undefined }));
    await waitFor(() => expect(screen.getByText('Candidate status updated to Hired successfully.')).toBeTruthy());
  });

  it('updates viewingCandidate and fetches status history on Rejected transition when detail view is open', async () => {
    const cand = baseCandidate('Shortlisted');
    mockGetCandidates.mockResolvedValue({ data: [cand], current_page: 1, last_page: 1, total: 1 });
    mockGetCandidate.mockResolvedValue({ data: cand });
    render(<Candidates />);

    await waitFor(() => expect(screen.getByText('CAN-042')).toBeTruthy());

    fireEvent.click(screen.getByTitle('View Details'));
    await waitFor(() => expect(mockGetCandidateStatusHistory).toHaveBeenCalledWith(42));
    mockGetCandidateStatusHistory.mockClear();

    const statusBtns = screen.getAllByTitle('Change Pipeline Status');
    fireEvent.click(statusBtns[statusBtns.length - 1]);
    fireEvent.click(document.querySelector('input[name="pipeline_status"][value="Rejected"]'));
    fireEvent.change(
      screen.getByPlaceholderText('Specify the reason or feedback for candidate rejection...'),
      { target: { value: 'Role filled internally' } }
    );
    fireEvent.click(document.getElementById('btn-submit-status-change'));

    await waitFor(() =>
      expect(mockUpdateCandidateStatus).toHaveBeenCalledWith(42, {
        status: 'Rejected',
        remarks: 'Role filled internally',
      })
    );
    await waitFor(() => expect(mockGetCandidateStatusHistory).toHaveBeenCalledWith(42));
  });
});
