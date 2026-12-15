import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import ModeGate from './components/ModeGate';
import RequireMode from './components/RequireMode';
import BackupPage from './pages/BackupPage';
import BanksPage from './pages/BanksPage';
import CashPage from './pages/CashPage';
import CollectionDetailPage from './pages/CollectionDetailPage';
import CollectionsPage from './pages/CollectionsPage';
import CustomersPage from './pages/CustomersPage';
import DashboardScreen from './pages/DashboardScreen';
import DataTransferPage from './pages/DataTransferPage';
import ExpensePage from './pages/ExpensePage';
import FinanceDetailPage from './pages/FinanceDetailPage';
import FinancePage from './pages/FinancePage';
import FirstAdminScreen from './pages/FirstAdminScreen';
import IncomePage from './pages/IncomePage';
import LandDetailPage from './pages/LandDetailPage';
import LandsPage from './pages/LandsPage';
import LedgerPage from './pages/LedgerPage';
import LicenseScreen from './pages/LicenseScreen';
import LoginScreen from './pages/LoginScreen';
import PendingDuesPage from './pages/PendingDuesPage';
import ReportsPage from './pages/ReportsPage';
import SettingsPage from './pages/SettingsPage';

function Protected({ children }) {
  return <ModeGate>{children}</ModeGate>;
}

export default function App() {
  return (
    <BrowserRouter>
      <Routes>
        <Route path="/setup" element={<Navigate to="/login" replace />} />
        <Route
          path="/first-admin"
          element={
            <RequireMode>
              <FirstAdminScreen />
            </RequireMode>
          }
        />
        <Route
          path="/login"
          element={
            <RequireMode>
              <LoginScreen />
            </RequireMode>
          }
        />
        <Route
          path="/"
          element={
            <ModeGate>
              <DashboardScreen />
            </ModeGate>
          }
        />
        <Route
          path="/license"
          element={
            <ModeGate>
              <LicenseScreen />
            </ModeGate>
          }
        />
        <Route path="/customers" element={<Protected><CustomersPage /></Protected>} />
        <Route path="/finance" element={<Protected><FinancePage /></Protected>} />
        <Route path="/finance/:id" element={<Protected><FinanceDetailPage /></Protected>} />
        <Route path="/collections" element={<Protected><CollectionsPage /></Protected>} />
        <Route path="/collections/:id" element={<Protected><CollectionDetailPage /></Protected>} />
        <Route path="/pending-dues" element={<Protected><PendingDuesPage /></Protected>} />
        <Route path="/banks" element={<Protected><BanksPage /></Protected>} />
        <Route path="/cash" element={<Protected><CashPage /></Protected>} />
        <Route path="/lands" element={<Protected><LandsPage /></Protected>} />
        <Route path="/lands/:id" element={<Protected><LandDetailPage /></Protected>} />
        <Route path="/income" element={<Protected><IncomePage /></Protected>} />
        <Route path="/expense" element={<Protected><ExpensePage /></Protected>} />
        <Route path="/ledger" element={<Protected><LedgerPage /></Protected>} />
        <Route path="/reports" element={<Protected><ReportsPage /></Protected>} />
        <Route path="/backup" element={<Protected><BackupPage /></Protected>} />
        <Route path="/settings" element={<Protected><SettingsPage /></Protected>} />
        <Route path="/data-transfer" element={<Protected><DataTransferPage /></Protected>} />
        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </BrowserRouter>
  );
}
