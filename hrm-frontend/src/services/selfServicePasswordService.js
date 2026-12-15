import api from './api';

export const requestSelfServicePasswordReset = async () => {
  const response = await api.post('/auth/self-service-password/request-reset');
  return response.data;
};

export const verifySelfServiceResetToken = async (token) => {
  const response = await api.post('/auth/self-service-password/verify-token', { token });
  return response.data;
};

export const resetSelfServicePassword = async (payload) => {
  const response = await api.post('/auth/self-service-password/reset', payload);
  return response.data;
};
