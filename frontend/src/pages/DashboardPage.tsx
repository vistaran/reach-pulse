import React, { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import api from '@/services/api';
import { StatusBadge } from '@/components/ui/StatusBadge';
import {
  ResponsiveContainer,
  AreaChart,
  Area,
  XAxis,
  YAxis,
  Tooltip,
  CartesianGrid,
} from 'recharts';
import { Send, CheckCircle2, MousePointerClick, MailOpen, ShieldAlert } from 'lucide-react';

function formatCount(value: unknown): string {
  if (value === null || value === undefined || value === '') return '—';
  const n = Number(value);
  return Number.isFinite(n) ? n.toLocaleString() : '—';
}

export const DashboardPage: React.FC = () => {
  const [range, setRange] = useState('30d');

  const { data, isLoading, isError, refetch } = useQuery({
    queryKey: ['dashboard', range],
    queryFn: async () => (await api.get(`/dashboard?range=${range}`)).data,
  });

  if (isError) {
    return (
      <div className="space-y-4">
        <h1 className="text-2xl font-semibold text-slate-900">Dashboard</h1>
        <div className="bg-white p-6 rounded-xl border border-slate-200 text-sm text-slate-600">
          <p>Dashboard data could not be loaded.</p>
          <button
            type="button"
            onClick={() => refetch()}
            className="mt-3 px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white text-sm font-medium rounded-md"
          >
            Try again
          </button>
        </div>
      </div>
    );
  }

  if (isLoading) {
    return (
      <div className="space-y-6 animate-pulse">
        <div className="h-8 w-48 bg-slate-200 rounded" />
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          {[...Array(4)].map((_, i) => (
            <div key={i} className="h-28 bg-white rounded-xl border border-slate-200" />
          ))}
        </div>
      </div>
    );
  }

  const summary = data?.summary || {};
  const sesHealth = data?.ses_health;

  const cards = [
    { label: 'Total Sent', value: summary.total_sent ?? 0, icon: Send, color: 'text-blue-600' },
    { label: 'Delivered', value: summary.total_delivered ?? 0, icon: CheckCircle2, color: 'text-emerald-600' },
    { label: 'Unique Opens', value: summary.total_opens ?? 0, icon: MailOpen, color: 'text-indigo-600' },
    { label: 'Unique Clicks', value: summary.total_clicks ?? 0, icon: MousePointerClick, color: 'text-violet-600' },
  ];

  return (
    <div className="space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-2xl font-semibold text-slate-900">Dashboard</h1>
          <p className="text-sm text-slate-500">Real-time email outreach &amp; deliverability overview</p>
        </div>

        <select
          value={range}
          onChange={(e) => setRange(e.target.value)}
          className="px-3 py-2 bg-white border border-slate-300 rounded-md text-sm text-slate-700"
        >
          <option value="today">Today</option>
          <option value="yesterday">Yesterday</option>
          <option value="7d">Last 7 days</option>
          <option value="30d">Last 30 days</option>
          <option value="90d">Last 90 days</option>
        </select>
      </div>

      {/* Summary Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        {cards.map((c) => {
          const Icon = c.icon;
          return (
            <div key={c.label} className="bg-white p-5 rounded-xl border border-slate-200 shadow-sm">
              <div className="flex items-center justify-between">
                <span className="text-sm font-medium text-slate-500">{c.label}</span>
                <Icon className={`w-4 h-4 ${c.color}`} />
              </div>
              <p className="mt-2 text-2xl font-semibold text-slate-900">
                {Number(c.value).toLocaleString()}
              </p>
            </div>
          );
        })}
      </div>

      {/* Secondary Stats + SES Health */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div className="lg:col-span-2 bg-white p-6 rounded-xl border border-slate-200 shadow-sm">
          <h2 className="text-base font-semibold text-slate-900 mb-4">Sending &amp; Delivery Volume</h2>
          <div className="h-64">
            {data?.daily_volume?.length > 0 ? (
              <ResponsiveContainer width="100%" height="100%">
                <AreaChart data={data.daily_volume}>
                  <CartesianGrid strokeDasharray="3 3" stroke="#e2e8f0" />
                  <XAxis dataKey="date" tick={{ fontSize: 12 }} />
                  <YAxis tick={{ fontSize: 12 }} />
                  <Tooltip />
                  <Area type="monotone" dataKey="sent" stroke="#2563eb" fill="#dbeafe" name="Sent" />
                  <Area type="monotone" dataKey="delivered" stroke="#059669" fill="#d1fae5" name="Delivered" />
                </AreaChart>
              </ResponsiveContainer>
            ) : (
              <div className="h-full flex items-center justify-center text-sm text-slate-400">
                No sending activity recorded in this period.
              </div>
            )}
          </div>
        </div>

        <div className="bg-white p-6 rounded-xl border border-slate-200 shadow-sm space-y-4">
          <h2 className="text-base font-semibold text-slate-900">AWS SES Account Health</h2>
          {sesHealth ? (
            <div className="space-y-3 text-sm">
              <div className="flex justify-between">
                <span className="text-slate-500">Account</span>
                <span className="font-medium text-slate-900">{sesHealth.name}</span>
              </div>
              <div className="flex justify-between">
                <span className="text-slate-500">Region</span>
                <span className="font-medium text-slate-900">{sesHealth.region}</span>
              </div>
              <div className="flex justify-between">
                <span className="text-slate-500">Mode</span>
                <StatusBadge status={sesHealth.mock_mode ? 'warning' : 'active'} />
              </div>
              <div className="flex justify-between">
                <span className="text-slate-500">24h Quota</span>
                <span className="font-medium text-slate-900">
                  {formatCount(sesHealth.sent_last_24_hours)} / {formatCount(sesHealth.daily_quota)}
                </span>
              </div>
              <div className="flex justify-between">
                <span className="text-slate-500">Max Send Rate</span>
                <span className="font-medium text-slate-900">{sesHealth.max_send_rate} / sec</span>
              </div>
            </div>
          ) : (
            <p className="text-sm text-slate-500">No AWS SES account configured.</p>
          )}

          {data?.alerts?.length > 0 && (
            <div className="pt-4 border-t border-slate-200">
              <h3 className="text-xs font-semibold uppercase tracking-wider text-slate-500 mb-2 flex items-center gap-1.5">
                <ShieldAlert className="w-3.5 h-3.5 text-amber-600" />
                Active Alerts
              </h3>
              <ul className="space-y-2">
                {data.alerts.map((a: any) => (
                  <li key={a.id} className="text-xs p-2 rounded bg-amber-50 text-amber-900 border border-amber-200">
                    {a.title}
                  </li>
                ))}
              </ul>
            </div>
          )}
        </div>
      </div>

      {/* Recent Campaigns */}
      <div className="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div className="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
          <h2 className="text-base font-semibold text-slate-900">Recent Campaigns</h2>
          <span className="text-xs text-slate-500">
            Active: {summary.active_campaigns ?? 0} &bull; Scheduled: {summary.scheduled_campaigns ?? 0}
          </span>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="bg-slate-50 text-slate-500 border-b border-slate-200">
              <tr>
                <th className="px-6 py-3 font-medium">Campaign</th>
                <th className="px-6 py-3 font-medium">Sender</th>
                <th className="px-6 py-3 font-medium">Sent</th>
                <th className="px-6 py-3 font-medium">Delivered</th>
                <th className="px-6 py-3 font-medium">Status</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-200">
              {data?.recent_campaigns?.length > 0 ? (
                data.recent_campaigns.map((c: any) => (
                  <tr key={c.id} className="hover:bg-slate-50">
                    <td className="px-6 py-3 font-medium text-slate-900">{c.name}</td>
                    <td className="px-6 py-3 text-slate-600">{c.sender_identity?.email}</td>
                    <td className="px-6 py-3 text-slate-600">{c.sent_count}</td>
                    <td className="px-6 py-3 text-slate-600">{c.delivered_count}</td>
                    <td className="px-6 py-3">
                      <StatusBadge status={c.status} />
                    </td>
                  </tr>
                ))
              ) : (
                <tr>
                  <td colSpan={5} className="px-6 py-8 text-center text-slate-400">
                    No campaigns created yet.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
};
