(function () {
  const api = globalThis.UniServeConfig?.apiBase || 'http://127.0.0.1:8000/api';
  const nativeFetch = globalThis.fetch.bind(globalThis);
  const loginUrl = '../Landing/landing.html#staff-login';

  function readSession() {
    try { return JSON.parse(sessionStorage.getItem('ossuniserve_session') || '{}'); }
    catch (_) { return {}; }
  }

  function clearSession(message) {
    sessionStorage.removeItem('ossuniserve_session');
    sessionStorage.removeItem('uniserve_staff_navigation_started');
    sessionStorage.removeItem('uniserve_pending_staff_module');
    if (message) sessionStorage.setItem('ossuniserve_notice', message);
  }

  function redirectToLogin(message) {
    clearSession(message);
    location.replace(loginUrl);
    return null;
  }

  async function requireRole(role) {
    const session = readSession();
    if (!session.token) return redirectToLogin();

    let response;
    let result;
    try {
      response = await nativeFetch(api + '/session', {
        method: 'GET',
        cache: 'no-store',
        headers: { Accept: 'application/json', Authorization: 'Bearer ' + session.token },
        signal: AbortSignal.timeout(10000),
        credentials: 'omit'
      });
      result = await response.json();
    } catch (_) {
      return redirectToLogin('Unable to verify your staff session. Please sign in again.');
    }

    if (!response.ok) return redirectToLogin(response.status === 401
      ? 'Your session ended. Please sign in again.'
      : result.message || 'Your staff session could not be verified. Please sign in again.');
    if (!result.user || result.user.role !== role || result.user.active !== true) {
      return redirectToLogin('This account is not authorized for this dashboard. Please sign in again.');
    }

    sessionStorage.setItem('ossuniserve_session', JSON.stringify({ ...session, currentUser: result.user }));
    return result.user;
  }

  function invalidateOnLoginHistory() {
    const session = readSession();
    sessionStorage.removeItem('ossuniserve_session');
    if (!session.token) return Promise.resolve(null);
    return nativeFetch(api + '/logout', {
      method: 'POST',
      cache: 'no-store',
      keepalive: true,
      headers: { Accept: 'application/json', Authorization: 'Bearer ' + session.token }
    }).catch(() => null);
  }

  function cameFromHistory() {
    try { return performance.getEntriesByType('navigation')[0]?.type === 'back_forward'; }
    catch (_) { return false; }
  }

  function protectHistory(role, onVerified) {
    window.addEventListener('pageshow', event => {
      if (!event.persisted) return;
      document.documentElement.classList.add('staff-auth-pending');
      window.staffSessionReady = (async () => {
        const user = await requireRole(role);
        if (!user) return false;
        if (typeof onVerified === 'function') onVerified(user);
        document.documentElement.classList.remove('staff-auth-pending');
        return true;
      })();
    });
  }

  globalThis.UniServeStaffPageAuth = Object.freeze({ requireRole, invalidateOnLoginHistory, cameFromHistory, protectHistory });
})();
