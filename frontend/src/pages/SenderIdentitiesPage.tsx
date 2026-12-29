import React, { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { StatusBadge } from '@/components/ui/StatusBadge';
import { useAuth } from '@/context/AuthContext';
import { toast } from 'sonner';
import { Plus, RefreshCw, Trash2, Info, X } from 'lucide-react';

export const SenderIdentitiesPage: React.FC = () => {
  const { user } = useAuth();
  const qc = useQueryClient();
  const [showForm, setShowForm] = useState(false);
  const [displayName, setDisplayName] = useState('');
  const [email, setEmail] = useState('');
  const [replyTo, setReplyTo] = useState('');
  const [verificationNotice, setVerificationNotice] = useState<string | null>(null);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['senders'],
    queryFn: async () => (await api.get('/senders')).data.data,
  });

  const createMutation = useMutation({
    mutationFn: (payload: any) => api.post('/senders', payload),
    onSuccess: (response, variables) => {
      const msg = response.data?.message || `Sender identity (${variables.email}) added. It will be verified in a few minutes.`;
      toast.success(msg);
      setVerificationNotice(`Verification email sent to ${variables.email}. It will be verified in a few minutes once confirmed—click the sync button to refresh its status.`);
      setShowForm(false);
      setDisplayName('');
      setEmail('');
      setReplyTo('');
      qc.invalidateQueries({ queryKey: ['senders'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to add sender')),
  });

  const verifyMutation = useMutation({
    mutationFn: (id: number) => api.post(`/senders/${id}/verify`),
    onSuccess: () => {
      toast.success('SES verification status synced');
      qc.invalidateQueries({ queryKey: ['senders'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to sync sender verification')),
  });

  const deleteMutation = useMutation({
    mutationFn: (id: number) => api.delete(`/senders/${id}`),
    onSuccess: () => {
      toast.success('Sender identity removed');
      qc.invalidateQueries({ queryKey: ['senders'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to remove sender')),
  });

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-semibold text-slate-900">Sender Identities</h1>
          <p className="text-sm text-slate-500">Manage verified company sender emails through Amazon SES</p>
        </div>
        {(user?.role === 'super_admin' || user?.role === 'manager') && (
          <button
            onClick={() => setShowForm(!showForm)}
            className="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md"
          >
            <Plus className="w-4 h-4" />
            Add Sender
          </button>
        )}
      </div>

      {showForm && (
        <form
          onSubmit={(e) => {
            e.preventDefault();
            createMutation.mutate({ display_name: displayName, email, reply_to_email: replyTo || email });
          }}
          className="bg-white p-6 rounded-xl border border-slate-200 shadow-sm grid grid-cols-1 md:grid-cols-3 gap-4"
        >
          <div>
            <label className="block text-xs font-medium text-slate-600 mb-1">Display Name</label>
            <input
              required
              value={displayName}
              onChange={(e) => setDisplayName(e.target.value)}
              placeholder="e.g. Jane Doe"
              className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
            />
          </div>
          <div>
            <label className="block text-xs font-medium text-slate-600 mb-1">Sender Email</label>
            <input
              type="email"
              required
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              placeholder="outreach@vistaran.com"
              className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
            />
          </div>
          <div>
            <label className="block text-xs font-medium text-slate-600 mb-1">Reply-To Email</label>
            <input
              type="email"
              value={replyTo}
              onChange={(e) => setReplyTo(e.target.value)}
              placeholder="Optional (defaults to sender)"
              className="w-full px-3 py-2 border border-slate-300 rounded-md text-sm"
            />
          </div>
          <div className="md:col-span-3 flex justify-end gap-2">
            <button type="button" onClick={() => setShowForm(false)} className="px-4 py-2 text-sm text-slate-600">
              Cancel
            </button>
            <button
              type="submit"
              disabled={createMutation.isPending}
              className="px-4 py-2 bg-blue-600 text-white text-sm font-medium rounded-md"
            >
              {createMutation.isPending ? 'Saving...' : 'Save & Verify'}
            </button>
          </div>
        </form>
      )}

      {verificationNotice && (
        <div className="bg-blue-50 border border-blue-200 rounded-lg p-4 text-sm text-blue-900 flex items-start justify-between gap-3">
          <div className="flex items-start gap-2.5">
            <Info className="w-4 h-4 text-blue-600 mt-0.5 shrink-0" />
            <span>{verificationNotice}</span>
          </div>
          <button
            type="button"
            onClick={() => setVerificationNotice(null)}
            aria-label="Dismiss notice"
            className="text-blue-500 hover:text-blue-700 shrink-0"
          >
            <X className="w-4 h-4" />
          </button>
        </div>
      )}

      <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 text-slate-500 border-b border-slate-200">
              <tr>
                <th className="px-6 py-3 font-medium">Sender</th>
                <th className="px-6 py-3 font-medium">Reply-To</th>
                <th className="px-6 py-3 font-medium">SES Verification</th>
                <th className="px-6 py-3 font-medium">DKIM</th>
                <th className="px-6 py-3 font-medium">Daily Usage</th>
                <th className="px-6 py-3 font-medium text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-200">
              {isLoading ? (
                <tr><td colSpan={6} className="px-6 py-8 text-center text-slate-400">Loading...</td></tr>
              ) : isError ? (
                <tr>
                  <td colSpan={6} className="px-6 py-8 text-center text-slate-500">
                    Could not load sender identities.{' '}
                    <button type="button" onClick={() => refetch()} className="text-blue-600 hover:underline">
                      Retry
                    </button>
                  </td>
                </tr>
              ) : data?.length > 0 ? (
                data.map((s: any) => (
                  <tr key={s.id} className="hover:bg-slate-50">
                    <td className="px-6 py-3">
                      <div className="font-medium text-slate-900">{s.display_name}</div>
                      <div className="text-xs text-slate-500">{s.email}</div>
                    </td>
                    <td className="px-6 py-3 text-slate-600">{s.reply_to_email || s.email}</td>
                    <td className="px-6 py-3"><StatusBadge status={s.verification_status} /></td>
                    <td className="px-6 py-3"><StatusBadge status={s.dkim_status} /></td>
                    <td className="px-6 py-3 text-slate-600">{s.daily_sent} / {s.daily_limit}</td>
                    <td className="px-6 py-3 text-right space-x-2">
                      <button
                        onClick={() => verifyMutation.mutate(s.id)}
                        title="Sync SES status"
                        className="p-1.5 text-slate-500 hover:text-blue-600 rounded hover:bg-slate-100"
                      >
                        <RefreshCw className="w-4 h-4" />
                      </button>
                      {user?.role === 'super_admin' && (
                        <button
                          onClick={() => deleteMutation.mutate(s.id)}
                          title="Delete"
                          className="p-1.5 text-slate-500 hover:text-red-600 rounded hover:bg-slate-100"
                        >
                          <Trash2 className="w-4 h-4" />
                        </button>
                      )}
                    </td>
                  </tr>
                ))
              ) : (
                <tr><td colSpan={6} className="px-6 py-8 text-center text-slate-400">No sender identities found.</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
};
