import { useEffect, useState } from 'react';
import { licenseApi } from '../api/licenseApi';
import { apiErrorMessage } from '../api/client';

/**
 * Shared by ModeGate (the authenticated app routes) and RequireMode
 * (/login, /first-admin) - both need to check license activation before
 * anything else, so this fetch/retry logic lives in one place rather than
 * being duplicated between them.
 */
export default function useLicenseGateStatus(dependencies) {
  const [state, setState] = useState({ loading: true, error: null, license: null });

  function recheck() {
    setState((s) => ({ ...s, loading: true }));
    licenseApi
      .publicStatus()
      .then((license) => setState({ loading: false, error: null, license }))
      .catch((error) => setState({ loading: false, error: apiErrorMessage(error, 'Could not reach the backend.'), license: null }));
  }

  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(recheck, dependencies);

  return { ...state, recheck };
}
