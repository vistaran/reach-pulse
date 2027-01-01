import React from 'react';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { Toaster } from 'sonner';
import { AuthProvider, useAuth } from '@/context/AuthContext';
import { AppLayout } from '@/components/layout/AppLayout';
import { LoginPage } from '@/pages/LoginPage';
import { DashboardPage } from '@/pages/DashboardPage';
import { CampaignsPage } from '@/pages/CampaignsPage';
import { CampaignDetailPage } from '@/pages/CampaignDetailPage';
import { ContactsPage } from '@/pages/ContactsPage';
import { GroupsPage } from '@/pages/GroupsPage';
import { TemplatesPage } from '@/pages/TemplatesPage';
import { SenderIdentitiesPage } from '@/pages/SenderIdentitiesPage';
import { DeliverabilityPage } from '@/pages/DeliverabilityPage';
import { SuppressionsPage } from '@/pages/SuppressionsPage';
import { SesSettingsPage } from '@/pages/SesSettingsPage';
import { AiSettingsPage } from '@/pages/AiSettingsPage';
import { CampaignAiPage } from '@/pages/CampaignAiPage';

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      retry: 1,
      refetchOnWindowFocus: false,
    },
  },
});

const ProtectedRoute: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const { user, loading } = useAuth();
  if (loading) {
    return <div className="min-h-screen flex items-center justify-center text-sm text-slate-500">Loading...</div>;
  }
  if (!user) {
    return <Navigate to="/login" replace />;
  }
  return <>{children}</>;
};

export function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <AuthProvider>
        <BrowserRouter>
          <Routes>
            <Route path="/login" element={<LoginPage />} />
            <Route
              path="/"
              element={
                <ProtectedRoute>
                  <AppLayout />
                </ProtectedRoute>
              }
            >
              <Route index element={<DashboardPage />} />
              <Route path="campaigns" element={<CampaignsPage />} />
              <Route path="campaigns/:id" element={<CampaignDetailPage />} />
              <Route path="campaigns/:id/ai" element={<CampaignAiPage />} />
              <Route path="contacts" element={<ContactsPage />} />
              <Route path="groups" element={<GroupsPage />} />
              <Route path="templates" element={<TemplatesPage />} />
              <Route path="senders" element={<SenderIdentitiesPage />} />
              <Route path="deliverability" element={<DeliverabilityPage />} />
              <Route path="suppressions" element={<SuppressionsPage />} />
              <Route path="settings/ses" element={<SesSettingsPage />} />
              <Route path="settings/ai" element={<AiSettingsPage />} />
            </Route>
            <Route path="*" element={<Navigate to="/" replace />} />
          </Routes>
        </BrowserRouter>
        <Toaster position="bottom-right" richColors />
      </AuthProvider>
    </QueryClientProvider>
  );
}

export default App;
