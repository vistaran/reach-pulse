import React from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import api, { apiErrorMessage } from '@/services/api';
import { QueryError } from '@/components/ui/QueryError';
import { StatusBadge } from '@/components/ui/StatusBadge';
import { toast } from 'sonner';
import { RefreshCw, CheckCircle } from 'lucide-react';

export const DeliverabilityPage: React.FC = () => {
  const qc = useQueryClient();

  const { data, isError, refetch } = useQuery({
    queryKey: ['deliverability'],
    queryFn: async () => (await api.get('/deliverability/domains')).data,
  });

  const checkMutation = useMutation({
    mutationFn: (id: number) => api.post(`/deliverability/domains/${id}/check`),
    onSuccess: () => {
      toast.success('DNS health check completed');
      qc.invalidateQueries({ queryKey: ['deliverability'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'DNS health check failed')),
  });

  const resolveMutation = useMutation({
    mutationFn: (id: number) => api.post(`/deliverability/alerts/${id}/resolve`),
    onSuccess: () => {
      toast.success('Alert resolved');
      qc.invalidateQueries({ queryKey: ['deliverability'] });
    },
    onError: (err: any) => toast.error(apiErrorMessage(err, 'Failed to resolve alert')),
  });

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-semibold text-slate-900">Deliverability &amp; Domain Health</h1>
        <p className="text-sm text-slate-500">SPF, DKIM, DMARC verification and reputation alerts</p>
      </div>

      {isError ? (
        <QueryError message="Could not load deliverability data." onRetry={() => refetch()} />
      ) : (
      <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
        {data?.data?.map((d: any) => (
          <div key={d.id} className="bg-white p-6 rounded-xl border border-slate-200 shadow-sm space-y-4">
            <div className="flex items-center justify-between">
              <div>
                <h3 className="text-lg font-semibold text-slate-900">{d.domain}</h3>
                <p className="text-xs text-slate-500">Health Score: {d.health_score}/100</p>
              </div>
              <button
                onClick={() => checkMutation.mutate(d.id)}
                className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-md"
              >
                <RefreshCw className="w-3.5 h-3.5" />
                Run DNS Check
              </button>
            </div>
            <div className="grid grid-cols-3 gap-2 text-xs">
              <div className="p-2.5 bg-slate-50 rounded border border-slate-200">
                <span className="text-slate-500 block mb-1">SPF</span>
                <StatusBadge status={d.spf_status} />
              </div>
              <div className="p-2.5 bg-slate-50 rounded border border-slate-200">
                <span className="text-slate-500 block mb-1">DKIM</span>
                <StatusBadge status={d.dkim_status} />
              </div>
              <div className="p-2.5 bg-slate-50 rounded border border-slate-200">
                <span className="text-slate-500 block mb-1">DMARC</span>
                <StatusBadge status={d.dmarc_status} />
              </div>
            </div>
          </div>
        ))}
      </div>
      )}

      {data?.alerts?.length > 0 && (
        <div className="bg-white p-6 rounded-xl border border-slate-200 shadow-sm space-y-3">
          <h2 className="text-base font-semibold text-slate-900">Active Deliverability Alerts</h2>
          {data.alerts.map((a: any) => (
            <div key={a.id} className="flex items-center justify-between p-3 bg-amber-50 border border-amber-200 rounded-lg">
              <div>
                <p className="text-sm font-medium text-amber-900">{a.title}</p>
                <p className="text-xs text-amber-700">{a.message}</p>
              </div>
              <button
                onClick={() => resolveMutation.mutate(a.id)}
                className="inline-flex items-center gap-1 text-xs font-medium text-amber-900 hover:underline"
              >
                <CheckCircle className="w-4 h-4" /> Resolve
              </button>
            </div>
          ))}
        </div>
      )}
    </div>
  );
};
