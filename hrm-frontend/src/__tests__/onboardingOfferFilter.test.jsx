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

const mockGetOnboardings = vi.fn();
const mockStartOnboarding = vi.fn();
const mockGetOfferLetters = vi.fn();

vi.mock('../services/onboardingService', () => ({
  getOnboardings: (...args) => mockGetOnboardings(...args),
  startOnboarding: (...args) => mockStartOnboarding(...args),
}));

vi.mock('../services/offerLetterService', () => ({
  getOfferLetters: (...args) => mockGetOfferLetters(...args),
}));

import Onboarding from '../pages/Onboarding';

describe('Onboarding Start Modal offer_status=Accepted filtering', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockGetOnboardings.mockResolvedValue({ data: { data: [], current_page: 1, last_page: 1, total: 0 } });
    mockGetOfferLetters.mockResolvedValue({
      data: [
        { id: 10, offer_code: 'OFF-ACC', offer_status: 'Accepted', designation: 'Backend Engineer', joining_date: '2027-01-15', candidate: { first_name: 'Accepted', last_name: 'User' }, job_opening: { title: 'Backend Engineer' } },
        { id: 11, offer_code: 'OFF-DRF', offer_status: 'Draft', designation: 'Backend Engineer', joining_date: '2027-01-15', candidate: { first_name: 'Draft', last_name: 'User' }, job_opening: { title: 'Backend Engineer' } },
        { id: 12, offer_code: 'OFF-SNT', offer_status: 'Sent', designation: 'Backend Engineer', joining_date: '2027-01-15', candidate: { first_name: 'Sent', last_name: 'User' }, job_opening: { title: 'Backend Engineer' } },
        { id: 13, offer_code: 'OFF-REJ', offer_status: 'Rejected', designation: 'Backend Engineer', joining_date: '2027-01-15', candidate: { first_name: 'Rejected', last_name: 'User' }, job_opening: { title: 'Backend Engineer' } },
        { id: 14, offer_code: 'OFF-WDR', offer_status: 'Withdrawn', designation: 'Backend Engineer', joining_date: '2027-01-15', candidate: { first_name: 'Withdrawn', last_name: 'User' }, job_opening: { title: 'Backend Engineer' } },
        { id: 15, offer_code: 'OFF-EXP', offer_status: 'Expired', designation: 'Backend Engineer', joining_date: '2027-01-15', candidate: { first_name: 'Expired', last_name: 'User' }, job_opening: { title: 'Backend Engineer' } },
      ],
    });
  });

  afterEach(() => {
    cleanup();
  });

  it('requests offer_status=Accepted and displays only Accepted offers in Start Onboarding dropdown', async () => {
    render(
      <MemoryRouter>
        <Onboarding />
      </MemoryRouter>
    );

    await waitFor(() => expect(mockGetOnboardings).toHaveBeenCalled());
    fireEvent.click(screen.getAllByText('+ Start Onboarding')[0]);

    await waitFor(() => expect(mockGetOfferLetters).toHaveBeenCalledWith({ offer_status: 'Accepted' }));

    fireEvent.click(screen.getByText('-- Choose an Accepted Offer --'));
    expect(screen.getByText(/OFF-ACC/)).toBeTruthy();
    expect(screen.queryByText(/OFF-DRF/)).toBeNull();
    expect(screen.queryByText(/OFF-SNT/)).toBeNull();
    expect(screen.queryByText(/OFF-REJ/)).toBeNull();
    expect(screen.queryByText(/OFF-WDR/)).toBeNull();
    expect(screen.queryByText(/OFF-EXP/)).toBeNull();
  });
});
