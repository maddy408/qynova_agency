import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import AuthGate from './components/AuthGate';
import Shell from './components/Shell';
import CustomersPage from './pages/CustomersPage';
import LicenseDetailPage from './pages/LicenseDetailPage';
import LicensesPage from './pages/LicensesPage';
import LoginScreen from './pages/LoginScreen';
import SetupScreen from './pages/SetupScreen';

function Protected({ children }) {
  return (
    <AuthGate>
      <Shell>{children}</Shell>
    </AuthGate>
  );
}

export default function App() {
  return (
    <BrowserRouter>
      <Routes>
        <Route path="/setup" element={<SetupScreen />} />
        <Route path="/login" element={<LoginScreen />} />
        <Route path="/customers" element={<Protected><CustomersPage /></Protected>} />
        <Route path="/licenses" element={<Protected><LicensesPage /></Protected>} />
        <Route path="/licenses/:id" element={<Protected><LicenseDetailPage /></Protected>} />
        <Route path="*" element={<Navigate to="/customers" replace />} />
      </Routes>
    </BrowserRouter>
  );
}
