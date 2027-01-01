import React, { useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import api from '../../services/api';

const OfferResponse = () => {
  const [searchParams] = useSearchParams();
  const token = (searchParams.get('token') || '').trim();
  const action = (searchParams.get('action') || '').trim().toLowerCase();

  const [loading, setLoading] = useState(true);
  const [offerInfo, setOfferInfo] = useState(null);
  const [errorMessage, setErrorMessage] = useState('');
  const [remarks, setRemarks] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [confirmedResult, setConfirmedResult] = useState(null);

  useEffect(() => {
    let active = true;
    const verify = async () => {
      if (!token || !['accept', 'reject'].includes(action)) {
        if (active) {
          setErrorMessage('This offer response link is invalid or incomplete.');
          setLoading(false);
        }
        return;
      }
      setLoading(true);
      setErrorMessage('');
      try {
        const res = await api.get('/offer-response/verify', { params: { token, action } });
        if (active) {
          if (res.data?.valid) {
            setOfferInfo(res.data);
          } else {
            setErrorMessage(res.data?.message || 'This offer response link is no longer valid.');
          }
        }
      } catch (err) {
        if (active) {
          setErrorMessage(err?.response?.data?.message || 'This offer response link is invalid, expired, or has already been used.');
        }
      } finally {
        if (active) setLoading(false);
      }
    };
    verify();
    return () => { active = false; };
  }, [token, action]);

  const handleConfirm = async (e) => {
    e.preventDefault();
    if (submitting || confirmedResult || !offerInfo) return;
    setSubmitting(true);
    setErrorMessage('');
    try {
      const res = await api.post('/offer-response/confirm', {
        token,
        action,
        remarks: remarks.trim() || undefined,
      });
      setConfirmedResult(res.data);
    } catch (err) {
      setErrorMessage(err?.response?.data?.message || 'Unable to submit your response. Please try again.');
    } finally {
      setSubmitting(false);
    }
  };

  const isAccept = action === 'accept';

  return (
    <div
      style={{
        minHeight: '100vh',
        background: '#F4F8FA',
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        padding: '1.5rem',
        fontFamily: 'inherit',
      }}
    >
      <div
        style={{
          width: '100%',
          maxWidth: '540px',
          background: '#FFFFFF',
          borderRadius: '14px',
          border: '1px solid #DCE6EC',
          boxShadow: '0 20px 30px -5px rgba(18, 52, 90, 0.12)',
          overflow: 'hidden',
        }}
      >
        <div
          style={{
            background: '#12345A',
            color: '#FFFFFF',
            padding: '1.25rem 1.5rem',
            borderBottom: '3px solid #0FA6A6',
          }}
        >
          <div style={{ fontSize: '0.8rem', letterSpacing: '0.08em', textTransform: 'uppercase', opacity: 0.85 }}>
            PEARLO HRMS
          </div>
          <h1 style={{ margin: '0.25rem 0 0', fontSize: '1.35rem', fontWeight: 700 }}>
            Candidate Offer Response
          </h1>
        </div>

        <div style={{ padding: '1.5rem' }}>
          {loading ? (
            <p style={{ color: '#475569', margin: 0 }}>Verifying your offer response link...</p>
          ) : confirmedResult ? (
            <div>
              <div
                style={{
                  background: confirmedResult.offer_status === 'Accepted' ? '#E6F6F5' : '#FEF2F2',
                  border: `1px solid ${confirmedResult.offer_status === 'Accepted' ? '#0FA6A6' : '#FCA5A5'}`,
                  color: '#18324B',
                  padding: '1rem',
                  borderRadius: '8px',
                  marginBottom: '1rem',
                }}
              >
                <div style={{ fontWeight: 700, marginBottom: '0.35rem' }}>
                  Offer {confirmedResult.offer_status}
                </div>
                <p style={{ margin: 0 }}>{confirmedResult.message}</p>
              </div>
              <p style={{ fontSize: '0.9rem', color: '#475569', margin: 0 }}>
                Offer Reference: <strong>{confirmedResult.offer_code}</strong>
              </p>
            </div>
          ) : errorMessage && !offerInfo ? (
            <div
              style={{
                background: '#FEF2F2',
                border: '1px solid #FCA5A5',
                color: '#991B1B',
                padding: '1rem',
                borderRadius: '8px',
              }}
            >
              <div style={{ fontWeight: 700, marginBottom: '0.25rem' }}>Link Unavailable</div>
              <p style={{ margin: 0, fontSize: '0.92rem' }}>{errorMessage}</p>
            </div>
          ) : offerInfo ? (
            <form onSubmit={handleConfirm}>
              <p style={{ marginTop: 0, color: '#18324B', lineHeight: 1.5 }}>
                Hello <strong>{offerInfo.candidate_name}</strong>, please confirm your decision for Offer{' '}
                <strong>{offerInfo.offer_code}</strong>.
              </p>

              <div
                style={{
                  background: isAccept ? '#E6F6F5' : '#FEF2F2',
                  border: `1px solid ${isAccept ? '#0FA6A6' : '#FCA5A5'}`,
                  borderRadius: '8px',
                  padding: '0.85rem 1rem',
                  marginBottom: '1rem',
                  fontSize: '0.92rem',
                  color: '#18324B',
                }}
              >
                Selected Action:{' '}
                <strong>{isAccept ? 'Accept Offer' : 'Reject Offer'}</strong>
              </div>

              <div
                style={{
                  background: '#F8FAFC',
                  border: '1px solid #DCE6EC',
                  borderRadius: '8px',
                  padding: '0.85rem 1rem',
                  marginBottom: '1rem',
                  fontSize: '0.88rem',
                  color: '#334155',
                  display: 'grid',
                  gap: '0.4rem',
                }}
              >
                <div><strong>Offer Reference:</strong> {offerInfo.offer_code}</div>
                <div><strong>Designation:</strong> {offerInfo.designation}</div>
                <div><strong>Job Opening:</strong> {offerInfo.job_title}</div>
                <div><strong>Compensation:</strong> {offerInfo.salary_display}</div>
                <div><strong>Joining Date:</strong> {offerInfo.joining_date || '—'}</div>
              </div>

              {errorMessage && (
                <div
                  style={{
                    background: '#FEF2F2',
                    border: '1px solid #FCA5A5',
                    color: '#991B1B',
                    padding: '0.75rem',
                    borderRadius: '6px',
                    marginBottom: '1rem',
                    fontSize: '0.88rem',
                  }}
                >
                  {errorMessage}
                </div>
              )}

              <div style={{ marginBottom: '1rem' }}>
                <label
                  htmlFor="offer-response-remarks"
                  style={{ display: 'block', fontWeight: 600, fontSize: '0.85rem', color: '#18324B', marginBottom: '0.35rem' }}
                >
                  Comments / Remarks (Optional)
                </label>
                <textarea
                  id="offer-response-remarks"
                  rows={3}
                  value={remarks}
                  onChange={(e) => setRemarks(e.target.value)}
                  disabled={submitting}
                  placeholder={isAccept ? 'Optional note for HR...' : 'Optional reason for declining...'}
                  style={{
                    width: '100%',
                    padding: '0.6rem 0.75rem',
                    borderRadius: '6px',
                    border: '1px solid #CBD5E1',
                    fontSize: '0.9rem',
                  }}
                />
              </div>

              <button
                type="submit"
                disabled={submitting}
                style={{
                  width: '100%',
                  padding: '0.75rem 1rem',
                  borderRadius: '8px',
                  border: 'none',
                  background: isAccept ? '#0FA6A6' : '#DC2626',
                  color: '#FFFFFF',
                  fontWeight: 600,
                  fontSize: '0.95rem',
                  cursor: submitting ? 'not-allowed' : 'pointer',
                  opacity: submitting ? 0.75 : 1,
                }}
              >
                {submitting
                  ? 'Submitting...'
                  : (isAccept ? 'Confirm Offer Acceptance' : 'Confirm Offer Rejection')}
              </button>
            </form>
          ) : null}
        </div>
      </div>
    </div>
  );
};

export default OfferResponse;
