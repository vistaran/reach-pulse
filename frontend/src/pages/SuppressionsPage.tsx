import React, { useState } from 'react';
import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { StatusBadge } from '@/components/ui/StatusBadge';
import { useAuth } from '@/context/AuthContext';
import { toast } from 'sonner';
import { Plus, Search, Trash2 } from 'lucide-react';

export const SuppressionsPage: React.FC = () => {
  const { user } = useAuth();
  const qc = useQueryClient();
  const [email, setEmail] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['suppressions', search, page],
    queryFn: async () => (await api.get('/suppressions', { params: { search, page } })).data,
    placeholderData: keepPreviousData,
  });

  const addMutation = useMutation({
    mutationFn: (payload: any) => api.post('/suppressions', payload),
    onSuccess: () => {
      toast.success('Email added to suppression list');
      setEmail('');
      setPage(1);
      qc.invalidateQueries({ queryKey: ['suppressions'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to add suppression')),
  });

  const removeMutation = useMutation({
    mutationFn: (id: number) => api.delete(`/suppressions/${id}`),
    onSuccess: () => {
      toast.success('Removed from suppression list');
      qc.invalidateQueries({ queryKey: ['suppressions'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to remove suppression')),
  });

  const columnCount = user?.role === 'super_admin' ? 5 : 4;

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
        <button
          type="submit"
          disabled={addMutation.isPending}
          className="inline-flex items-center gap-2 px-4 py-2 bg-slate-900 text-white text-sm font-medium rounded-md disabled:opacity-60"
        >
          <Plus className="w-4 h-4" /> {addMutation.isPending ? 'Saving...' : 'Suppress'}
        </button>
      </form>

      <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div className="px-6 py-3 border-b border-slate-200">
          <label className="relative block">
            <span className="sr-only">Search suppressed addresses</span>
            <Search className="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              value={search}
              onChange={(e) => {
                setSearch(e.target.value);
                setPage(1);
              }}
              placeholder="Search by email..."
              className="w-full pl-9 pr-3 py-2 border border-slate-300 rounded-md text-sm"
            />
          </label>
        </div>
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
            {isLoading ? (
              <tr><td colSpan={columnCount} className="px-6 py-8 text-center text-slate-400">Loading...</td></tr>
            ) : isError ? (
              <tr>
                <td colSpan={columnCount} className="px-6 py-8 text-center text-slate-500">
                  Couldn't load the suppression list.{' '}
                  <button type="button" onClick={() => refetch()} className="text-blue-700 hover:underline">
                    Retry
                  </button>
                </td>
              </tr>
            ) : data?.data?.length > 0 ? (
              data.data.map((s: any) => (
                <tr key={s.id}>
                  <td className="px-6 py-3 font-medium text-slate-900">{s.email}</td>
                  <td className="px-6 py-3"><StatusBadge status={s.reason} /></td>
                  <td className="px-6 py-3 text-slate-600">{s.event_details || '-'}</td>
                  <td className="px-6 py-3 text-slate-500">
                    {s.suppressed_at ? new Date(s.suppressed_at).toLocaleDateString() : '-'}
                  </td>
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
              <tr><td colSpan={columnCount} className="px-6 py-8 text-center text-slate-400">No suppressed addresses.</td></tr>
            )}
          </tbody>
        </table>
        {data?.last_page > 1 && (
          <div className="flex items-center justify-between gap-3 px-6 py-3 border-t border-slate-200 text-sm">
            <span className="text-slate-500">
              Page {data.current_page} of {data.last_page}
            </span>
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={() => setPage((current) => Math.max(1, current - 1))}
                disabled={page <= 1}
                className="px-3 py-1.5 rounded-md border border-slate-300 text-slate-700 disabled:opacity-40"
              >
                Previous
              </button>
              <button
                type="button"
                onClick={() => setPage((current) => current + 1)}
                disabled={page >= data.last_page}
                className="px-3 py-1.5 rounded-md border border-slate-300 text-slate-700 disabled:opacity-40"
              >
                Next
              </button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
};
