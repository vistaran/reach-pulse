import { useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import api from '@/lib/api';
import { Plus, CheckCircle2, Clock, RefreshCw } from 'lucide-react';

export default function SendersPage() {
  const qc = useQueryClient();
  const [showForm, setShowForm] = useState(false);
  const [displayName, setDisplayName] = useState('');
  const [email, setEmail] = useState('');

  const { data, isLoading } = useQuery({
    queryKey: ['senders'],
    queryFn: () => api.get('/senders').then((r) => r.data),
  });

  const createMutation = useMutation({
    mutationFn: (payload: { display_name: string; email: string }) => api.post('/senders', payload),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['senders'] });
      setShowForm(false);
      setDisplayName('');
      setEmail('');
    },
  });

  const verifyMutation = useMutation({
    mutationFn: (id: number) => api.post(`/senders/${id}/verify`),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['senders'] }),
  });

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-semibold text-slate-900">Sender Identities</h1>
          <p className="text-sm text-slate-500">Manage verified company sender addresses in Amazon SES</p>
        </div>
        <button
          onClick={() => setShowForm(!showForm)}
          className="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white text-sm font-medium rounded-lg"
        >
          <Plus className="w-4 h-4" /> Add Sender
        </button>
      </div>

      {showForm && (
        <form
          onSubmit={(e) => {
            e.preventDefault();
            createMutation.mutate({ display_name: displayName, email });
          }}
          className="bg-white p-6 rounded-xl border border-slate-200 shadow-sm grid grid-cols-1 sm:grid-cols-3 gap-4 items-end"
        >
          <div>
            <label className="block text-sm font-medium text-slate-700 mb-1">Display Name</label>
            <input
              required
              value={displayName}
              onChange={(e) => setDisplayName(e.target.value)}
              placeholder="e.g. Vandanaba"
              className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"
            />
          </div>
          <div>
            <label className="block text-sm font-medium text-slate-700 mb-1">Email Address</label>
            <input
              type="email"
              required
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              placeholder="outreach@vistaran.com"
              className="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"
            />
          </div>
          <button
            type="submit"
            disabled={createMutation.isPending}
            className="px-4 py-2 bg-indigo-600 text-white text-sm font-medium rounded-lg hover:bg-indigo-700"
          >
            {createMutation.isPending ? 'Saving...' : 'Create & Verify'}
          </button>
        </form>
      )}

      <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <table className="w-full text-left text-sm">
          <thead className="bg-slate-50 border-b border-slate-200 text-slate-600 font-medium">
            <tr>
              <th className="px-6 py-3">Sender</th>
              <th className="px-6 py-3">Verification</th>
              <th className="px-6 py-3">DKIM</th>
              <th className="px-6 py-3">Daily Limit</th>
              <th className="px-6 py-3 text-right">Actions</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-200">
            {isLoading ? (
              <tr><td colSpan={5} className="px-6 py-8 text-center text-slate-500">Loading senders...</td></tr>
            ) : (data?.data || []).map((s: any) => (
              <tr key={s.id} className="hover:bg-slate-50">
                <td className="px-6 py-4">
                  <div className="font-medium text-slate-900">{s.display_name}</div>
                  <div className="text-slate-500 text-xs">{s.email}</div>
                </td>
                <td className="px-6 py-4">
                  <span className={`inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium ${
                    s.verification_status === 'verified' ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'
                  }`}>
                    {s.verification_status === 'verified' ? <CheckCircle2 className="w-3 h-3" /> : <Clock className="w-3 h-3" />}
                    {s.verification_status}
                  </span>
                </td>
                <td className="px-6 py-4 capitalize text-slate-700">{s.dkim_status}</td>
                <td className="px-6 py-4 text-slate-700">{s.daily_emails_sent} / {s.daily_sending_limit}</td>
                <td className="px-6 py-4 text-right">
                  <button
                    onClick={() => verifyMutation.mutate(s.id)}
                    className="inline-flex items-center gap-1 text-indigo-600 hover:text-indigo-800 text-xs font-medium"
                  >
                    <RefreshCw className="w-3.5 h-3.5" /> Check SES
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}
