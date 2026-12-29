import React from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { StatusBadge } from '@/components/ui/StatusBadge';
import { toast } from 'sonner';
import { RefreshCw } from 'lucide-react';

function formatCount(value: unknown): string {
  if (value === null || value === undefined || value === '') return '—';
  const n = Number(value);
  return Number.isFinite(n) ? n.toLocaleString() : '—';
}

export const SesSettingsPage: React.FC = () => {
  const qc = useQueryClient();

  const { data, isError, refetch } = useQuery({
    queryKey: ['ses-settings'],
    queryFn: async () => (await api.get('/settings/ses')).data,
  });

  const syncMutation = useMutation({
    mutationFn: (id: number) => api.post(`/settings/ses/${id}/sync`),
    onSuccess: () => {
      toast.success('AWS SES quota synced');
      qc.invalidateQueries({ queryKey: ['ses-settings'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to sync SES quota')),
  });

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-semibold text-slate-900">AWS SES Settings</h1>
        <p className="text-sm text-slate-500">Centralized Amazon SES v2 account configuration</p>
      </div>

      {isError && (
        <div className="bg-white p-6 rounded-xl border border-slate-200 text-sm text-slate-600">
          <p>SES settings could not be loaded.</p>
          <button
            type="button"
            onClick={() => refetch()}
            className="mt-3 px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md"
          >
            Try again
          </button>
        </div>
      )}

      {data?.mock_mode && (
        <div className="p-4 bg-amber-50 border border-amber-200 rounded-lg text-sm text-amber-900">
          <strong>Mock Mode Active:</strong> <code>SES_MOCK_MODE=true</code> is enabled in backend <code>.env</code>. Emails are simulated locally without calling AWS.
        </div>
      )}

      <div className="grid grid-cols-1 gap-4">
        {data?.data?.map((acc: any) => (
          <div key={acc.id} className="bg-white p-6 rounded-xl border border-slate-200 shadow-sm space-y-4">
            <div className="flex items-center justify-between">
              <div>
                <h3 className="text-lg font-semibold text-slate-900">{acc.name}</h3>
                <p className="text-xs text-slate-500">Region: {acc.region} &bull; Config Set: {acc.configuration_set || 'None'}</p>
              </div>
              <button
                onClick={() => syncMutation.mutate(acc.id)}
                disabled={syncMutation.isPending && syncMutation.variables === acc.id}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white text-xs font-medium rounded-md disabled:opacity-60 disabled:cursor-not-allowed"
              >
                <RefreshCw
                  className={`w-3.5 h-3.5 ${
                    syncMutation.isPending && syncMutation.variables === acc.id ? 'animate-spin' : ''
                  }`}
                />
                {syncMutation.isPending && syncMutation.variables === acc.id ? 'Syncing...' : 'Sync Quota'}
              </button>
            </div>
            <div className="grid grid-cols-2 md:grid-cols-4 gap-4 text-sm">
              <div>
                <span className="text-slate-500 block text-xs">Sending</span>
                <StatusBadge status={acc.sending_enabled ? 'active' : 'inactive'} />
              </div>
              <div>
                <span className="text-slate-500 block text-xs">Production Access</span>
                <StatusBadge status={acc.production_access ? 'verified' : 'pending'} />
              </div>
              <div>
                <span className="text-slate-500 block text-xs">Daily Quota</span>
                <span className="font-semibold text-slate-900">{formatCount(acc.daily_quota)}</span>
              </div>
              <div>
                <span className="text-slate-500 block text-xs">Max Send Rate</span>
                <span className="font-semibold text-slate-900">{acc.max_send_rate} / sec</span>
              </div>
            </div>
          </div>
        ))}
      </div>
    </div>
  );
};
