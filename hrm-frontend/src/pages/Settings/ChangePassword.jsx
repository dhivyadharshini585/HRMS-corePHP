import { useState } from 'react';
import { Mail, ShieldCheck, KeyRound } from 'lucide-react';
import { useAuthContext } from '../../context/AuthContext';
import { requestSelfServicePasswordReset } from '../../services/selfServicePasswordService';
import AlertBanner from '../../components/common/AlertBanner';

export default function ChangePassword() {
  const { user, getPrimaryRole } = useAuthContext();
  const [sending, setSending] = useState(false);
  const [successMsg, setSuccessMsg] = useState('');
  const [errorMsg, setErrorMsg] = useState('');

  const handleSendResetLink = async () => {
    if (sending) return;
    setSending(true);
    setSuccessMsg('');
    setErrorMsg('');

    try {
      const res = await requestSelfServicePasswordReset();
      setSuccessMsg(res.message || 'A password reset link has been sent to your registered email address.');
    } catch (err) {
      setErrorMsg(err.response?.data?.message || 'Failed to send password reset email. Please try again later.');
    } finally {
      setSending(false);
    }
  };

  return (
    <div className="employee-form-page" style={{ maxWidth: '680px', margin: '0 auto' }}>
      <div className="page-header">
        <h1 className="page-title" style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
          <KeyRound size={22} color="#0FA6A6" />
          Change Password
        </h1>
      </div>

      <AlertBanner type="success" message={successMsg} onClose={() => setSuccessMsg('')} />
      <AlertBanner type="error" message={errorMsg} onClose={() => setErrorMsg('')} />

      <div
        style={{
          backgroundColor: '#FFFFFF',
          border: '1px solid #DCE6EC',
          borderRadius: '12px',
          padding: '1.75rem',
          boxShadow: '0 2px 10px rgba(18, 52, 90, 0.05)',
        }}
      >
        <div style={{ display: 'flex', alignItems: 'flex-start', gap: '0.9rem', marginBottom: '1.25rem' }}>
          <div
            style={{
              width: '44px',
              height: '44px',
              borderRadius: '10px',
              backgroundColor: '#E6F6F5',
              color: '#0FA6A6',
              display: 'flex',
              alignItems: 'center',
              justifyContent: 'center',
              flexShrink: 0,
            }}
          >
            <ShieldCheck size={22} />
          </div>
          <div>
            <h2 style={{ margin: '0 0 0.35rem 0', fontSize: '1.1rem', color: '#12345A', fontWeight: 700 }}>
              Email-Verified Password Change
            </h2>
            <p style={{ margin: 0, fontSize: '0.9rem', color: '#64748B', lineHeight: 1.5 }}>
              For your security, a single-use password reset link will be sent to your registered email address. The link expires in 15 minutes.
            </p>
          </div>
        </div>

        <div
          style={{
            backgroundColor: '#F4F8FA',
            border: '1px solid #DCE6EC',
            borderRadius: '8px',
            padding: '1rem 1.25rem',
            marginBottom: '1.5rem',
            display: 'grid',
            gap: '0.5rem',
            fontSize: '0.9rem',
          }}
        >
          <div>
            <span style={{ color: '#64748B', fontWeight: 500 }}>Account Holder: </span>
            <strong style={{ color: '#18324B' }}>{user?.name || 'Authenticated User'}</strong>
            <span style={{ color: '#64748B', marginLeft: '0.5rem' }}>({getPrimaryRole()})</span>
          </div>
          <div>
            <span style={{ color: '#64748B', fontWeight: 500 }}>Registered Email: </span>
            <strong style={{ color: '#12345A' }}>{user?.email || '—'}</strong>
          </div>
        </div>

        <button
          type="button"
          className="btn-primary"
          onClick={handleSendResetLink}
          disabled={sending}
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            gap: '0.5rem',
            padding: '0.7rem 1.35rem',
          }}
        >
          <Mail size={18} />
          {sending ? 'Sending Reset Link...' : 'Send Password Reset Link'}
        </button>
      </div>
    </div>
  );
}
