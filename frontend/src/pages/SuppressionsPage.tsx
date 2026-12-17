import React, { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api from '@/services/api';
import { StatusBadge } from '@/components/ui/StatusBadge';
import { useAuth } from '@/context/AuthContext';
import { toast } from 'sonner';
import { Plus, Trash2 } from 'lucide-react';

export const SuppressionsPage: React.FC = () => {
  const { user } = useAuth();
  const qc = useQueryClient();
  const [email, setEmail] = useState('');

  const { data } = useQuery({
    queryKey: ['suppressions'],
    queryFn: async () => (await api.get('/suppressions')).data,
  });

  const addMutation = useMutation({
    mutationFn: (payload: any) => api.post('/suppressions', payload),
    onSuccess: () => {
      toast.success('Email added to suppression list');
      setEmail('');
      qc.invalidateQueries({ queryKey: ['suppressions'] });
    },
  });

  const removeMutation = useMutation({
    mutationFn: (id: number) => api.delete(`/suppressions/${id}`),
    onSuccess: () => {
      toast.success('Removed from suppression list');
      qc.invalidateQueries({ queryKey: ['suppressions'] });
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Failed to remove suppression'),
  });

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-semibold text-slate-900">Suppression List</h1>
        <p className="text-sm text-slate-500">Hard bounces, complaints, and unsubscribed addresses</p>
      </div>

      <form
        onSubmit={(e) => {
          e.preventDefault();
          addMutation.mutate({ email, reason: 'manual' });
        }}
        className="bg-white p-4 rounded-xl border border-slate-200 shadow-sm flex gap-3"
      >
        <input
          type="email"
          required
          placeholder="Suppress email address..."
          value={email}
          onChange={(e) => setEmail(e.target.value)}
          className="flex-1 px-3 py-2 border border-slate-300 rounded-md text-sm"
        />
        <button type="submit" className="inline-flex items-center gap-2 px-4 py-2 bg-slate-900 text-white text-sm font-medium rounded-md">
          <Plus className="w-4 h-4" /> Suppress
        </button>
      </form>

      <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <table className="w-full text-sm text-left">
          <thead className="bg-slate-50 text-slate-500 border-b border-slate-200">
            <tr>
              <th className="px-6 py-3 font-medium">Email</th>
              <th className="px-6 py-3 font-medium">Reason</th>
              <th className="px-6 py-3 font-medium">Details</th>
              <th className="px-6 py-3 font-medium">Suppressed At</th>
              {user?.role === 'super_admin' && (
                <th className="px-6 py-3 font-medium text-right">Actions</th>
              )}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-200">
            {data?.data?.length > 0 ? (
              data.data.map((s: any) => (
                <tr key={s.id}>
                  <td className="px-6 py-3 font-medium text-slate-900">{s.email}</td>
                  <td className="px-6 py-3"><StatusBadge status={s.reason} /></td>
                  <td className="px-6 py-3 text-slate-600">{s.event_details || '-'}</td>
                  <td className="px-6 py-3 text-slate-500">{new Date(s.suppressed_at).toLocaleDateString()}</td>
                  {user?.role === 'super_admin' && (
                    <td className="px-6 py-3 text-right">
                      <button
                        onClick={() => removeMutation.mutate(s.id)}
                        title="Remove suppression"
                        className="p-1.5 text-slate-400 hover:text-red-600 rounded hover:bg-slate-100"
                      >
                        <Trash2 className="w-4 h-4" />
                      </button>
                    </td>
                  )}
                </tr>
              ))
            ) : (
              <tr><td colSpan={user?.role === 'super_admin' ? 5 : 4} className="px-6 py-8 text-center text-slate-400">No suppressed addresses.</td></tr>
            )}
          </tbody>
        </table>
      </div>
    </div>
  );
};
