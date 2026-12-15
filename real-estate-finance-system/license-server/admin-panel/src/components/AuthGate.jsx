import { useEffect, useState } from 'react';
import { Navigate } from 'react-router-dom';
import { adminApi } from '../api/adminApi';
import { apiErrorMessage } from '../api/client';
import { useAuthStore } from '../store/useAuthStore';

export default function AuthGate({ children }) {
  const token = useAuthStore((s) => s.token);
  const [state, setState] = useState({ loading: true, error: null, needsFirstTimeSetup: null });

  useEffect(() => {
    adminApi
      .status()
      .then((data) => setState({ loading: false, error: null, needsFirstTimeSetup: data.needs_first_time_setup }))
      .catch((error) => setState({ loading: false, error: apiErrorMessage(error, 'Could not reach the license server.'), needsFirstTimeSetup: null }));
  }, []);

  if (state.loading) {
    return <div className="flex h-screen items-center justify-center text-slate-500">Connecting&hellip;</div>;
  }

  if (state.error) {
    return (
      <div className="flex h-screen items-center justify-center">
        <div className="max-w-md rounded-lg border border-red-200 bg-red-50 p-6 text-center">
          <p className="font-medium text-red-800">Could not reach the license server</p>
          <p className="mt-2 text-sm text-red-700">{state.error}</p>
        </div>
      </div>
    );
  }

  if (state.needsFirstTimeSetup) {
    return <Navigate to="/setup" replace />;
  }

  if (!token) {
    return <Navigate to="/login" replace />;
  }

  return children;
}
