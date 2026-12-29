import axios from 'axios';

const api = axios.create({
  baseURL: import.meta.env.VITE_API_URL || '/api',
  timeout: 30_000,
  headers: {
    'Content-Type': 'application/json',
    Accept: 'application/json',
  },
});

api.interceptors.request.use((config) => {
  const token = localStorage.getItem('auth_token');
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  return config;
});

api.interceptors.response.use(
  (response) => response,
  (error) => {
    if (error.response?.status === 401) {
      localStorage.removeItem('auth_token');
      if (window.location.pathname !== '/login') {
        window.location.href = '/login';
      }
    }
    return Promise.reject(error);
  }
);

export function apiErrorMessage(error: unknown, fallback: string): string {
  const data = (error as { response?: { data?: any } })?.response?.data;
  if (!data) return fallback;

  if (Array.isArray(data.errors) && typeof data.errors[0] === 'string' && data.errors[0]) {
    return data.errors[0];
  }

  if (data.errors && typeof data.errors === 'object') {
    for (const value of Object.values(data.errors)) {
      if (Array.isArray(value) && typeof value[0] === 'string' && value[0]) {
        return value[0];
      }
      if (typeof value === 'string' && value) {
        return value;
      }
    }
  }

  if (typeof data.message === 'string' && data.message.trim() && data.message !== 'The given data was invalid.') {
    return data.message;
  }

  return fallback;
}

export default api;
