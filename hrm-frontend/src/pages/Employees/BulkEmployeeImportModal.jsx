import { useState, useRef } from 'react';
import {
  FileSpreadsheet,
  Download,
  Upload,
  CheckCircle2,
  AlertCircle,
  X,
  RefreshCw,
  FileWarning,
} from 'lucide-react';
import {
  downloadBulkEmployeeTemplate,
  previewBulkEmployeeImport,
  confirmBulkEmployeeImport,
  retryBulkActivationEmails,
} from '../../services/employeeService';
import AlertBanner from '../../components/common/AlertBanner';
import { useAuthContext } from '../../context/AuthContext';

export default function BulkEmployeeImportModal({ isOpen, onClose, onImportSuccess }) {
  const { hasRole } = useAuthContext();
  const canManageCredentials = hasRole('Super Admin') || hasRole('HR Admin');
  const fileInputRef = useRef(null);

  const [step, setStep] = useState('upload'); // 'upload' | 'preview' | 'summary'
  const [selectedFile, setSelectedFile] = useState(null);
  const [downloadingTpl, setDownloadingTpl] = useState(false);
  const [uploading, setUploading] = useState(false);
  const [uploadProgress, setUploadProgress] = useState(0);
  const [importing, setImporting] = useState(false);
  const [retryingEmails, setRetryingEmails] = useState(false);

  const [bannerError, setBannerError] = useState('');
  const [bannerSuccess, setBannerSuccess] = useState('');

  const [previewData, setPreviewData] = useState(null);
  const [filterMode, setFilterMode] = useState('all'); // 'all' | 'valid' | 'invalid'
  const [importSummary, setImportSummary] = useState(null);

  if (!isOpen) return null;

  const resetModal = () => {
    setStep('upload');
    setSelectedFile(null);
    setUploadProgress(0);
    setPreviewData(null);
    setImportSummary(null);
    setBannerError('');
    setBannerSuccess('');
    setFilterMode('all');
    if (fileInputRef.current) {
      fileInputRef.current.value = '';
    }
  };

  const handleClose = () => {
    const didImport = (importSummary?.imported_count || 0) > 0;
    resetModal();
    onClose(didImport);
  };

  const handleDownloadTemplate = async () => {
    setDownloadingTpl(true);
    setBannerError('');
    try {
      const blob = await downloadBulkEmployeeTemplate();
      const url = window.URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = 'BSmartHR_Bulk_Employee_Import_Template.xlsx';
      document.body.appendChild(a);
      a.click();
      a.remove();
      window.URL.revokeObjectURL(url);
      setBannerSuccess('Excel template downloaded successfully.');
    } catch (err) {
      setBannerError(err.response?.data?.message || 'Failed to download Excel template.');
    } finally {
      setDownloadingTpl(false);
    }
  };

  const handleFileChange = (e) => {
    const file = e.target.files?.[0] || null;
    setBannerError('');
    if (file && !file.name.toLowerCase().endsWith('.xlsx')) {
      setBannerError('Invalid file format. Please select an .xlsx Excel file.');
      setSelectedFile(null);
      return;
    }
    setSelectedFile(file);
  };

  const handleUploadAndPreview = async () => {
    if (!selectedFile) {
      setBannerError('Please select an .xlsx file first.');
      return;
    }
    setUploading(true);
    setUploadProgress(0);
    setBannerError('');
    setBannerSuccess('');

    try {
      const data = await previewBulkEmployeeImport(selectedFile, (evt) => {
        if (evt.total) {
          setUploadProgress(Math.round((evt.loaded * 100) / evt.total));
        }
      });
      setPreviewData(data);
      setStep('preview');
    } catch (err) {
      setBannerError(err.response?.data?.message || 'Failed to parse or validate the uploaded Excel file.');
    } finally {
      setUploading(false);
    }
  };

  const handleConfirmImport = async () => {
    if (!previewData || previewData.valid_count === 0 || importing) return;
    setImporting(true);
    setBannerError('');
    setBannerSuccess('');

    try {
      const result = await confirmBulkEmployeeImport(previewData.rows);
      setImportSummary(result);
      setStep('summary');
      if (result.imported_count > 0 && onImportSuccess) {
        onImportSuccess(result);
      }
    } catch (err) {
      setBannerError(err.response?.data?.message || 'Bulk employee import failed.');
    } finally {
      setImporting(false);
    }
  };

  const handleRetryEmails = async () => {
    const failedIds = (importSummary?.email_failures || [])
      .map((f) => f.employee_id)
      .filter(Boolean);
    if (failedIds.length === 0 || retryingEmails) return;

    setRetryingEmails(true);
    setBannerError('');
    setBannerSuccess('');
    try {
      const res = await retryBulkActivationEmails(failedIds);
      setImportSummary((prev) => ({
        ...prev,
        emails_sent: (prev.emails_sent || 0) + (res.emails_sent || 0),
        emails_failed: res.emails_failed || 0,
        email_failures: res.email_failures || [],
      }));
      if (res.emails_sent > 0) {
        setBannerSuccess(`Successfully sent ${res.emails_sent} credentials email(s).`);
      }
      if (res.emails_failed > 0) {
        setBannerError(`${res.emails_failed} credentials email(s) still failed to send.`);
      }
    } catch (err) {
      setBannerError(err.response?.data?.message || 'Failed to retry activation emails.');
    } finally {
      setRetryingEmails(false);
    }
  };

  const handleDownloadErrorReport = () => {
    const failed = importSummary?.failed_rows || [];
    if (failed.length === 0) return;

    const escapeCsv = (val) => {
      const str = String(val ?? '');
      if (str.includes(',') || str.includes('"') || str.includes('\n')) {
        return `"${str.replace(/"/g, '""')}"`;
      }
      return str;
    };

    const headers = ['Excel Row', 'Employee ID', 'First Name', 'Last Name', 'Work Email', 'Department', 'Designation', 'Errors'];
    const lines = [headers.join(',')];

    for (const row of failed) {
      const raw = row.raw || {};
      lines.push([
        escapeCsv(row.excel_row),
        escapeCsv(row.employee_code || raw['Employee ID'] || ''),
        escapeCsv(raw['First Name'] || ''),
        escapeCsv(raw['Last Name'] || ''),
        escapeCsv(row.email || raw['Work Email'] || ''),
        escapeCsv(raw['Department'] || ''),
        escapeCsv(raw['Designation'] || ''),
        escapeCsv((row.errors || []).join(' | ')),
      ].join(','));
    }

    const blob = new Blob([lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
    const url = window.URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `BSmartHR_Bulk_Import_Errors_${new Date().toISOString().slice(0, 10)}.csv`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    window.URL.revokeObjectURL(url);
  };

  const filteredPreviewRows = (previewData?.rows || []).filter((r) => {
    if (filterMode === 'valid') return r.valid;
    if (filterMode === 'invalid') return !r.valid;
    return true;
  });

  return (
    <div
      style={{
        position: 'fixed',
        inset: 0,
        backgroundColor: 'rgba(18, 52, 90, 0.55)',
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        zIndex: 1100,
        padding: '1rem',
      }}
    >
      <div
        style={{
          backgroundColor: '#FFFFFF',
          borderRadius: '12px',
          width: '100%',
          maxWidth: '1080px',
          maxHeight: '90vh',
          display: 'flex',
          flexDirection: 'column',
          boxShadow: '0 20px 45px rgba(18, 52, 90, 0.25)',
          border: '1px solid #DCE6EC',
          overflow: 'hidden',
        }}
      >
        {/* Header */}
        <div
          style={{
            backgroundColor: '#12345A',
            color: '#FFFFFF',
            padding: '1rem 1.5rem',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'space-between',
          }}
        >
          <div style={{ display: 'flex', alignItems: 'center', gap: '0.75rem' }}>
            <FileSpreadsheet size={22} color="#0FA6A6" />
            <div>
              <h2 style={{ margin: 0, fontSize: '1.125rem', fontWeight: 700, color: '#FFFFFF' }}>
                Bulk Employee Import (Excel)
              </h2>
              <p style={{ margin: 0, fontSize: '0.8rem', color: '#CBD5E1' }}>
                Download template, validate employee records, preview errors, and import safely.
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={handleClose}
            aria-label="Close modal"
            style={{
              background: 'transparent',
              border: 'none',
              color: '#FFFFFF',
              cursor: 'pointer',
              padding: '0.25rem',
              display: 'flex',
              alignItems: 'center',
            }}
          >
            <X size={20} />
          </button>
        </div>

        {/* Body */}
        <div style={{ padding: '1.5rem', overflowY: 'auto', flex: 1, backgroundColor: '#F4F8FA' }}>
          <AlertBanner type="error" message={bannerError} onClose={() => setBannerError('')} />
          <AlertBanner type="success" message={bannerSuccess} onClose={() => setBannerSuccess('')} />

          {step === 'upload' && (
            <div style={{ display: 'grid', gap: '1.25rem' }}>
              {/* Step 1: Download Template */}
              <div
                style={{
                  backgroundColor: '#FFFFFF',
                  border: '1px solid #DCE6EC',
                  borderRadius: '10px',
                  padding: '1.25rem',
                  display: 'flex',
                  flexWrap: 'wrap',
                  alignItems: 'center',
                  justifyContent: 'space-between',
                  gap: '1rem',
                }}
              >
                <div>
                  <h3 style={{ margin: '0 0 0.25rem 0', fontSize: '1rem', color: '#12345A' }}>
                    1. Download BSmartHR Employee Import Template
                  </h3>
                  <p style={{ margin: 0, fontSize: '0.85rem', color: '#64748B' }}>
                    Includes all 26 Employee Master columns, manual form fields, live HRMS dropdowns, and an Instructions sheet.
                  </p>
                </div>
                <button
                  type="button"
                  onClick={handleDownloadTemplate}
                  disabled={downloadingTpl}
                  style={{
                    backgroundColor: '#0FA6A6',
                    color: '#FFFFFF',
                    border: 'none',
                    borderRadius: '8px',
                    padding: '0.625rem 1.125rem',
                    fontWeight: 600,
                    fontSize: '0.875rem',
                    cursor: downloadingTpl ? 'not-allowed' : 'pointer',
                    display: 'inline-flex',
                    alignItems: 'center',
                    gap: '0.5rem',
                  }}
                >
                  <Download size={16} />
                  {downloadingTpl ? 'Generating Template...' : 'Download Excel Template (.xlsx)'}
                </button>
              </div>

              {/* Step 2: Upload Completed File */}
              <div
                style={{
                  backgroundColor: '#FFFFFF',
                  border: '1px solid #DCE6EC',
                  borderRadius: '10px',
                  padding: '1.25rem',
                }}
              >
                <h3 style={{ margin: '0 0 0.5rem 0', fontSize: '1rem', color: '#12345A' }}>
                  2. Upload Completed Excel Workbook (.xlsx)
                </h3>
                <p style={{ margin: '0 0 1rem 0', fontSize: '0.85rem', color: '#64748B' }}>
                  Passwords are never included in Excel. Employees with &ldquo;Create User Login Account = Yes&rdquo; receive their login email and generated password via email using the standard HRMS account creation flow.
                </p>

                <div
                  style={{
                    border: '2px dashed #0FA6A6',
                    backgroundColor: '#E6F6F5',
                    borderRadius: '10px',
                    padding: '1.75rem',
                    textAlign: 'center',
                  }}
                >
                  <input
                    ref={fileInputRef}
                    type="file"
                    accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                    onChange={handleFileChange}
                    style={{ display: 'none' }}
                    id="bulk-excel-file-input"
                  />
                  <label
                    htmlFor="bulk-excel-file-input"
                    style={{
                      cursor: 'pointer',
                      display: 'inline-flex',
                      flexDirection: 'column',
                      alignItems: 'center',
                      gap: '0.5rem',
                      color: '#12345A',
                    }}
                  >
                    <Upload size={28} color="#0FA6A6" />
                    <span style={{ fontWeight: 600, fontSize: '0.95rem' }}>
                      {selectedFile ? selectedFile.name : 'Click to choose an .xlsx file'}
                    </span>
                    <span style={{ fontSize: '0.8rem', color: '#64748B' }}>
                      {selectedFile
                        ? `${(selectedFile.size / 1024).toFixed(1)} KB selected`
                        : 'Maximum file size: 10 MB (.xlsx only)'}
                    </span>
                  </label>
                </div>

                {uploading && (
                  <div style={{ marginTop: '1rem' }}>
                    <div style={{ fontSize: '0.8rem', color: '#12345A', marginBottom: '0.35rem', fontWeight: 600 }}>
                      Uploading &amp; validating rows... {uploadProgress}%
                    </div>
                    <div style={{ height: '8px', backgroundColor: '#DCE6EC', borderRadius: '999px', overflow: 'hidden' }}>
                      <div style={{ width: `${uploadProgress}%`, height: '100%', backgroundColor: '#0FA6A6', transition: 'width 0.2s' }} />
                    </div>
                  </div>
                )}
              </div>
            </div>
          )}

          {step === 'preview' && previewData && (
            <div style={{ display: 'grid', gap: '1rem' }}>
              {/* Summary Strip */}
              <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.75rem', alignItems: 'center', justifyContent: 'space-between' }}>
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.75rem' }}>
                  <span style={{ backgroundColor: '#FFFFFF', border: '1px solid #DCE6EC', padding: '0.4rem 0.85rem', borderRadius: '8px', fontSize: '0.85rem', fontWeight: 600, color: '#12345A' }}>
                    Total Rows: {previewData.total_rows}
                  </span>
                  <span style={{ backgroundColor: '#E6F6F5', border: '1px solid #0FA6A6', padding: '0.4rem 0.85rem', borderRadius: '8px', fontSize: '0.85rem', fontWeight: 600, color: '#0F766E' }}>
                    Valid: {previewData.valid_count}
                  </span>
                  <span style={{ backgroundColor: previewData.invalid_count > 0 ? '#FEF2F2' : '#FFFFFF', border: `1px solid ${previewData.invalid_count > 0 ? '#FCA5A5' : '#DCE6EC'}`, padding: '0.4rem 0.85rem', borderRadius: '8px', fontSize: '0.85rem', fontWeight: 600, color: previewData.invalid_count > 0 ? '#B91C1C' : '#64748B' }}>
                    Invalid: {previewData.invalid_count}
                  </span>
                </div>

                <div style={{ display: 'flex', gap: '0.4rem' }}>
                  {['all', 'valid', 'invalid'].map((mode) => (
                    <button
                      key={mode}
                      type="button"
                      onClick={() => setFilterMode(mode)}
                      style={{
                        padding: '0.4rem 0.75rem',
                        borderRadius: '6px',
                        border: '1px solid #DCE6EC',
                        backgroundColor: filterMode === mode ? '#12345A' : '#FFFFFF',
                        color: filterMode === mode ? '#FFFFFF' : '#18324B',
                        fontSize: '0.8rem',
                        fontWeight: 600,
                        cursor: 'pointer',
                        textTransform: 'capitalize',
                      }}
                    >
                      {mode}
                    </button>
                  ))}
                </div>
              </div>

              {previewData.invalid_count > 0 && (
                <div style={{ backgroundColor: '#FFFBEB', border: '1px solid #FCD34D', borderRadius: '8px', padding: '0.75rem 1rem', fontSize: '0.85rem', color: '#92400E' }}>
                  {previewData.invalid_count} row(s) have validation errors. Only valid rows will be imported if you proceed, and failed rows will remain available in the downloadable error report.
                </div>
              )}

              {/* Preview Table */}
              <div style={{ backgroundColor: '#FFFFFF', border: '1px solid #DCE6EC', borderRadius: '10px', overflowX: 'auto', maxHeight: '420px' }}>
                <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: '0.82rem' }}>
                  <thead>
                    <tr style={{ backgroundColor: '#12345A', color: '#FFFFFF', position: 'sticky', top: 0 }}>
                      <th style={{ padding: '0.65rem 0.75rem', textAlign: 'left' }}>Excel Row</th>
                      <th style={{ padding: '0.65rem 0.75rem', textAlign: 'left' }}>Employee ID</th>
                      <th style={{ padding: '0.65rem 0.75rem', textAlign: 'left' }}>Full Name</th>
                      <th style={{ padding: '0.65rem 0.75rem', textAlign: 'left' }}>Work Email</th>
                      <th style={{ padding: '0.65rem 0.75rem', textAlign: 'left' }}>Department</th>
                      <th style={{ padding: '0.65rem 0.75rem', textAlign: 'left' }}>Designation</th>
                      <th style={{ padding: '0.65rem 0.75rem', textAlign: 'left' }}>Login</th>
                      <th style={{ padding: '0.65rem 0.75rem', textAlign: 'left' }}>Status &amp; Validation Errors</th>
                    </tr>
                  </thead>
                  <tbody>
                    {filteredPreviewRows.map((row) => (
                      <tr
                        key={row.excel_row}
                        style={{
                          borderBottom: '1px solid #DCE6EC',
                          backgroundColor: row.valid ? '#FFFFFF' : '#FEF2F2',
                        }}
                      >
                        <td style={{ padding: '0.6rem 0.75rem', fontWeight: 600, color: '#12345A' }}>Row {row.excel_row}</td>
                        <td style={{ padding: '0.6rem 0.75rem' }}>{row.data?.employee_code || '—'}</td>
                        <td style={{ padding: '0.6rem 0.75rem' }}>{row.data?.full_name || '—'}</td>
                        <td style={{ padding: '0.6rem 0.75rem' }}>{row.data?.email || '—'}</td>
                        <td style={{ padding: '0.6rem 0.75rem' }}>{row.data?.department_name || '—'}</td>
                        <td style={{ padding: '0.6rem 0.75rem' }}>{row.data?.designation_title || '—'}</td>
                        <td style={{ padding: '0.6rem 0.75rem' }}>
                          {row.data?.create_user_login_account ? `Yes (${row.data?.system_role})` : 'No'}
                        </td>
                        <td style={{ padding: '0.6rem 0.75rem' }}>
                          {row.valid ? (
                            <span style={{ display: 'inline-flex', alignItems: 'center', gap: '0.3rem', color: '#0F766E', fontWeight: 600 }}>
                              <CheckCircle2 size={14} /> Valid
                            </span>
                          ) : (
                            <div style={{ color: '#B91C1C' }}>
                              <div style={{ display: 'inline-flex', alignItems: 'center', gap: '0.3rem', fontWeight: 600, marginBottom: '0.2rem' }}>
                                <AlertCircle size={14} /> Invalid
                              </div>
                              <ul style={{ margin: 0, paddingLeft: '1rem' }}>
                                {row.errors.map((err, i) => (
                                  <li key={i}>{err}</li>
                                ))}
                              </ul>
                            </div>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          )}

          {step === 'summary' && importSummary && (
            <div style={{ display: 'grid', gap: '1rem' }}>
              {/* KPI Cards */}
              <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(150px, 1fr))', gap: '0.75rem' }}>
                {[
                  { label: 'Total Rows', value: importSummary.total_rows, color: '#12345A' },
                  { label: 'Imported', value: importSummary.imported_count, color: '#0F766E' },
                  { label: 'Failed Rows', value: importSummary.failed_count, color: importSummary.failed_count > 0 ? '#B91C1C' : '#64748B' },
                  { label: 'Logins Created', value: importSummary.login_accounts_created, color: '#12345A' },
                  { label: 'Emails Sent', value: importSummary.emails_sent, color: '#0FA6A6' },
                  { label: 'Emails Failed', value: importSummary.emails_failed, color: importSummary.emails_failed > 0 ? '#B45309' : '#64748B' },
                ].map((stat) => (
                  <div key={stat.label} style={{ backgroundColor: '#FFFFFF', border: '1px solid #DCE6EC', borderRadius: '10px', padding: '0.9rem' }}>
                    <div style={{ fontSize: '0.78rem', color: '#64748B', fontWeight: 500 }}>{stat.label}</div>
                    <div style={{ fontSize: '1.5rem', fontWeight: 700, color: stat.color, marginTop: '0.2rem' }}>{stat.value}</div>
                  </div>
                ))}
              </div>

              {/* Email Failures Section */}
              {(importSummary.email_failures?.length || 0) > 0 && (
                <div style={{ backgroundColor: '#FFFBEB', border: '1px solid #FCD34D', borderRadius: '10px', padding: '1rem' }}>
                  <div style={{ display: 'flex', flexWrap: 'wrap', justifyContent: 'space-between', alignItems: 'center', gap: '0.75rem', marginBottom: '0.75rem' }}>
                    <div>
                      <h4 style={{ margin: 0, color: '#92400E', fontSize: '0.95rem' }}>
                        Credentials Email Delivery Failures ({importSummary.email_failures.length})
                      </h4>
                      <p style={{ margin: '0.2rem 0 0 0', fontSize: '0.8rem', color: '#78350F' }}>
                        Employee records and login accounts were created safely without duplicates. You can retry sending login credentials now.
                      </p>
                    </div>
                    {canManageCredentials && (
                      <button
                        type="button"
                        onClick={handleRetryEmails}
                        disabled={retryingEmails}
                        style={{
                          backgroundColor: '#12345A',
                          color: '#FFFFFF',
                          border: 'none',
                          borderRadius: '8px',
                          padding: '0.5rem 0.9rem',
                          fontSize: '0.82rem',
                          fontWeight: 600,
                          cursor: retryingEmails ? 'not-allowed' : 'pointer',
                          display: 'inline-flex',
                          alignItems: 'center',
                          gap: '0.4rem',
                        }}
                      >
                        <RefreshCw size={14} />
                        {retryingEmails ? 'Retrying...' : 'Retry Failed Emails'}
                      </button>
                    )}
                  </div>
                  <ul style={{ margin: 0, paddingLeft: '1.2rem', fontSize: '0.82rem', color: '#78350F' }}>
                    {importSummary.email_failures.map((f, idx) => (
                      <li key={idx}>
                        <strong>{f.employee_code}</strong> ({f.email}): {f.error}
                      </li>
                    ))}
                  </ul>
                </div>
              )}

              {/* Failed Rows Section */}
              {(importSummary.failed_rows?.length || 0) > 0 && (
                <div style={{ backgroundColor: '#FFFFFF', border: '1px solid #FCA5A5', borderRadius: '10px', padding: '1rem' }}>
                  <div style={{ display: 'flex', flexWrap: 'wrap', justifyContent: 'space-between', alignItems: 'center', gap: '0.75rem', marginBottom: '0.75rem' }}>
                    <h4 style={{ margin: 0, color: '#B91C1C', fontSize: '0.95rem', display: 'flex', alignItems: 'center', gap: '0.4rem' }}>
                      <FileWarning size={16} /> Failed Rows ({importSummary.failed_rows.length})
                    </h4>
                    <button
                      type="button"
                      onClick={handleDownloadErrorReport}
                      style={{
                        backgroundColor: '#0FA6A6',
                        color: '#FFFFFF',
                        border: 'none',
                        borderRadius: '8px',
                        padding: '0.5rem 0.9rem',
                        fontSize: '0.82rem',
                        fontWeight: 600,
                        cursor: 'pointer',
                        display: 'inline-flex',
                        alignItems: 'center',
                        gap: '0.4rem',
                      }}
                    >
                      <Download size={14} />
                      Download Error Report (.csv)
                    </button>
                  </div>
                  <div style={{ maxHeight: '220px', overflowY: 'auto' }}>
                    <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: '0.8rem' }}>
                      <thead>
                        <tr style={{ backgroundColor: '#FEF2F2', color: '#991B1B', textAlign: 'left' }}>
                          <th style={{ padding: '0.5rem' }}>Excel Row</th>
                          <th style={{ padding: '0.5rem' }}>Employee ID</th>
                          <th style={{ padding: '0.5rem' }}>Work Email</th>
                          <th style={{ padding: '0.5rem' }}>Errors</th>
                        </tr>
                      </thead>
                      <tbody>
                        {importSummary.failed_rows.map((fr, idx) => (
                          <tr key={idx} style={{ borderTop: '1px solid #FECACA' }}>
                            <td style={{ padding: '0.5rem', fontWeight: 600 }}>Row {fr.excel_row}</td>
                            <td style={{ padding: '0.5rem' }}>{fr.employee_code || '—'}</td>
                            <td style={{ padding: '0.5rem' }}>{fr.email || '—'}</td>
                            <td style={{ padding: '0.5rem', color: '#B91C1C' }}>{(fr.errors || []).join('; ')}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                </div>
              )}
            </div>
          )}
        </div>

        {/* Footer */}
        <div
          style={{
            padding: '1rem 1.5rem',
            backgroundColor: '#FFFFFF',
            borderTop: '1px solid #DCE6EC',
            display: 'flex',
            justifyContent: 'space-between',
            alignItems: 'center',
            gap: '0.75rem',
          }}
        >
          <div>
            {step === 'preview' && (
              <button
                type="button"
                className="btn-secondary"
                onClick={() => {
                  setStep('upload');
                  setPreviewData(null);
                }}
                disabled={importing}
              >
                Upload Another File
              </button>
            )}
            {step === 'summary' && (
              <button
                type="button"
                className="btn-secondary"
                onClick={resetModal}
              >
                Import Another Sheet
              </button>
            )}
          </div>

          <div style={{ display: 'flex', gap: '0.75rem' }}>
            <button type="button" className="btn-secondary" onClick={handleClose} disabled={uploading || importing}>
              {step === 'summary' ? 'Done' : 'Cancel'}
            </button>

            {step === 'upload' && (
              <button
                type="button"
                className="btn-primary"
                onClick={handleUploadAndPreview}
                disabled={!selectedFile || uploading}
              >
                {uploading ? 'Validating...' : 'Upload & Preview'}
              </button>
            )}

            {step === 'preview' && (
              <button
                type="button"
                className="btn-primary"
                onClick={handleConfirmImport}
                disabled={importing || (previewData?.valid_count || 0) === 0}
              >
                {importing ? 'Importing Employees...' : `Confirm Import (${previewData?.valid_count || 0} Valid)`}
              </button>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}
