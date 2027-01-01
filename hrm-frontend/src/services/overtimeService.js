import api from './api';

export const getOvertimeSettings = () => api.get('/payroll/overtime-settings');
export const updateOvertimeSettings = (data) => api.put('/payroll/overtime-settings', data);

export const getEligibleOvertimeDays = () => api.get('/overtime/eligible-days');
export const getOvertimeRequests = () => api.get('/overtime');
export const submitOvertimeRequest = (data) => api.post('/overtime', data);
export const approveOvertimeRequest = (id) => api.post(`/overtime/${id}/approve`);
export const rejectOvertimeRequest = (id, rejection_reason) => api.post(`/overtime/${id}/reject`, { rejection_reason });
export const resubmitOvertimeRequest = (id, employee_explanation) => api.post(`/overtime/${id}/resubmit`, { employee_explanation });

export const requestOvertimeCorrection = (id, data) => api.post(`/overtime/${id}/corrections`, data);
export const decideOvertimeCorrection = (corrId, data) => api.post(`/overtime/corrections/${corrId}/decide`, data);
export const sendOvertimeReminders = () => api.post('/overtime/send-deadline-reminders');

export default {
  getOvertimeSettings,
  updateOvertimeSettings,
  getEligibleOvertimeDays,
  getOvertimeRequests,
  submitOvertimeRequest,
  approveOvertimeRequest,
  rejectOvertimeRequest,
  resubmitOvertimeRequest,
  requestOvertimeCorrection,
  decideOvertimeCorrection,
  sendOvertimeReminders,
};
